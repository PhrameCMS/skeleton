<?php

declare(strict_types=1);

namespace App\Tests\Command;

use App\AppBootstrap;
use App\AppConfig;
use App\Command\UserPasswordCommand;
use App\Tests\Fixtures\TestSiteSeeder;
use InvalidArgumentException;
use PhrameCms\Cli\CliApplication;
use PhrameCms\Cli\ExitCode;
use PhrameCms\Cli\Input\CliInput;
use PhrameCms\Cli\Output\CliOutputInterface;
use PhrameCms\Core\Operation\OperationBus;
use PhrameCms\Core\Security\ActorType;
use PhrameCms\Logging\Config\LoggingConfig;
use PhrameCms\Logging\Config\LogSink;
use PhrameCms\User\Contract\AuditRepositoryInterface;
use PhrameCms\User\Contract\SessionAuthenticatorInterface;
use PhrameCms\User\Contract\UserRepositoryInterface;
use PhrameCms\User\Exception\TokenRevokedException;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

final class UserPasswordCommandTest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/phrame-skeleton-user-password-' . bin2hex(random_bytes(8));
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

    public function testExplicitPasswordUpdatesHashRevokesSessionsAndDoesNotEchoSecret(): void
    {
        $env = $this->bootInstalledSite();
        $session = $env['sessions']->loginWithPassword('admin', 'InitialAdminPassword123!');

        $newPassword = 'SuperSecretResetPassword99!';
        [$exitCode, $stdout, $stderr] = $this->runCli($env['cli'], [
            'bin/phrame',
            'user:password',
            'admin',
            '--password=' . $newPassword,
        ]);

        self::assertSame(ExitCode::Ok, $exitCode);
        self::assertSame('', $stderr);
        self::assertStringContainsString('Password updated for user "admin".', $stdout);
        self::assertStringContainsString('Sessions revoked', $stdout);
        self::assertStringNotContainsString($newPassword, $stdout);

        // Audit record captures the trusted CLI human actor identity
        $auditRecords = $env['audit']->recent(limit: 1, operation: 'user.set_password');
        self::assertCount(1, $auditRecords);
        self::assertSame('cli', $auditRecords[0]->actorId);
        self::assertSame(ActorType::Human, $auditRecords[0]->actorType);

        // New password works; prior session was revoked
        $env['sessions']->loginWithPassword('admin', $newPassword);
        try {
            $env['sessions']->authenticate($session->plaintextToken);
            self::fail('Expected previous session to be revoked.');
        } catch (TokenRevokedException) {
            $this->addToAssertionCount(1);
        }

        // JSON mode also omits plaintext password when --password was supplied
        $secondPassword = 'SecondSecretResetPassword99!';
        [$jsonExit, $jsonStdout, $jsonStderr] = $this->runCli($env['cli'], [
            'bin/phrame',
            'user:password',
            'admin',
            '--password=' . $secondPassword,
            '--json',
        ]);

        self::assertSame(ExitCode::Ok, $jsonExit);
        self::assertSame('', $jsonStderr);
        self::assertStringNotContainsString($secondPassword, $jsonStdout);
        $payload = $this->decodeJson($jsonStdout);
        self::assertTrue($payload['ok']);
        self::assertSame('admin', $payload['username']);
        self::assertTrue($payload['sessions_revoked']);
        self::assertArrayNotHasKey('generated_password', $payload);
    }

    public function testGenerateOptionProducesWorkingPasswordAndPrintsItOnce(): void
    {
        $env = $this->bootInstalledSite();

        [$jsonExit, $jsonStdout, $jsonStderr] = $this->runCli($env['cli'], [
            'bin/phrame',
            'user:password',
            'admin',
            '--generate',
            '--json',
        ]);

        self::assertSame(ExitCode::Ok, $jsonExit);
        self::assertSame('', $jsonStderr);
        $payload = $this->decodeJson($jsonStdout);
        self::assertTrue($payload['ok']);
        self::assertSame('admin', $payload['username']);
        self::assertTrue($payload['sessions_revoked']);
        self::assertIsString($payload['generated_password']);
        self::assertSame(32, strlen($payload['generated_password']));

        $env['sessions']->loginWithPassword('admin', $payload['generated_password']);

        // Human-readable output also displays generated password
        [$textExit, $textStdout, $textStderr] = $this->runCli($env['cli'], [
            'bin/phrame',
            'user:password',
            'admin',
            '--generate',
        ]);
        self::assertSame(ExitCode::Ok, $textExit);
        self::assertSame('', $textStderr);
        self::assertStringContainsString('Generated password (shown once)', $textStdout);
    }

    public function testPasswordStdinReadsFromInjectedStreamWithoutEchoingAndSupportsUserId(): void
    {
        $env = $this->bootInstalledSite();
        $admin = $env['users']->findByUsername('admin');
        self::assertNotNull($admin);

        $stdinSecret = 'StreamProvidedPassword#2026';
        $stream = fopen('php://memory', 'r+b');
        self::assertIsResource($stream);
        fwrite($stream, $stdinSecret . "\n");
        rewind($stream);

        $command = new UserPasswordCommand($env['bus'], $env['users'], $stream);
        $output = new class implements CliOutputInterface {
            /** @var array<array-key, mixed>|null */
            public ?array $lastJson = null;

            public function writeln(string $line): void {}

            public function error(string $line): void {}

            public function json(array $payload): void
            {
                $this->lastJson = $payload;
            }

            public function table(array $headers, array $rows): void {}

            public function isJsonMode(): bool
            {
                return true;
            }
        };

        $exitCode = $command->execute(
            new CliInput(
                command: UserPasswordCommand::COMMAND_NAME,
                arguments: ['user' => $admin->id],
                options: ['password-stdin' => true],
                jsonMode: true,
            ),
            $output,
        );
        fclose($stream);

        self::assertSame(ExitCode::Ok, $exitCode);
        self::assertIsArray($output->lastJson);
        self::assertTrue($output->lastJson['ok']);
        self::assertSame($admin->id, $output->lastJson['user_id']);
        self::assertArrayNotHasKey('generated_password', $output->lastJson);
        self::assertStringNotContainsString($stdinSecret, json_encode($output->lastJson, JSON_THROW_ON_ERROR));

        $env['sessions']->loginWithPassword('admin', $stdinSecret);
    }

    public function testKeepSessionsFlagPreservesExistingSessions(): void
    {
        $env = $this->bootInstalledSite();
        $existingSession = $env['sessions']->loginWithPassword('admin', 'InitialAdminPassword123!');

        [$exitCode, $stdout, $stderr] = $this->runCli($env['cli'], [
            'bin/phrame',
            'user:password',
            'admin',
            '--password=KeptSessionPassword123!',
            '--keep-sessions',
            '--json',
        ]);

        self::assertSame(ExitCode::Ok, $exitCode);
        self::assertSame('', $stderr);
        $payload = $this->decodeJson($stdout);
        self::assertFalse($payload['sessions_revoked']);

        $env['sessions']->loginWithPassword('admin', 'KeptSessionPassword123!');
        $auth = $env['sessions']->authenticate($existingSession->plaintextToken);
        self::assertSame('admin', $auth->actor->displayLabel());
    }

    public function testValidationAndNotFoundExitCodesInTextAndJsonModes(): void
    {
        $env = $this->bootInstalledSite();

        // Unknown user -> ExitCode::NotFound (4)
        [$notFoundExit, $notFoundOut, $notFoundErr] = $this->runCli($env['cli'], [
            'bin/phrame',
            'user:password',
            'ghost',
            '--generate',
        ]);
        self::assertSame(ExitCode::NotFound, $notFoundExit);
        self::assertSame('', $notFoundOut);
        self::assertStringContainsString('ghost', $notFoundErr);

        [$notFoundJsonExit, $notFoundJsonOut] = $this->runCli($env['cli'], [
            'bin/phrame',
            'user:password',
            'ghost',
            '--generate',
            '--json',
        ]);
        self::assertSame(ExitCode::NotFound, $notFoundJsonExit);
        $notFoundPayload = $this->decodeJson($notFoundJsonOut);
        self::assertFalse($notFoundPayload['ok']);
        self::assertSame(4, $notFoundPayload['exit_code']);
        self::assertArrayNotHasKey('exitCode', $notFoundPayload);
        self::assertIsArray($notFoundPayload['error'] ?? null);
        self::assertSame('not_found', $notFoundPayload['error']['code'] ?? null);
        self::assertSame('cli_error', $notFoundPayload['error']['type'] ?? null);
        self::assertIsString($notFoundPayload['error']['message'] ?? null);

        // Missing password source -> ExitCode::ValidationError (2)
        [$missingSourceExit, $missingSourceOut] = $this->runCli($env['cli'], [
            'bin/phrame',
            'user:password',
            'admin',
            '--json',
        ]);
        self::assertSame(ExitCode::ValidationError, $missingSourceExit);
        $missingSourcePayload = $this->decodeJson($missingSourceOut);
        self::assertFalse($missingSourcePayload['ok']);
        self::assertSame(2, $missingSourcePayload['exit_code']);
        self::assertArrayNotHasKey('exitCode', $missingSourcePayload);
        self::assertIsArray($missingSourcePayload['error'] ?? null);
        self::assertSame('validation_error', $missingSourcePayload['error']['code'] ?? null);
        self::assertSame('cli_error', $missingSourcePayload['error']['type'] ?? null);

        // Conflicting --password and --generate -> ExitCode::ValidationError (2)
        [$conflictExit, $conflictOut] = $this->runCli($env['cli'], [
            'bin/phrame',
            'user:password',
            'admin',
            '--password=ValidPassword123!',
            '--generate',
            '--json',
        ]);
        self::assertSame(ExitCode::ValidationError, $conflictExit);
        self::assertFalse($this->decodeJson($conflictOut)['ok']);

        // Too-short password -> ExitCode::ValidationError (2) from OperationBus schema validation
        [$shortExit, $shortOut] = $this->runCli($env['cli'], [
            'bin/phrame',
            'user:password',
            'admin',
            '--password=short',
            '--json',
        ]);
        self::assertSame(ExitCode::ValidationError, $shortExit);
        self::assertFalse($this->decodeJson($shortOut)['ok']);

        // Rejects invalid stdinStream constructor argument
        try {
            /** @phpstan-ignore argument.type */
            new UserPasswordCommand($env['bus'], $env['users'], 'not-a-stream');
            self::fail('Expected InvalidArgumentException for non-stream stdinStream.');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }
    }

    /**
     * @return array{
     *     cli: CliApplication,
     *     bus: OperationBus,
     *     users: UserRepositoryInterface,
     *     sessions: SessionAuthenticatorInterface,
     *     audit: AuditRepositoryInterface,
     * }
     */
    private function bootInstalledSite(): array
    {
        $kernel = AppBootstrap::boot(new AppConfig(
            projectRoot: $this->tempDir,
            dsn: 'memory://',
            configSyncDir: $this->tempDir . '/config/sync',
            logging: new LoggingConfig(sinks: [LogSink::Null], registerErrorHandlers: false),
        ));
        $container = $kernel->container();
        TestSiteSeeder::seed($container);

        $cli = $container->get(CliApplication::class);
        $bus = $container->get(OperationBus::class);
        $users = $container->get(UserRepositoryInterface::class);
        $sessions = $container->get(SessionAuthenticatorInterface::class);
        $audit = $container->get(AuditRepositoryInterface::class);

        self::assertInstanceOf(CliApplication::class, $cli);
        self::assertInstanceOf(OperationBus::class, $bus);
        self::assertInstanceOf(UserRepositoryInterface::class, $users);
        self::assertInstanceOf(SessionAuthenticatorInterface::class, $sessions);
        self::assertInstanceOf(AuditRepositoryInterface::class, $audit);

        return [
            'cli' => $cli,
            'bus' => $bus,
            'users' => $users,
            'sessions' => $sessions,
            'audit' => $audit,
        ];
    }

    /**
     * @param list<string> $argv
     *
     * @return array{ExitCode, string, string}
     */
    private function runCli(CliApplication $cli, array $argv): array
    {
        $stdout = fopen('php://memory', 'r+b');
        $stderr = fopen('php://memory', 'r+b');
        self::assertIsResource($stdout);
        self::assertIsResource($stderr);

        try {
            $exitCode = $cli->run($argv, $stdout, $stderr);
            rewind($stdout);
            rewind($stderr);
            $out = stream_get_contents($stdout);
            $err = stream_get_contents($stderr);
            self::assertIsString($out);
            self::assertIsString($err);

            return [$exitCode, $out, $err];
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
        /** @var array<string, mixed> $decoded */
        return $decoded;
    }
}
