<?php

declare(strict_types=1);

namespace App\Command;

use App\ModuleDiscovery;
use PhrameCms\Cli\Contract\CommandInterface;
use PhrameCms\Cli\ExitCode;
use PhrameCms\Cli\Input\ArgumentDefinition;
use PhrameCms\Cli\Input\CliInput;
use PhrameCms\Cli\Input\OptionDefinition;
use PhrameCms\Cli\Output\CliOutputInterface;
use PhrameCms\Core\Exception\ValidationException;
use PhrameCms\Core\Schema\ValidationError;
use PhrameCms\Core\Schema\ValidationResult;
use PhrameCms\Database\Schema\SchemaInstallReport;
use PhrameCms\Database\Schema\SchemaInstallRunner;
use PhrameCms\User\Contract\RoleRepositoryInterface;
use PhrameCms\User\Contract\UserRepositoryInterface;
use PhrameCms\User\Exception\DuplicateUserException;
use PhrameCms\User\Model\Role;
use PhrameCms\User\Model\User;
use PhrameCms\User\Operation\UserSetPasswordOperation;
use PhrameCms\User\Security\AgentTokenManager;
use PhrameCms\User\Security\AuthenticatedActor;
use Psr\Clock\ClockInterface;
use RuntimeException;
use SensitiveParameter;

final readonly class SiteInstallCommand implements CommandInterface
{
    public const string COMMAND_NAME = 'site:install';
    public const string ADMIN_ROLE_ID = 'role_admin';
    public const string ADMIN_ROLE_NAME = 'admin';
    public const string ANONYMOUS_ROLE_ID = AuthenticatedActor::ANONYMOUS_ROLE_ID;
    public const string ANONYMOUS_ROLE_NAME = AuthenticatedActor::ANONYMOUS_ROLE_NAME;
    public const string ANONYMOUS_ROLE_LABEL = 'Anonymous Visitor';
    public const string DEFAULT_ADMIN_USER = 'admin';
    public const string DEFAULT_ADMIN_EMAIL = 'admin@example.com';
    public const string DEFAULT_AGENT_NAME = 'local-dev-agent';
    public const string DEFAULT_AGENT_SCOPES = '*';

    public function __construct(
        private SchemaInstallRunner $schemaInstallRunner,
        private RoleRepositoryInterface $roles,
        private UserRepositoryInterface $users,
        private AgentTokenManager $agentTokenManager,
        private ClockInterface $clock,
        private ?string $projectRoot = null,
    ) {}

    public function name(): string
    {
        return self::COMMAND_NAME;
    }

    public function description(): string
    {
        return 'Idempotently install database schemas, modules config, default system roles, admin user, and optional AI agent token';
    }

    /**
     * @return list<ArgumentDefinition>
     */
    public function arguments(): array
    {
        return [];
    }

    /**
     * @return list<OptionDefinition>
     */
    public function options(): array
    {
        return [
            new OptionDefinition(
                name: 'admin-user',
                description: 'Username for the initial administrator account',
                acceptsValue: true,
                default: self::DEFAULT_ADMIN_USER,
            ),
            new OptionDefinition(
                name: 'admin-email',
                description: 'Email address for the initial administrator account',
                acceptsValue: true,
                default: self::DEFAULT_ADMIN_EMAIL,
            ),
            new OptionDefinition(
                name: 'admin-password',
                description: 'Password for the initial administrator account (generated randomly when omitted)',
                acceptsValue: true,
            ),
            new OptionDefinition(
                name: 'issue-agent-token',
                description: 'Issue an initial scoped AI Agent Token linked to the admin user',
                acceptsValue: false,
                default: false,
            ),
            new OptionDefinition(
                name: 'agent-name',
                description: 'Display name for the issued AI Agent Token',
                acceptsValue: true,
                default: self::DEFAULT_AGENT_NAME,
            ),
            new OptionDefinition(
                name: 'agent-scopes',
                description: 'Comma-separated permission scopes for the issued AI Agent Token',
                acceptsValue: true,
                default: self::DEFAULT_AGENT_SCOPES,
            ),
        ];
    }

    public function execute(CliInput $input, CliOutputInterface $output): ExitCode
    {
        $adminUsername = self::resolveRequiredStringOption($input, 'admin-user', self::DEFAULT_ADMIN_USER, 'Admin username cannot be empty.');
        $adminEmail = self::resolveRequiredStringOption($input, 'admin-email', self::DEFAULT_ADMIN_EMAIL, 'Admin email cannot be empty.');
        if (filter_var($adminEmail, FILTER_VALIDATE_EMAIL) === false) {
            throw self::validationError('admin-email', sprintf('Invalid admin email address "%s".', $adminEmail));
        }

        $providedPassword = self::resolveOptionalPasswordOption($input);
        $issueAgentToken = $input->flag('issue-agent-token');
        $agentName = self::resolveRequiredStringOption($input, 'agent-name', self::DEFAULT_AGENT_NAME, 'Agent token name cannot be empty.');
        $agentScopes = self::resolveScopesOption($input);

        $schemaReport = $this->installSchemas();
        $schemasInstalled = $schemaReport->tables;
        $modulesConfigStatus = $this->ensureModulesConfigFile();
        $modulesConfigCreated = $modulesConfigStatus === 'created';
        $adminRole = $this->ensureAdminRole();
        [$anonymousRole, $anonymousRoleCreated] = $this->ensureAnonymousRole();
        [$adminUser, $adminCreated, $generatedPassword] = $this->ensureAdminUser(
            username: $adminUsername,
            email: $adminEmail,
            providedPassword: $providedPassword,
            adminRoleId: $adminRole->id,
        );

        $agentTokenData = null;
        if ($issueAgentToken) {
            $issued = $this->agentTokenManager->issue(
                name: $agentName,
                scopes: $agentScopes,
                onBehalfOf: $adminUser->id,
            );

            $agentTokenData = [
                'id' => $issued->token->id,
                'name' => $issued->token->name,
                'token_prefix' => $issued->token->tokenPrefix,
                'scopes' => $issued->token->scopes,
                'on_behalf_of' => $issued->token->onBehalfOf,
                'plaintext_token' => $issued->plaintextToken,
            ];
        }

        if ($output->isJsonMode()) {
            $payload = [
                'ok' => true,
                'schemas_installed' => $schemasInstalled,
                'schema_installers' => $schemaReport->installers,
                'tables_by_installer' => $schemaReport->tablesByInstaller,
                'modules_config_created' => $modulesConfigCreated,
                'anonymous_role_created' => $anonymousRoleCreated,
                'anonymous_role' => $anonymousRole->toArray(),
                'admin_created' => $adminCreated,
                'admin_user' => $adminUser->toArray(),
            ];

            if ($generatedPassword !== null) {
                $payload['generated_password'] = $generatedPassword;
            }

            if ($agentTokenData !== null) {
                $payload['agent_token'] = $agentTokenData;
            }

            $output->json($payload);

            return ExitCode::Ok;
        }

        $output->writeln('PhrameCMS installation complete.');

        $modulesConfigLabel = match ($modulesConfigStatus) {
            'created' => ModuleDiscovery::DEFAULT_CONFIG_RELATIVE_PATH . ' (created)',
            'existing' => ModuleDiscovery::DEFAULT_CONFIG_RELATIVE_PATH . ' (existing)',
            default => '-',
        };

        $rows = [
            ['Schema installers', $schemaReport->installers === [] ? '-' : implode(', ', $schemaReport->installers)],
            ['Schemas installed', $schemasInstalled === [] ? '-' : implode(', ', $schemasInstalled)],
            ['Modules config', $modulesConfigLabel],
            ['Admin role', sprintf('%s (%s)', $adminRole->name, $adminRole->id)],
            [
                'Anonymous role',
                sprintf(
                    '%s (%s, %s)',
                    $anonymousRole->name,
                    $anonymousRole->id,
                    $anonymousRoleCreated ? 'created' : 'existing',
                ),
            ],
            [
                'Admin user',
                sprintf('%s <%s> (%s)', $adminUser->username, $adminUser->email, $adminCreated ? 'created' : 'existing'),
            ],
        ];

        if ($generatedPassword !== null) {
            $rows[] = ['Generated password (shown once)', $generatedPassword];
        }

        if ($agentTokenData !== null) {
            $rows[] = ['Agent token name', $agentTokenData['name']];
            $rows[] = ['Agent token scopes', implode(', ', $agentTokenData['scopes'])];
            $rows[] = ['Agent token (shown once)', $agentTokenData['plaintext_token']];
        }

        $output->table(['Item', 'Value'], $rows);

        return ExitCode::Ok;
    }

    private function installSchemas(): SchemaInstallReport
    {
        return $this->schemaInstallRunner->installAll();
    }

    /**
     * @return 'created'|'existing'|'skipped'
     */
    private function ensureModulesConfigFile(): string
    {
        if ($this->projectRoot === null) {
            return 'skipped';
        }

        $trimmedRoot = trim($this->projectRoot);
        if ($trimmedRoot === '') {
            return 'skipped';
        }

        $rootPrefix = rtrim($trimmedRoot, "/\\");
        $targetPath = $rootPrefix . '/' . ModuleDiscovery::DEFAULT_CONFIG_RELATIVE_PATH;
        if (file_exists($targetPath)) {
            return 'existing';
        }

        $examplePath = $rootPrefix . '/' . ModuleDiscovery::DEFAULT_CONFIG_EXAMPLE_RELATIVE_PATH;
        if (!is_file($examplePath)) {
            return 'skipped';
        }

        if (!copy($examplePath, $targetPath)) {
            throw new RuntimeException(sprintf(
                'Failed to copy "%s" to "%s".',
                $examplePath,
                $targetPath,
            ));
        }

        return 'created';
    }

    private function ensureAdminRole(): Role
    {
        $existing = $this->roles->findByName(self::ADMIN_ROLE_NAME);
        if ($existing !== null) {
            return $existing;
        }

        $role = new Role(
            id: self::ADMIN_ROLE_ID,
            name: self::ADMIN_ROLE_NAME,
            label: 'Administrator',
            permissions: ['*'],
        );

        $this->roles->save($role);

        return $role;
    }

    /**
     * @return array{Role, bool}
     */
    private function ensureAnonymousRole(): array
    {
        $existing = $this->roles->findById(self::ANONYMOUS_ROLE_ID);
        if ($existing !== null) {
            return [$existing, false];
        }

        $role = new Role(
            id: self::ANONYMOUS_ROLE_ID,
            name: self::ANONYMOUS_ROLE_NAME,
            label: self::ANONYMOUS_ROLE_LABEL,
            permissions: [],
        );

        $this->roles->save($role);

        return [$role, true];
    }

    /**
     * @return array{User, bool, ?string}
     */
    private function ensureAdminUser(
        string $username,
        string $email,
        #[SensitiveParameter]
        ?string $providedPassword,
        string $adminRoleId,
    ): array {
        $existing = $this->users->findByUsername($username);
        if ($existing !== null) {
            if (!in_array($adminRoleId, $existing->roleIds, true)) {
                $this->users->assignRole($existing->id, $adminRoleId);
                $existing = $this->users->findById($existing->id) ?? $existing;
            }

            return [$existing, false, null];
        }

        $existingByEmail = $this->users->findByEmail($email);
        if ($existingByEmail !== null) {
            throw self::validationError(
                'admin-email',
                sprintf('Admin email "%s" is already in use by user "%s".', $email, $existingByEmail->username),
            );
        }

        $generatedPassword = null;
        if ($providedPassword === null) {
            $generatedPassword = self::generateStrongPassword();
            $plaintextPassword = $generatedPassword;
        } else {
            $plaintextPassword = $providedPassword;
        }

        $now = $this->clock->now();
        $user = new User(
            id: 'usr_' . bin2hex(random_bytes(16)),
            username: $username,
            email: $email,
            active: true,
            roleIds: [$adminRoleId],
            createdAt: $now,
            updatedAt: $now,
            passwordHash: self::hashPassword($plaintextPassword),
        );

        try {
            $this->users->save($user);
        } catch (DuplicateUserException $e) {
            throw self::validationError('admin-email', $e->getMessage());
        }

        return [$user, true, $generatedPassword];
    }

    private static function resolveRequiredStringOption(
        CliInput $input,
        string $optionName,
        string $default,
        string $emptyMessage,
    ): string {
        $raw = $input->option($optionName);
        if ($raw === null) {
            return $default;
        }

        if (!is_string($raw) || trim($raw) === '') {
            throw self::validationError($optionName, $emptyMessage);
        }

        return trim($raw);
    }

    private static function resolveOptionalPasswordOption(CliInput $input): ?string
    {
        $raw = $input->option('admin-password');
        if ($raw === null) {
            return null;
        }

        if (!is_string($raw) || $raw === '') {
            throw self::validationError('admin-password', 'Admin password cannot be empty when explicitly provided.');
        }

        if (strlen($raw) < UserSetPasswordOperation::MIN_PASSWORD_LENGTH) {
            throw self::validationError(
                'admin-password',
                sprintf(
                    'Admin password must be at least %d characters.',
                    UserSetPasswordOperation::MIN_PASSWORD_LENGTH,
                ),
            );
        }

        return $raw;
    }

    /**
     * @return list<string>
     */
    private static function resolveScopesOption(CliInput $input): array
    {
        $raw = $input->option('agent-scopes');
        if ($raw === null) {
            return [self::DEFAULT_AGENT_SCOPES];
        }

        if (!is_string($raw)) {
            throw self::validationError('agent-scopes', 'Agent scopes must be a comma-separated string.');
        }

        $scopes = array_values(array_unique(array_filter(
            array_map(trim(...), explode(',', $raw)),
            static fn(string $scope): bool => $scope !== '',
        )));

        if ($scopes === []) {
            throw self::validationError('agent-scopes', 'Agent scopes cannot be empty.');
        }

        return $scopes;
    }

    private static function generateStrongPassword(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(24)), '+/', '-_'), '=');
    }

    private static function hashPassword(#[SensitiveParameter] string $plaintextPassword): string
    {
        return password_hash($plaintextPassword, PASSWORD_ARGON2ID);
    }

    private static function validationError(string $path, string $message): ValidationException
    {
        return ValidationException::fromResult(
            result: ValidationResult::invalid([
                new ValidationError(
                    path: $path,
                    message: $message,
                    keyword: 'cli',
                ),
            ]),
            message: $message,
        );
    }
}
