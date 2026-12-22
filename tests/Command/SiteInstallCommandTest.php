<?php

declare(strict_types=1);

namespace App\Tests\Command;

use App\AppBootstrap;
use App\AppConfig;
use App\Command\SiteInstallCommand;
use App\Tests\Fixtures\FullStackCustomModule;
use App\Tests\Fixtures\TestSiteSeeder;
use Nyholm\Psr7\ServerRequest;
use PhrameCms\Cli\CliApplication;
use PhrameCms\Cli\ExitCode;
use PhrameCms\Cli\Input\CliInput;
use PhrameCms\Cli\Output\CliOutputInterface;
use PhrameCms\Config\Storage\ConfigDatabaseSchemaInstaller;
use PhrameCms\Config\Storage\InMemoryConfigStorage;
use PhrameCms\Config\Storage\InMemorySnapshotStore;
use PhrameCms\Core\Clock\SystemClock;
use PhrameCms\Core\Exception\ValidationException;
use PhrameCms\Core\Operation\ExecutionContext;
use PhrameCms\Core\Operation\OperationBus;
use PhrameCms\Core\Operation\OperationRequest;
use PhrameCms\Database\Contract\ConnectionInterface;
use PhrameCms\Database\Driver\InMemoryConnection;
use PhrameCms\Database\Schema\SchemaInstallRunner;
use PhrameCms\Entity\Storage\EntitySchemaInstaller;
use PhrameCms\Logging\Config\LoggingConfig;
use PhrameCms\Logging\Config\LogSink;
use PhrameCms\Proposal\Storage\ProposalSchemaInstaller;
use PhrameCms\Routing\HttpKernel;
use PhrameCms\User\Contract\RoleRepositoryInterface;
use PhrameCms\User\Contract\TokenAuthenticatorInterface;
use PhrameCms\User\Contract\UserRepositoryInterface;
use PhrameCms\User\Exception\DuplicateUserException;
use PhrameCms\User\Model\Role;
use PhrameCms\User\Model\User;
use PhrameCms\User\Repository\DatabaseUserRepository;
use PhrameCms\User\Schema\UserSchemaInstaller;
use PhrameCms\User\Security\AgentTokenManager;
use PhrameCms\User\Security\AuthenticatedActor;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

final class SiteInstallCommandTest extends TestCase
{
    private const array EXPECTED_TABLES = [
        'phrame_config',
        'phrame_config_snapshots',
        'phrame_users',
        'phrame_roles',
        'phrame_user_roles',
        'phrame_agent_tokens',
        'phrame_audit_log',
        'phrame_sessions',
        'phrame_user_one_time_tokens',
        'phrame_log_entries',
        'phrame_idempotency_records',
        'phrame_entities',
        'phrame_entity_revisions',
        'phrame_entity_references',
        'phrame_entity_field_index',
        'phrame_entity_unique_values',
        'phrame_proposals',
    ];

    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/phrame-skeleton-install-' . bin2hex(random_bytes(8));
        mkdir($this->tempDir, 0o775, true);
    }

    protected function tearDown(): void
    {
        if (!is_dir($this->tempDir)) {
            return;
        }

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->tempDir, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($iterator as $item) {
            if ($item instanceof SplFileInfo) {
                if ($item->isDir()) {
                    rmdir($item->getPathname());
                } else {
                    unlink($item->getPathname());
                }
            }
        }

        rmdir($this->tempDir);
    }

    public function testFreshInstallOnMemoryCreatesSchemasAdminRoleAndGeneratedPassword(): void
    {
        $kernel = AppBootstrap::boot(new AppConfig(
            projectRoot: $this->tempDir,
            dsn: 'memory://',
            configSyncDir: $this->tempDir . '/config/sync',
            logging: self::testLogging(),
        ));
        $container = $kernel->container();
        $cli = $container->get(CliApplication::class);
        self::assertInstanceOf(CliApplication::class, $cli);

        [$exitCode, $stdout, $stderr] = $this->runCli($cli, ['bin/phrame', 'site:install', '--json']);

        self::assertSame(ExitCode::Ok, $exitCode);
        self::assertSame('', $stderr);

        $payload = $this->decodeJson($stdout);
        self::assertTrue($payload['ok']);
        self::assertSame(self::EXPECTED_TABLES, $payload['schemas_installed']);
        self::assertSame(
            ['phrame.config', 'phrame.user', 'phrame.logging', 'phrame.database.idempotency', 'phrame.entity', 'phrame.proposal'],
            $payload['schema_installers'],
        );
        self::assertIsArray($payload['tables_by_installer']);
        self::assertSame(['phrame_idempotency_records'], $payload['tables_by_installer']['phrame.database.idempotency'] ?? null);
        self::assertSame(['phrame_proposals'], $payload['tables_by_installer']['phrame.proposal'] ?? null);
        self::assertFalse($payload['modules_config_created']);
        self::assertTrue($payload['anonymous_role_created']);
        self::assertSame([
            'id' => AuthenticatedActor::ANONYMOUS_ROLE_ID,
            'name' => AuthenticatedActor::ANONYMOUS_ROLE_NAME,
            'label' => SiteInstallCommand::ANONYMOUS_ROLE_LABEL,
            'permissions' => [],
        ], $payload['anonymous_role']);
        self::assertTrue($payload['admin_created']);
        self::assertIsArray($payload['admin_user']);
        self::assertSame('admin', $payload['admin_user']['username']);
        self::assertSame('admin@example.com', $payload['admin_user']['email']);
        self::assertIsString($payload['generated_password']);
        self::assertGreaterThanOrEqual(24, strlen($payload['generated_password']));
        self::assertArrayNotHasKey('agent_token', $payload);

        $connection = $container->get(ConnectionInterface::class);
        self::assertInstanceOf(ConnectionInterface::class, $connection);
        $schema = $connection->schema();
        foreach (self::EXPECTED_TABLES as $table) {
            self::assertTrue($schema->hasTable($table), sprintf('Expected table "%s" to exist.', $table));
        }

        $roles = $container->get(RoleRepositoryInterface::class);
        self::assertInstanceOf(RoleRepositoryInterface::class, $roles);
        $adminRole = $roles->findByName('admin');
        self::assertNotNull($adminRole);
        self::assertSame(SiteInstallCommand::ADMIN_ROLE_ID, $adminRole->id);
        self::assertSame(['*'], $adminRole->permissions);

        $anonymousRole = $roles->findById(AuthenticatedActor::ANONYMOUS_ROLE_ID);
        self::assertNotNull($anonymousRole);
        self::assertSame(AuthenticatedActor::ANONYMOUS_ROLE_ID, $anonymousRole->id);
        self::assertSame(AuthenticatedActor::ANONYMOUS_ROLE_NAME, $anonymousRole->name);
        self::assertSame(SiteInstallCommand::ANONYMOUS_ROLE_LABEL, $anonymousRole->label);
        self::assertSame([], $anonymousRole->permissions);

        $users = $container->get(UserRepositoryInterface::class);
        self::assertInstanceOf(DatabaseUserRepository::class, $users);
        $adminUser = $users->findByUsername('admin');
        self::assertNotNull($adminUser);
        self::assertContains($adminRole->id, $adminUser->roleIds);
        self::assertNotContains(AuthenticatedActor::ANONYMOUS_ROLE_ID, $adminUser->roleIds);
        self::assertTrue($users->verifyPassword($adminUser, $payload['generated_password']));
    }

    public function testFreshInstallOnSqliteWhenExtensionLoaded(): void
    {
        if (!extension_loaded('pdo_sqlite')) {
            self::markTestSkipped('ext-pdo_sqlite is not loaded in this PHP environment.');
        }

        $dbPath = $this->tempDir . '/var/phrame.sqlite';
        $kernel = AppBootstrap::boot(new AppConfig(
            projectRoot: $this->tempDir,
            dsn: 'sqlite:' . $dbPath,
            configSyncDir: $this->tempDir . '/config/sync',
            logging: self::testLogging(),
        ));
        $container = $kernel->container();
        $cli = $container->get(CliApplication::class);
        self::assertInstanceOf(CliApplication::class, $cli);

        [$exitCode, $stdout, $stderr] = $this->runCli($cli, [
            'bin/phrame',
            'site:install',
            '--admin-user=rootadmin',
            '--admin-email=root@example.org',
            '--admin-password=Sup3rSecretPassword!',
            '--json',
        ]);

        self::assertSame(ExitCode::Ok, $exitCode);
        self::assertSame('', $stderr);

        $payload = $this->decodeJson($stdout);
        self::assertTrue($payload['ok']);
        self::assertTrue($payload['anonymous_role_created']);
        self::assertSame([
            'id' => AuthenticatedActor::ANONYMOUS_ROLE_ID,
            'name' => AuthenticatedActor::ANONYMOUS_ROLE_NAME,
            'label' => SiteInstallCommand::ANONYMOUS_ROLE_LABEL,
            'permissions' => [],
        ], $payload['anonymous_role']);
        self::assertTrue($payload['admin_created']);
        self::assertArrayNotHasKey('generated_password', $payload);
        self::assertArrayNotHasKey('agent_token', $payload);
        self::assertIsArray($payload['admin_user']);
        self::assertSame('rootadmin', $payload['admin_user']['username']);
        self::assertSame('root@example.org', $payload['admin_user']['email']);

        $connection = $container->get(ConnectionInterface::class);
        self::assertInstanceOf(ConnectionInterface::class, $connection);
        foreach (self::EXPECTED_TABLES as $table) {
            self::assertTrue($connection->schema()->hasTable($table), sprintf('Expected SQLite table "%s" to exist.', $table));
        }

        $users = $container->get(UserRepositoryInterface::class);
        self::assertInstanceOf(DatabaseUserRepository::class, $users);
        $adminUser = $users->findByUsername('rootadmin');
        self::assertNotNull($adminUser);
        self::assertTrue($users->verifyPassword($adminUser, 'Sup3rSecretPassword!'));

        $roles = $container->get(RoleRepositoryInterface::class);
        self::assertInstanceOf(RoleRepositoryInterface::class, $roles);
        $anonymousRole = $roles->findById(AuthenticatedActor::ANONYMOUS_ROLE_ID);
        self::assertNotNull($anonymousRole);
        self::assertSame([], $anonymousRole->permissions);
    }

    public function testSecondRunIsIdempotentAndPreservesExistingAdminPassword(): void
    {
        $kernel = AppBootstrap::boot(new AppConfig(
            projectRoot: $this->tempDir,
            dsn: 'memory://',
            configSyncDir: $this->tempDir . '/config/sync',
            logging: self::testLogging(),
        ));
        $container = $kernel->container();
        $cli = $container->get(CliApplication::class);
        self::assertInstanceOf(CliApplication::class, $cli);

        [$firstExit, $firstStdout] = $this->runCli($cli, [
            'bin/phrame',
            'site:install',
            '--admin-password=InitialPassword123!',
            '--json',
        ]);
        self::assertSame(ExitCode::Ok, $firstExit);
        $firstPayload = $this->decodeJson($firstStdout);
        self::assertTrue($firstPayload['anonymous_role_created']);
        self::assertTrue($firstPayload['admin_created']);

        $users = $container->get(UserRepositoryInterface::class);
        self::assertInstanceOf(DatabaseUserRepository::class, $users);
        $beforeUser = $users->findByUsername('admin');
        self::assertNotNull($beforeUser);
        $originalHash = $beforeUser->passwordHash();

        [$secondExit, $secondStdout, $secondStderr] = $this->runCli($cli, [
            'bin/phrame',
            'site:install',
            '--admin-password=AttemptedOverwrite999!',
            '--json',
        ]);
        self::assertSame(ExitCode::Ok, $secondExit);
        self::assertSame('', $secondStderr);

        $secondPayload = $this->decodeJson($secondStdout);
        self::assertTrue($secondPayload['ok']);
        self::assertFalse($secondPayload['anonymous_role_created']);
        self::assertFalse($secondPayload['admin_created']);
        self::assertArrayNotHasKey('generated_password', $secondPayload);

        $afterUser = $users->findByUsername('admin');
        self::assertNotNull($afterUser);
        self::assertSame($originalHash, $afterUser->passwordHash());
        self::assertTrue($users->verifyPassword($afterUser, 'InitialPassword123!'));
        self::assertFalse($users->verifyPassword($afterUser, 'AttemptedOverwrite999!'));
    }

    public function testReRunAssignsAdminRoleIfExistingUserLacksIt(): void
    {
        $kernel = AppBootstrap::boot(new AppConfig(
            projectRoot: $this->tempDir,
            dsn: 'memory://',
            configSyncDir: $this->tempDir . '/config/sync',
            logging: self::testLogging(),
        ));
        $container = $kernel->container();
        $users = $container->get(UserRepositoryInterface::class);
        self::assertInstanceOf(DatabaseUserRepository::class, $users);

        $now = (new SystemClock())->now();
        $users->save(new User(
            id: 'usr_existing',
            username: 'admin',
            email: 'admin@example.com',
            active: true,
            roleIds: [],
            createdAt: $now,
            updatedAt: $now,
            passwordHash: $users->hashPassword('KeepMyPassword!'),
        ));

        $cli = $container->get(CliApplication::class);
        self::assertInstanceOf(CliApplication::class, $cli);

        [$exitCode, $stdout] = $this->runCli($cli, ['bin/phrame', 'site:install', '--json']);
        self::assertSame(ExitCode::Ok, $exitCode);

        $payload = $this->decodeJson($stdout);
        self::assertFalse($payload['admin_created']);
        self::assertIsArray($payload['admin_user']);
        self::assertSame([SiteInstallCommand::ADMIN_ROLE_ID], $payload['admin_user']['role_ids']);
        self::assertArrayNotHasKey('roleIds', $payload['admin_user']);

        $reloaded = $users->findByUsername('admin');
        self::assertNotNull($reloaded);
        self::assertTrue($users->verifyPassword($reloaded, 'KeepMyPassword!'));
    }

    public function testIssueAgentTokenWithCustomScopesAuthenticatesCleanly(): void
    {
        $kernel = AppBootstrap::boot(new AppConfig(
            projectRoot: $this->tempDir,
            dsn: 'memory://',
            configSyncDir: $this->tempDir . '/config/sync',
            logging: self::testLogging(),
        ));
        $container = $kernel->container();
        $cli = $container->get(CliApplication::class);
        self::assertInstanceOf(CliApplication::class, $cli);

        [$exitCode, $stdout, $stderr] = $this->runCli($cli, [
            'bin/phrame',
            'site:install',
            '--issue-agent-token',
            '--agent-name=ci-content-bot',
            '--agent-scopes=schema.read, entity.content.article.create, schema.read',
            '--json',
        ]);

        self::assertSame(ExitCode::Ok, $exitCode);
        self::assertSame('', $stderr);

        $payload = $this->decodeJson($stdout);
        self::assertIsArray($payload['admin_user']);
        self::assertIsArray($payload['agent_token']);
        self::assertSame('ci-content-bot', $payload['agent_token']['name']);
        self::assertSame(['schema.read', 'entity.content.article.create'], $payload['agent_token']['scopes']);
        self::assertSame($payload['admin_user']['id'], $payload['agent_token']['on_behalf_of']);
        self::assertIsString($payload['agent_token']['plaintext_token']);
        self::assertStringStartsWith(AgentTokenManager::TOKEN_PREFIX, $payload['agent_token']['plaintext_token']);

        $authenticator = $container->get(TokenAuthenticatorInterface::class);
        self::assertInstanceOf(TokenAuthenticatorInterface::class, $authenticator);
        $actor = $authenticator->authenticate($payload['agent_token']['plaintext_token']);

        self::assertSame($payload['agent_token']['id'], $actor->id());
        self::assertSame(['schema.read', 'entity.content.article.create'], $actor->scopes());
        self::assertSame($payload['admin_user']['id'], $actor->onBehalfOf());
    }

    public function testHumanReadableOutputDisplaysTableAndOneTimeSecrets(): void
    {
        $kernel = AppBootstrap::boot(new AppConfig(
            projectRoot: $this->tempDir,
            dsn: 'memory://',
            configSyncDir: $this->tempDir . '/config/sync',
            logging: self::testLogging(),
        ));
        $cli = $kernel->container()->get(CliApplication::class);
        self::assertInstanceOf(CliApplication::class, $cli);

        [$exitCode, $stdout, $stderr] = $this->runCli($cli, [
            'bin/phrame',
            'site:install',
            '--issue-agent-token',
        ]);

        self::assertSame(ExitCode::Ok, $exitCode);
        self::assertSame('', $stderr);
        self::assertStringContainsString('PhrameCMS installation complete.', $stdout);
        self::assertStringContainsString('Modules config', $stdout);
        self::assertStringContainsString('Anonymous role', $stdout);
        self::assertStringContainsString('anonymous (role_anonymous, created)', $stdout);
        self::assertStringContainsString('Generated password (shown once)', $stdout);
        self::assertStringContainsString('Agent token (shown once)', $stdout);
        self::assertStringContainsString(AgentTokenManager::TOKEN_PREFIX, $stdout);
        self::assertStringContainsString('admin <admin@example.com> (created)', $stdout);

        [$secondExit, $secondStdout] = $this->runCli($cli, ['bin/phrame', 'site:install']);
        self::assertSame(ExitCode::Ok, $secondExit);
        self::assertStringContainsString('anonymous (role_anonymous, existing)', $secondStdout);
        self::assertStringContainsString('admin <admin@example.com> (existing)', $secondStdout);
        self::assertStringNotContainsString('Generated password', $secondStdout);
        self::assertStringNotContainsString('Agent token (shown once)', $secondStdout);
    }

    /**
     * @return iterable<string, array{list<string>}>
     */
    public static function invalidInputProvider(): iterable
    {
        yield 'invalid email' => [['bin/phrame', 'site:install', '--admin-email=not-an-email']];
        yield 'empty email' => [['bin/phrame', 'site:install', '--admin-email=   ']];
        yield 'empty username' => [['bin/phrame', 'site:install', '--admin-user=']];
        yield 'whitespace username' => [['bin/phrame', 'site:install', '--admin-user=   ']];
        yield 'empty password' => [['bin/phrame', 'site:install', '--admin-password=']];
        yield 'too short password (7 chars)' => [['bin/phrame', 'site:install', '--admin-password=1234567']];
        yield 'empty agent name' => [['bin/phrame', 'site:install', '--agent-name=   ']];
        yield 'empty scopes' => [['bin/phrame', 'site:install', '--agent-scopes=']];
        yield 'commas only scopes' => [['bin/phrame', 'site:install', '--issue-agent-token', '--agent-scopes= , , ']];
    }

    /**
     * @param list<string> $argv
     */
    #[DataProvider('invalidInputProvider')]
    public function testValidationFailureReturnsExitCodeValidationError(array $argv): void
    {
        $kernel = AppBootstrap::boot(new AppConfig(
            projectRoot: $this->tempDir,
            dsn: 'memory://',
            configSyncDir: $this->tempDir . '/config/sync',
            logging: self::testLogging(),
        ));
        $cli = $kernel->container()->get(CliApplication::class);
        self::assertInstanceOf(CliApplication::class, $cli);

        [$exitCode, $stdout] = $this->runCli($cli, [...$argv, '--json']);

        self::assertSame(ExitCode::ValidationError, $exitCode);
        self::assertSame(2, $exitCode->value);

        $payload = $this->decodeJson($stdout);
        self::assertFalse($payload['ok']);
        self::assertSame(2, $payload['exit_code']);
        self::assertArrayNotHasKey('exitCode', $payload);
    }

    public function testAcceptsMinimumEightCharAdminPasswordAndRejectsDuplicateAdminEmail(): void
    {
        $kernel = AppBootstrap::boot(new AppConfig(
            projectRoot: $this->tempDir,
            dsn: 'memory://',
            configSyncDir: $this->tempDir . '/config/sync',
            logging: self::testLogging(),
        ));
        $cli = $kernel->container()->get(CliApplication::class);
        self::assertInstanceOf(CliApplication::class, $cli);

        // Exactly 8 characters passes minimum length boundary
        [$firstExit, $firstStdout, $firstStderr] = $this->runCli($cli, [
            'bin/phrame',
            'site:install',
            '--admin-user=primary',
            '--admin-email=admin@example.com',
            '--admin-password=12345678',
            '--json',
        ]);
        self::assertSame(ExitCode::Ok, $firstExit);
        self::assertSame('', $firstStderr);
        self::assertTrue($this->decodeJson($firstStdout)['ok']);

        // Different username with colliding email (case-insensitive) fails with ValidationError (exit code 2)
        [$dupExit, $dupStdout] = $this->runCli($cli, [
            'bin/phrame',
            'site:install',
            '--admin-user=secondary',
            '--admin-email=ADMIN@EXAMPLE.COM',
            '--admin-password=ValidPassword123!',
            '--json',
        ]);
        self::assertSame(ExitCode::ValidationError, $dupExit);
        $dupPayload = $this->decodeJson($dupStdout);
        self::assertFalse($dupPayload['ok']);
        self::assertSame(2, $dupPayload['exit_code']);
        self::assertArrayNotHasKey('exitCode', $dupPayload);
        self::assertIsArray($dupPayload['error'] ?? null);
        self::assertSame('validation_error', $dupPayload['error']['code'] ?? null);
        self::assertSame(ValidationException::class, $dupPayload['error']['type'] ?? null);
        self::assertIsString($dupPayload['error']['message'] ?? null);
        self::assertStringContainsString('already in use', $dupPayload['error']['message']);
    }

    public function testSurfacesDuplicateUserExceptionOnSaveAsValidationException(): void
    {
        $kernel = AppBootstrap::boot(new AppConfig(
            projectRoot: $this->tempDir,
            dsn: 'memory://',
            configSyncDir: $this->tempDir . '/config/sync',
            logging: self::testLogging(),
        ));
        $container = $kernel->container();
        $runner = $container->get(SchemaInstallRunner::class);
        $roles = $container->get(RoleRepositoryInterface::class);
        $agentTokenManager = $container->get(AgentTokenManager::class);
        self::assertInstanceOf(SchemaInstallRunner::class, $runner);
        self::assertInstanceOf(RoleRepositoryInterface::class, $roles);
        self::assertInstanceOf(AgentTokenManager::class, $agentTokenManager);

        $racyUsers = new class implements UserRepositoryInterface {
            public function findById(string $id): ?User
            {
                return null;
            }

            public function findByUsername(string $username): ?User
            {
                return null;
            }

            public function findByEmail(string $email): ?User
            {
                return null;
            }

            public function save(User $user): void
            {
                throw new DuplicateUserException('A user with email "admin@example.com" already exists.');
            }

            public function list(int $limit = 50, int $offset = 0): array
            {
                return [];
            }

            public function assignRole(string $userId, string $roleId): void {}

            public function revokeRole(string $userId, string $roleId): void {}
        };

        $command = new SiteInstallCommand(
            schemaInstallRunner: $runner,
            roles: $roles,
            users: $racyUsers,
            agentTokenManager: $agentTokenManager,
            clock: new SystemClock(),
        );
        $cli = new CliApplication([$command]);

        [$exitCode, $stdout] = $this->runCli($cli, [
            'bin/phrame',
            'site:install',
            '--admin-password=ValidPassword123!',
            '--json',
        ]);

        self::assertSame(ExitCode::ValidationError, $exitCode);
        $payload = $this->decodeJson($stdout);
        self::assertFalse($payload['ok']);
        self::assertIsArray($payload['error'] ?? null);
        self::assertSame('validation_error', $payload['error']['code'] ?? null);
        self::assertSame(ValidationException::class, $payload['error']['type'] ?? null);
    }

    public function testSkipsDatabaseConfigEnsureSchemaForNonDatabaseStorages(): void
    {
        $kernel = AppBootstrap::boot(new AppConfig(
            projectRoot: $this->tempDir,
            dsn: 'memory://',
            configSyncDir: $this->tempDir . '/config/sync',
            logging: self::testLogging(),
        ));
        $container = $kernel->container();
        TestSiteSeeder::seedAdminUserOnly($container);

        $userSchemaInstaller = $container->get(UserSchemaInstaller::class);
        $entitySchemaInstaller = $container->get(EntitySchemaInstaller::class);
        $roles = $container->get(RoleRepositoryInterface::class);
        $users = $container->get(UserRepositoryInterface::class);
        $agentTokenManager = $container->get(AgentTokenManager::class);

        self::assertInstanceOf(UserSchemaInstaller::class, $userSchemaInstaller);
        self::assertInstanceOf(EntitySchemaInstaller::class, $entitySchemaInstaller);
        self::assertInstanceOf(RoleRepositoryInterface::class, $roles);
        self::assertInstanceOf(UserRepositoryInterface::class, $users);
        self::assertInstanceOf(AgentTokenManager::class, $agentTokenManager);

        $proposalConnection = new InMemoryConnection();
        $proposalSchemaInstaller = new ProposalSchemaInstaller($proposalConnection);
        self::assertFalse($proposalConnection->schema()->hasTable('phrame_proposals'));

        $runner = new SchemaInstallRunner([
            new ConfigDatabaseSchemaInstaller(
                new InMemoryConfigStorage(),
                new InMemorySnapshotStore(),
            ),
            $userSchemaInstaller,
            $entitySchemaInstaller,
            $proposalSchemaInstaller,
        ]);

        $command = new SiteInstallCommand(
            schemaInstallRunner: $runner,
            roles: $roles,
            users: $users,
            agentTokenManager: $agentTokenManager,
            clock: new SystemClock(),
        );

        $capturedJson = null;
        $output = new class ($capturedJson) implements CliOutputInterface {
            /**
             * @param array<array-key, mixed>|null $captured
             */
            public function __construct(public ?array &$captured) {}

            public function writeln(string $line): void {}

            public function error(string $line): void {}

            /** @param array<array-key, mixed> $payload */
            public function json(array $payload): void
            {
                $this->captured = $payload;
            }

            /** @param list<string> $headers @param list<list<string>> $rows */
            public function table(array $headers, array $rows): void {}

            public function isJsonMode(): bool
            {
                return true;
            }
        };

        $exitCode = $command->execute(new CliInput('site:install', jsonMode: true), $output);

        self::assertSame(ExitCode::Ok, $exitCode);
        self::assertIsArray($capturedJson);
        self::assertFalse($capturedJson['modules_config_created']);
        self::assertSame([
            'phrame_users',
            'phrame_roles',
            'phrame_user_roles',
            'phrame_agent_tokens',
            'phrame_audit_log',
            'phrame_sessions',
            'phrame_user_one_time_tokens',
            'phrame_entities',
            'phrame_entity_revisions',
            'phrame_entity_references',
            'phrame_entity_field_index',
            'phrame_entity_unique_values',
            'phrame_proposals',
        ], $capturedJson['schemas_installed']);
        self::assertTrue($proposalConnection->schema()->hasTable('phrame_proposals'));
    }

    public function testInstallsAndReportsCustomSchemaInstallerModuleInJsonAndTableOutput(): void
    {
        $kernel = AppBootstrap::boot(
            new AppConfig(
                projectRoot: $this->tempDir,
                dsn: 'memory://',
                configSyncDir: $this->tempDir . '/config/sync',
                logging: self::testLogging(),
            ),
            extraModules: [new FullStackCustomModule()],
        );
        $container = $kernel->container();
        TestSiteSeeder::seedAdminUserOnly($container);
        $cli = $container->get(CliApplication::class);
        $connection = $container->get(ConnectionInterface::class);
        self::assertInstanceOf(CliApplication::class, $cli);
        self::assertInstanceOf(ConnectionInterface::class, $connection);

        self::assertFalse($connection->schema()->hasTable(FullStackCustomModule::TABLE_NAME));

        [$jsonExit, $jsonStdout, $jsonStderr] = $this->runCli($cli, ['bin/phrame', 'site:install', '--json']);
        self::assertSame(ExitCode::Ok, $jsonExit);
        self::assertSame('', $jsonStderr);
        self::assertTrue($connection->schema()->hasTable(FullStackCustomModule::TABLE_NAME));

        $payload = $this->decodeJson($jsonStdout);
        self::assertIsArray($payload['schemas_installed']);
        self::assertContains(FullStackCustomModule::TABLE_NAME, $payload['schemas_installed']);
        self::assertIsArray($payload['schema_installers']);
        self::assertContains(FullStackCustomModule::NAME, $payload['schema_installers']);
        self::assertIsArray($payload['tables_by_installer']);
        self::assertSame([FullStackCustomModule::TABLE_NAME], $payload['tables_by_installer'][FullStackCustomModule::NAME] ?? null);

        [$tableExit, $tableStdout, $tableStderr] = $this->runCli($cli, ['bin/phrame', 'site:install']);
        self::assertSame(ExitCode::Ok, $tableExit);
        self::assertSame('', $tableStderr);
        self::assertStringContainsString('Schema installers', $tableStdout);
        self::assertStringContainsString(FullStackCustomModule::NAME, $tableStdout);
        self::assertStringContainsString(FullStackCustomModule::TABLE_NAME, $tableStdout);
    }

    public function testScaffoldsModulesConfigFromExampleOnceAndNeverOverwritesExisting(): void
    {
        $exampleSource = file_get_contents(dirname(__DIR__, 2) . '/config/modules.php.example');
        self::assertIsString($exampleSource);

        mkdir($this->tempDir . '/config', 0o775, true);
        file_put_contents($this->tempDir . '/config/modules.php.example', $exampleSource);
        $targetPath = $this->tempDir . '/config/modules.php';
        self::assertFileDoesNotExist($targetPath);

        $kernel = AppBootstrap::boot(new AppConfig(
            projectRoot: $this->tempDir,
            dsn: 'memory://',
            configSyncDir: $this->tempDir . '/config/sync',
            logging: self::testLogging(),
        ));
        TestSiteSeeder::seed($kernel->container());
        $cli = $kernel->container()->get(CliApplication::class);
        self::assertInstanceOf(CliApplication::class, $cli);

        // First run scaffolds config/modules.php from config/modules.php.example
        [$firstExit, $firstStdout, $firstStderr] = $this->runCli($cli, ['bin/phrame', 'site:install', '--json']);
        self::assertSame(ExitCode::Ok, $firstExit);
        self::assertSame('', $firstStderr);
        $firstPayload = $this->decodeJson($firstStdout);
        self::assertTrue($firstPayload['ok']);
        self::assertTrue($firstPayload['modules_config_created']);
        self::assertFileExists($targetPath);
        self::assertSame($exampleSource, file_get_contents($targetPath));

        // Customize config/modules.php as a site developer would
        $customized = sprintf(
            "<?php\n\ndeclare(strict_types=1);\n\nreturn [\n    \\%s::class,\n];\n",
            FullStackCustomModule::class,
        );
        file_put_contents($targetPath, $customized);

        // Second run MUST be idempotent and never overwrite the customized file
        [$secondExit, $secondStdout, $secondStderr] = $this->runCli($cli, ['bin/phrame', 'site:install', '--json']);
        self::assertSame(ExitCode::Ok, $secondExit);
        self::assertSame('', $secondStderr);
        $secondPayload = $this->decodeJson($secondStdout);
        self::assertTrue($secondPayload['ok']);
        self::assertFalse($secondPayload['modules_config_created']);
        self::assertSame($customized, file_get_contents($targetPath));

        // Human-readable output reports existing modules config
        [$tableExit, $tableStdout, $tableStderr] = $this->runCli($cli, ['bin/phrame', 'site:install']);
        self::assertSame(ExitCode::Ok, $tableExit);
        self::assertSame('', $tableStderr);
        self::assertStringContainsString('Modules config', $tableStdout);
        self::assertStringContainsString('config/modules.php (existing)', $tableStdout);
    }

    public function testHumanReadableOutputReportsCreatedModulesConfigAndSkippedWhenExampleMissing(): void
    {
        $exampleSource = "<?php\n\ndeclare(strict_types=1);\n\nreturn [];\n";
        mkdir($this->tempDir . '/config', 0o775, true);
        file_put_contents($this->tempDir . '/config/modules.php.example', $exampleSource);

        $kernel = AppBootstrap::boot(new AppConfig(
            projectRoot: $this->tempDir . '/',
            dsn: 'memory://',
            configSyncDir: $this->tempDir . '/config/sync',
            logging: self::testLogging(),
        ));
        TestSiteSeeder::seed($kernel->container());
        $cli = $kernel->container()->get(CliApplication::class);
        self::assertInstanceOf(CliApplication::class, $cli);

        [$firstExit, $firstStdout, $firstStderr] = $this->runCli($cli, ['bin/phrame', 'site:install']);
        self::assertSame(ExitCode::Ok, $firstExit);
        self::assertSame('', $firstStderr);
        self::assertStringContainsString('config/modules.php (created)', $firstStdout);
        self::assertFileExists($this->tempDir . '/config/modules.php');
        self::assertSame($exampleSource, file_get_contents($this->tempDir . '/config/modules.php'));

        // Removing both config/modules.php and config/modules.php.example skips scaffolding cleanly
        unlink($this->tempDir . '/config/modules.php');
        unlink($this->tempDir . '/config/modules.php.example');

        [$skippedExit, $skippedStdout, $skippedStderr] = $this->runCli($cli, ['bin/phrame', 'site:install']);
        self::assertSame(ExitCode::Ok, $skippedExit);
        self::assertSame('', $skippedStderr);
        self::assertStringNotContainsString('config/modules.php (created)', $skippedStdout);
        self::assertStringNotContainsString('config/modules.php (existing)', $skippedStdout);
        self::assertFileDoesNotExist($this->tempDir . '/config/modules.php');
    }

    public function testSkipsModulesConfigScaffoldingWhenProjectRootIsWhitespace(): void
    {
        $kernel = AppBootstrap::boot(new AppConfig(
            projectRoot: $this->tempDir,
            dsn: 'memory://',
            configSyncDir: $this->tempDir . '/config/sync',
            logging: self::testLogging(),
        ));
        $container = $kernel->container();
        TestSiteSeeder::seed($container);
        $runner = $container->get(SchemaInstallRunner::class);
        $roles = $container->get(RoleRepositoryInterface::class);
        $users = $container->get(UserRepositoryInterface::class);
        $agentTokenManager = $container->get(AgentTokenManager::class);

        self::assertInstanceOf(SchemaInstallRunner::class, $runner);
        self::assertInstanceOf(RoleRepositoryInterface::class, $roles);
        self::assertInstanceOf(UserRepositoryInterface::class, $users);
        self::assertInstanceOf(AgentTokenManager::class, $agentTokenManager);

        $command = new SiteInstallCommand(
            schemaInstallRunner: $runner,
            roles: $roles,
            users: $users,
            agentTokenManager: $agentTokenManager,
            clock: new SystemClock(),
            projectRoot: '   ',
        );

        $capturedJson = null;
        $output = new class ($capturedJson) implements CliOutputInterface {
            /**
             * @param array<array-key, mixed>|null $captured
             */
            public function __construct(public ?array &$captured) {}

            public function writeln(string $line): void {}

            public function error(string $line): void {}

            /** @param array<array-key, mixed> $payload */
            public function json(array $payload): void
            {
                $this->captured = $payload;
            }

            /** @param list<string> $headers @param list<list<string>> $rows */
            public function table(array $headers, array $rows): void {}

            public function isJsonMode(): bool
            {
                return true;
            }
        };

        $exitCode = $command->execute(new CliInput('site:install', jsonMode: true), $output);
        self::assertSame(ExitCode::Ok, $exitCode);
        self::assertIsArray($capturedJson);
        self::assertFalse($capturedJson['modules_config_created']);
    }

    public function testReRunPreservesExistingAnonymousRolePermissionsAndLabel(): void
    {
        $kernel = AppBootstrap::boot(new AppConfig(
            projectRoot: $this->tempDir,
            dsn: 'memory://',
            configSyncDir: $this->tempDir . '/config/sync',
            logging: self::testLogging(),
        ));
        $container = $kernel->container();
        TestSiteSeeder::seedAdminUserOnly($container);

        $cli = $container->get(CliApplication::class);
        $roles = $container->get(RoleRepositoryInterface::class);
        self::assertInstanceOf(CliApplication::class, $cli);
        self::assertInstanceOf(RoleRepositoryInterface::class, $roles);

        [$firstExit, $firstStdout, $firstStderr] = $this->runCli($cli, ['bin/phrame', 'site:install', '--json']);
        self::assertSame(ExitCode::Ok, $firstExit);
        self::assertSame('', $firstStderr);

        $firstPayload = $this->decodeJson($firstStdout);
        self::assertTrue($firstPayload['anonymous_role_created']);
        self::assertSame([
            'id' => AuthenticatedActor::ANONYMOUS_ROLE_ID,
            'name' => AuthenticatedActor::ANONYMOUS_ROLE_NAME,
            'label' => SiteInstallCommand::ANONYMOUS_ROLE_LABEL,
            'permissions' => [],
        ], $firstPayload['anonymous_role']);

        // Grant read_published permissions and customize label on role_anonymous
        $roles->save(new Role(
            id: AuthenticatedActor::ANONYMOUS_ROLE_ID,
            name: AuthenticatedActor::ANONYMOUS_ROLE_NAME,
            label: 'Public Website Visitor',
            permissions: ['entity.content.article.read_published'],
        ));

        // Re-running site:install MUST preserve existing permissions and label untouched
        [$secondExit, $secondStdout, $secondStderr] = $this->runCli($cli, ['bin/phrame', 'site:install', '--json']);
        self::assertSame(ExitCode::Ok, $secondExit);
        self::assertSame('', $secondStderr);

        $secondPayload = $this->decodeJson($secondStdout);
        self::assertTrue($secondPayload['ok']);
        self::assertFalse($secondPayload['anonymous_role_created']);
        self::assertSame([
            'id' => AuthenticatedActor::ANONYMOUS_ROLE_ID,
            'name' => AuthenticatedActor::ANONYMOUS_ROLE_NAME,
            'label' => 'Public Website Visitor',
            'permissions' => ['entity.content.article.read_published'],
        ], $secondPayload['anonymous_role']);

        $reloaded = $roles->findById(AuthenticatedActor::ANONYMOUS_ROLE_ID);
        self::assertNotNull($reloaded);
        self::assertSame('Public Website Visitor', $reloaded->label);
        self::assertSame(['entity.content.article.read_published'], $reloaded->permissions);
    }

    public function testFreshInstallPreservesDenyByDefaultForAnonymousRequestsUntilPermissionGranted(): void
    {
        $kernel = AppBootstrap::boot(new AppConfig(
            projectRoot: $this->tempDir,
            dsn: 'memory://',
            configSyncDir: $this->tempDir . '/config/sync',
            logging: self::testLogging(),
        ));
        $container = $kernel->container();
        TestSiteSeeder::seedAdminUserOnly($container);

        $cli = $container->get(CliApplication::class);
        $authenticator = $container->get(TokenAuthenticatorInterface::class);
        $bus = $container->get(OperationBus::class);
        $httpKernel = $container->get(HttpKernel::class);
        self::assertInstanceOf(CliApplication::class, $cli);
        self::assertInstanceOf(TokenAuthenticatorInterface::class, $authenticator);
        self::assertInstanceOf(OperationBus::class, $bus);
        self::assertInstanceOf(HttpKernel::class, $httpKernel);

        [$installExit, $installStdout, $installStderr] = $this->runCli($cli, [
            'bin/phrame',
            'site:install',
            '--issue-agent-token',
            '--agent-name=install-check-bot',
            '--agent-scopes=*',
            '--json',
        ]);
        self::assertSame(ExitCode::Ok, $installExit);
        self::assertSame('', $installStderr);

        $installPayload = $this->decodeJson($installStdout);
        self::assertTrue($installPayload['anonymous_role_created']);
        self::assertIsArray($installPayload['anonymous_role']);
        self::assertSame([], $installPayload['anonymous_role']['permissions']);
        self::assertIsArray($installPayload['agent_token']);
        $adminToken = $installPayload['agent_token']['plaintext_token'];
        self::assertIsString($adminToken);
        $adminActor = $authenticator->authenticate($adminToken);

        // Provision a published content item via OperationBus
        $bus->execute(new OperationRequest(
            operation: 'entity_type.create',
            input: ['id' => 'content', 'label' => 'Content'],
            context: new ExecutionContext(actor: $adminActor, correlationId: 'anon-deny-1'),
        ));
        $bus->execute(new OperationRequest(
            operation: 'bundle.create',
            input: ['entity_type' => 'content', 'id' => 'article', 'label' => 'Article'],
            context: new ExecutionContext(actor: $adminActor, correlationId: 'anon-deny-2'),
        ));
        $bus->execute(new OperationRequest(
            operation: 'field_storage.create',
            input: ['entity_type' => 'content', 'name' => 'title', 'type' => 'string'],
            context: new ExecutionContext(actor: $adminActor, correlationId: 'anon-deny-3'),
        ));
        $bus->execute(new OperationRequest(
            operation: 'field_instance.attach',
            input: [
                'entity_type' => 'content',
                'bundle' => 'article',
                'field_name' => 'title',
                'label' => 'Title',
                'required' => true,
            ],
            context: new ExecutionContext(actor: $adminActor, correlationId: 'anon-deny-4'),
        ));
        $created = $bus->execute(new OperationRequest(
            operation: 'entity.create',
            input: [
                'entity_type' => 'content',
                'bundle' => 'article',
                'fields' => ['title' => 'Hello Anonymous World'],
            ],
            context: new ExecutionContext(actor: $adminActor, correlationId: 'anon-deny-5'),
        ));
        self::assertIsArray($created->data['entity'] ?? null);
        $articleId = $created->data['entity']['id'] ?? null;
        self::assertIsString($articleId);

        $bus->execute(new OperationRequest(
            operation: 'entity.transition',
            input: ['id' => $articleId, 'state' => 'published'],
            context: new ExecutionContext(actor: $adminActor, correlationId: 'anon-deny-6'),
        ));

        // Strict deny-by-default: even though role_anonymous is pre-seeded, it has zero permissions
        // so unauthenticated reads MUST still receive 401 Unauthorized.
        $deniedList = $httpKernel->handle(new ServerRequest('GET', '/api/v1/content/content/article'));
        self::assertSame(401, $deniedList->getStatusCode(), (string) $deniedList->getBody());

        $deniedGet = $httpKernel->handle(new ServerRequest(
            'GET',
            sprintf('/api/v1/content/content/article/%s', rawurlencode($articleId)),
        ));
        self::assertSame(401, $deniedGet->getStatusCode(), (string) $deniedGet->getBody());

        // Explicitly granting read_published on role_anonymous unlocks public published reads
        $bus->execute(new OperationRequest(
            operation: 'role.update',
            input: [
                'role_id' => AuthenticatedActor::ANONYMOUS_ROLE_ID,
                'permissions' => ['entity.content.article.read_published'],
            ],
            context: new ExecutionContext(actor: $adminActor, correlationId: 'anon-deny-7'),
        ));

        $allowedList = $httpKernel->handle(new ServerRequest('GET', '/api/v1/content/content/article'));
        self::assertSame(200, $allowedList->getStatusCode(), (string) $allowedList->getBody());

        $allowedGet = $httpKernel->handle(new ServerRequest(
            'GET',
            sprintf('/api/v1/content/content/article/%s', rawurlencode($articleId)),
        ));
        self::assertSame(200, $allowedGet->getStatusCode(), (string) $allowedGet->getBody());

        // Re-running site:install keeps the granted read_published permission intact
        [$reinstallExit, $reinstallStdout, $reinstallStderr] = $this->runCli($cli, ['bin/phrame', 'site:install', '--json']);
        self::assertSame(ExitCode::Ok, $reinstallExit);
        self::assertSame('', $reinstallStderr);
        $reinstallPayload = $this->decodeJson($reinstallStdout);
        self::assertFalse($reinstallPayload['anonymous_role_created']);
        self::assertIsArray($reinstallPayload['anonymous_role']);
        self::assertSame(['entity.content.article.read_published'], $reinstallPayload['anonymous_role']['permissions']);

        $stillAllowedGet = $httpKernel->handle(new ServerRequest(
            'GET',
            sprintf('/api/v1/content/content/article/%s', rawurlencode($articleId)),
        ));
        self::assertSame(200, $stillAllowedGet->getStatusCode(), (string) $stillAllowedGet->getBody());
    }

    public function testSiteInstallCommandHasZeroSymfonyConsoleImports(): void
    {
        $source = file_get_contents(dirname(__DIR__, 2) . '/src/Command/SiteInstallCommand.php');
        self::assertIsString($source);
        self::assertStringNotContainsString('Symfony\\Component\\Console', $source);
    }

    /**
     * @param list<string> $argv
     *
     * @return array{ExitCode, string, string}
     */
    private function runCli(CliApplication $cli, array $argv): array
    {
        $stdout = fopen('php://memory', 'wb+');
        $stderr = fopen('php://memory', 'wb+');
        self::assertIsResource($stdout);
        self::assertIsResource($stderr);

        try {
            $exitCode = $cli->run($argv, $stdout, $stderr);
            rewind($stdout);
            rewind($stderr);
            $out = stream_get_contents($stdout);
            $err = stream_get_contents($stderr);

            return [$exitCode, $out === false ? '' : $out, $err === false ? '' : $err];
        } finally {
            fclose($stdout);
            fclose($stderr);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeJson(string $raw): array
    {
        $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        $result = [];
        foreach ($decoded as $key => $value) {
            $result[(string) $key] = $value;
        }

        return $result;
    }

    private static function testLogging(): LoggingConfig
    {
        return new LoggingConfig(sinks: [LogSink::Null], registerErrorHandlers: false);
    }
}
