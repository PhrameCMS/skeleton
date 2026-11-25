<?php

declare(strict_types=1);

namespace App\Command;

use InvalidArgumentException;
use PhrameCms\Cli\Command\CliActor;
use PhrameCms\Cli\Contract\CommandInterface;
use PhrameCms\Cli\ExitCode;
use PhrameCms\Cli\Input\ArgumentDefinition;
use PhrameCms\Cli\Input\CliInput;
use PhrameCms\Cli\Input\OptionDefinition;
use PhrameCms\Cli\Output\CliOutputInterface;
use PhrameCms\Core\Operation\ExecutionContext;
use PhrameCms\Core\Operation\OperationBus;
use PhrameCms\Core\Operation\OperationRequest;
use PhrameCms\Core\Security\ActorType;
use PhrameCms\User\Contract\UserRepositoryInterface;
use PhrameCms\User\Operation\UserSetPasswordOperation;
use RuntimeException;

/**
 * Sets or resets a user account's password by delegating to the `user.set_password`
 * Core operation through `OperationBus`.
 */
final readonly class UserPasswordCommand implements CommandInterface
{
    public const string COMMAND_NAME = 'user:password';

    /** @var resource|null */
    private mixed $stdinStream;

    /**
     * @param resource|null $stdinStream Optional stream for `--password-stdin` (defaults to `php://stdin`)
     */
    public function __construct(
        private OperationBus $operationBus,
        private UserRepositoryInterface $users,
        mixed $stdinStream = null,
    ) {
        if ($stdinStream !== null && (!is_resource($stdinStream) || get_resource_type($stdinStream) !== 'stream')) {
            throw new InvalidArgumentException(sprintf(
                'stdinStream must be a valid stream resource or null, got %s.',
                get_debug_type($stdinStream),
            ));
        }

        $this->stdinStream = $stdinStream;
    }

    public function name(): string
    {
        return self::COMMAND_NAME;
    }

    public function description(): string
    {
        return 'Set or reset a user password via OperationBus (revokes active sessions by default)';
    }

    /**
     * @return list<ArgumentDefinition>
     */
    public function arguments(): array
    {
        return [
            new ArgumentDefinition(
                name: 'user',
                description: 'Target username or user ID',
                required: true,
            ),
        ];
    }

    /**
     * @return list<OptionDefinition>
     */
    public function options(): array
    {
        return [
            new OptionDefinition(
                name: 'password',
                shortcut: 'p',
                description: 'Explicit new password for the user',
                acceptsValue: true,
            ),
            new OptionDefinition(
                name: 'generate',
                description: 'Generate a cryptographically random password and display it once',
                acceptsValue: false,
                default: false,
            ),
            new OptionDefinition(
                name: 'password-stdin',
                description: 'Read the new password from stdin (avoids shell history exposure)',
                acceptsValue: false,
                default: false,
            ),
            new OptionDefinition(
                name: 'keep-sessions',
                description: 'Keep existing active user sessions instead of revoking them',
                acceptsValue: false,
                default: false,
            ),
        ];
    }

    public function execute(CliInput $input, CliOutputInterface $output): ExitCode
    {
        $rawUser = $input->argument('user');
        $identifier = is_string($rawUser) ? trim($rawUser) : '';
        if ($identifier === '') {
            return self::fail($output, ExitCode::ValidationError, 'validation_error', 'Target user identifier cannot be empty.');
        }

        $rawPasswordOption = $input->option('password');
        $hasPasswordOption = $rawPasswordOption !== null;
        $generate = $input->flag('generate');
        $passwordStdin = $input->flag('password-stdin');
        $keepSessions = $input->flag('keep-sessions');

        $sourceCount = ($hasPasswordOption ? 1 : 0) + ($generate ? 1 : 0) + ($passwordStdin ? 1 : 0);
        if ($sourceCount === 0) {
            return self::fail(
                $output,
                ExitCode::ValidationError,
                'validation_error',
                'Provide exactly one password source: --password, --generate, or --password-stdin.',
            );
        }

        if ($sourceCount > 1) {
            return self::fail(
                $output,
                ExitCode::ValidationError,
                'validation_error',
                'Options --password, --generate, and --password-stdin are mutually exclusive.',
            );
        }

        $user = $this->users->findByUsername($identifier) ?? $this->users->findById($identifier);
        if ($user === null) {
            return self::fail(
                $output,
                ExitCode::NotFound,
                'not_found',
                sprintf('User "%s" was not found.', $identifier),
            );
        }

        $generatedPassword = null;
        if ($generate) {
            $password = bin2hex(random_bytes(16));
            $generatedPassword = $password;
        } elseif ($passwordStdin) {
            $password = $this->readPasswordFromStdin();
        } else {
            if (!is_string($rawPasswordOption)) {
                return self::fail(
                    $output,
                    ExitCode::ValidationError,
                    'validation_error',
                    'Option --password must be a string.',
                );
            }
            $password = $rawPasswordOption;
        }

        $actor = new CliActor('cli', ActorType::Human, ['user.write']);
        $result = $this->operationBus->execute(new OperationRequest(
            operation: UserSetPasswordOperation::NAME,
            input: [
                'user_id' => $user->id,
                'password' => $password,
                'revoke_sessions' => !$keepSessions,
            ],
            context: new ExecutionContext(
                actor: $actor,
                correlationId: bin2hex(random_bytes(16)),
            ),
        ));

        $sessionsRevoked = ($result->data['sessions_revoked'] ?? false) === true;

        if ($output->isJsonMode()) {
            $payload = [
                'ok' => true,
                'user_id' => $user->id,
                'username' => $user->username,
                'sessions_revoked' => $sessionsRevoked,
            ];

            if ($generatedPassword !== null) {
                $payload['generated_password'] = $generatedPassword;
            }

            $output->json($payload);

            return ExitCode::Ok;
        }

        $output->writeln(sprintf('Password updated for user "%s".', $user->username));
        $rows = [
            ['User', sprintf('%s (%s)', $user->username, $user->id)],
            ['Sessions revoked', $sessionsRevoked ? 'yes' : 'no'],
        ];

        if ($generatedPassword !== null) {
            $rows[] = ['Generated password (shown once)', $generatedPassword];
        }

        $output->table(['Item', 'Value'], $rows);

        return ExitCode::Ok;
    }

    private function readPasswordFromStdin(): string
    {
        if ($this->stdinStream !== null) {
            $contents = stream_get_contents($this->stdinStream);
            if (!is_string($contents)) {
                throw new RuntimeException('Failed to read password from stdin stream.');
            }

            return rtrim($contents, "\r\n");
        }

        $stream = fopen('php://stdin', 'rb');
        if ($stream === false) {
            throw new RuntimeException('Unable to open php://stdin to read password.');
        }

        try {
            $contents = stream_get_contents($stream);
            if (!is_string($contents)) {
                throw new RuntimeException('Failed to read password from php://stdin.');
            }

            return rtrim($contents, "\r\n");
        } finally {
            fclose($stream);
        }
    }

    private static function fail(
        CliOutputInterface $output,
        ExitCode $exitCode,
        string $code,
        string $message,
    ): ExitCode {
        if ($output->isJsonMode()) {
            $output->json([
                'ok' => false,
                'exitCode' => $exitCode->value,
                'error' => [
                    'code' => $code,
                    'message' => $message,
                ],
            ]);
        } else {
            $output->error(sprintf('Error [%d]: %s', $exitCode->value, $message));
        }

        return $exitCode;
    }
}
