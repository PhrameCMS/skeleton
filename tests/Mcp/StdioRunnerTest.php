<?php

declare(strict_types=1);

namespace App\Tests\Mcp;

use App\AppBootstrap;
use App\AppConfig;
use App\Mcp\StdioRunner;
use App\Tests\Fixtures\TestSiteSeeder;
use DateTimeImmutable;
use InvalidArgumentException;
use PhrameCms\Cli\ExitCode;
use PhrameCms\Core\Contract\ActorInterface;
use PhrameCms\Core\Contract\LogContextStoreInterface;
use PhrameCms\Core\Contract\LoggerChannelFactoryInterface;
use PhrameCms\Logging\Config\LoggingConfig;
use PhrameCms\Logging\Config\LogSink;
use PhrameCms\Mcp\Contract\McpServerInterface;
use PhrameCms\Mcp\Protocol\JsonRpcRequest;
use PhrameCms\Mcp\Protocol\JsonRpcResponse;
use PhrameCms\User\Contract\TokenAuthenticatorInterface;
use PhrameCms\User\Security\AgentTokenManager;
use PhrameCms\User\Security\AuthenticatedActor;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SensitiveParameter;
use SplFileInfo;

final class StdioRunnerTest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/phrame-skeleton-mcp-' . bin2hex(random_bytes(8));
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

    public function testMissingTokenReturnsAuthorizationDeniedWithStderrOnly(): void
    {
        [$runner] = $this->createRunner();

        [$exitCode, $stdout, $stderr] = $this->invokeRunner($runner, ['bin/phrame-mcp'], [], '');

        self::assertSame(ExitCode::AuthorizationDenied, $exitCode);
        self::assertSame(3, $exitCode->value);
        self::assertSame('', $stdout);
        self::assertStringContainsString('Authentication required', $stderr);
    }

    public function testEmptyTokenFlagsAndPostTerminatorTokenAreRejected(): void
    {
        [$runner] = $this->createRunner();

        foreach ([
            ['bin/phrame-mcp', '--token='],
            ['bin/phrame-mcp', '--token'],
            ['bin/phrame-mcp', '--token', '   '],
            ['bin/phrame-mcp', '--', '--token=phm_agent_ignored'],
        ] as $argv) {
            [$exitCode, $stdout, $stderr] = $this->invokeRunner($runner, $argv, ['PHRAME_MCP_TOKEN' => ''], '');
            self::assertSame(ExitCode::AuthorizationDenied, $exitCode);
            self::assertSame('', $stdout);
            self::assertNotSame('', $stderr);
        }
    }

    public function testInvalidRevokedAndExpiredTokensAreRejected(): void
    {
        [$runner, $tokenManager, $adminUserId] = $this->createRunner();

        // Invalid token
        [$exitInvalid, $stdoutInvalid, $stderrInvalid] = $this->invokeRunner(
            $runner,
            ['bin/phrame-mcp'],
            [StdioRunner::ENV_TOKEN_KEY => 'phm_agent_invalid_token'],
            '',
        );
        self::assertSame(ExitCode::AuthorizationDenied, $exitInvalid);
        self::assertSame('', $stdoutInvalid);
        self::assertStringContainsString('Authentication failed', $stderrInvalid);
        self::assertStringNotContainsString('phm_agent_invalid_token', $stderrInvalid);

        // Revoked token
        $revoked = $tokenManager->issue('revoked-bot', ['*'], $adminUserId);
        $tokenManager->revoke($revoked->token->id);

        [$exitRevoked, $stdoutRevoked, $stderrRevoked] = $this->invokeRunner(
            $runner,
            ['bin/phrame-mcp', '--token=' . $revoked->plaintextToken],
            [],
            '',
        );
        self::assertSame(ExitCode::AuthorizationDenied, $exitRevoked);
        self::assertSame('', $stdoutRevoked);
        self::assertStringContainsString('revoked', strtolower($stderrRevoked));

        // Expired token
        $expired = $tokenManager->issue(
            'expired-bot',
            ['*'],
            $adminUserId,
            expiresAt: new DateTimeImmutable('-1 hour'),
        );

        [$exitExpired, $stdoutExpired, $stderrExpired] = $this->invokeRunner(
            $runner,
            ['bin/phrame-mcp', '--token', $expired->plaintextToken],
            [],
            '',
        );
        self::assertSame(ExitCode::AuthorizationDenied, $exitExpired);
        self::assertSame('', $stdoutExpired);
        self::assertStringContainsString('expired', strtolower($stderrExpired));
    }

    public function testValidTokenDispatchesInitializeToolsListAndToolsCallOverStdio(): void
    {
        [$runner, $tokenManager, $adminUserId] = $this->createRunner();
        $issued = $tokenManager->issue('stdio-test-agent', ['*'], $adminUserId);

        $stdinLines = implode("\n", [
            json_encode([
                'jsonrpc' => '2.0',
                'id' => 1,
                'method' => 'initialize',
                'params' => [],
            ], JSON_THROW_ON_ERROR),
            json_encode([
                'jsonrpc' => '2.0',
                'id' => 2,
                'method' => 'tools/list',
                'params' => [],
            ], JSON_THROW_ON_ERROR),
            json_encode([
                'jsonrpc' => '2.0',
                'id' => 3,
                'method' => 'tools/call',
                'params' => [
                    'name' => 'config_list',
                    'arguments' => [],
                ],
            ], JSON_THROW_ON_ERROR),
        ]) . "\n";

        [$exitCode, $stdout, $stderr] = $this->invokeRunner(
            $runner,
            ['bin/phrame-mcp'],
            [StdioRunner::ENV_TOKEN_KEY => $issued->plaintextToken],
            $stdinLines,
        );

        self::assertSame(ExitCode::Ok, $exitCode);
        self::assertSame('', $stderr);

        $lines = array_values(array_filter(explode("\n", trim($stdout)), static fn(string $line): bool => $line !== ''));
        self::assertCount(3, $lines);

        $initResponse = json_decode($lines[0], true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($initResponse);
        self::assertSame(1, $initResponse['id']);
        self::assertIsArray($initResponse['result']);
        self::assertIsArray($initResponse['result']['serverInfo']);
        self::assertSame('phramecms-mcp', $initResponse['result']['serverInfo']['name']);

        $toolsResponse = json_decode($lines[1], true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($toolsResponse);
        self::assertSame(2, $toolsResponse['id']);
        self::assertIsArray($toolsResponse['result']);
        self::assertIsArray($toolsResponse['result']['tools']);
        self::assertNotEmpty($toolsResponse['result']['tools']);

        $callResponse = json_decode($lines[2], true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($callResponse);
        self::assertSame(3, $callResponse['id']);
        self::assertIsArray($callResponse['result']);
        self::assertArrayNotHasKey('error', $callResponse);
    }

    public function testCliTokenFlagOverridesInvalidEnvToken(): void
    {
        [$runner, $tokenManager, $adminUserId] = $this->createRunner();
        $issued = $tokenManager->issue('flag-precedence-agent', ['*'], $adminUserId);

        $request = json_encode([
            'jsonrpc' => '2.0',
            'id' => 'init-flag',
            'method' => 'initialize',
            'params' => [],
        ], JSON_THROW_ON_ERROR) . "\n";

        foreach ([
            ['bin/phrame-mcp', '--token=' . $issued->plaintextToken],
            ['bin/phrame-mcp', '--token', $issued->plaintextToken],
        ] as $argv) {
            [$exitCode, $stdout, $stderr] = $this->invokeRunner(
                $runner,
                $argv,
                [StdioRunner::ENV_TOKEN_KEY => 'phm_agent_wrong'],
                $request,
            );

            self::assertSame(ExitCode::Ok, $exitCode);
            self::assertSame('', $stderr);
            $decoded = json_decode(trim($stdout), true, 512, JSON_THROW_ON_ERROR);
            self::assertIsArray($decoded);
            self::assertSame('init-flag', $decoded['id']);
        }
    }

    public function testRejectsInvalidErrorStreamResource(): void
    {
        [$runner] = $this->createRunner();

        $this->expectException(InvalidArgumentException::class);
        /** @phpstan-ignore argument.type */
        $runner->run(['bin/phrame-mcp'], [], error: 'not-a-stream');
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testCustomErrorStreamDoesNotAlsoWriteToProcessStderr(): void
    {
        $auth = new class implements TokenAuthenticatorInterface {
            public function authenticate(
                #[SensitiveParameter]
                string $bearerToken,
                ?string $sessionId = null,
            ): AuthenticatedActor {
                throw new RuntimeException('unused');
            }
        };
        $server = new class implements McpServerInterface {
            public function handle(JsonRpcRequest $request, ActorInterface $actor): ?JsonRpcResponse
            {
                return null;
            }
        };

        $error = fopen('php://memory', 'wb+');
        self::assertIsResource($error);
        try {
            $exit = (new StdioRunner($auth, $server))->run(['bin/phrame-mcp'], [], error: $error);
            self::assertSame(ExitCode::AuthorizationDenied, $exit);
            rewind($error);
            $captured = stream_get_contents($error);
            self::assertIsString($captured);
            self::assertStringContainsString('[phrame-mcp] Authentication required', $captured);
        } finally {
            fclose($error);
        }
    }

    public function testWiredLoggingEmitsOnlyValidJsonRpcOnStdoutAndWritesLogsToFile(): void
    {
        $logDir = $this->tempDir . '/var/log';
        $kernel = AppBootstrap::boot(AppConfig::fromEnvironment($this->tempDir, [
            'PHRAME_DSN' => 'memory://',
            'PHRAME_LOG_SINKS' => 'file',
            'PHRAME_LOG_DIR' => $logDir,
            'PHRAME_LOG_LEVEL' => 'debug',
            'PHRAME_LOG_REGISTER_ERROR_HANDLERS' => '0',
        ]));
        $container = $kernel->container();
        $adminUser = TestSiteSeeder::seed($container);

        $authenticator = $container->get(TokenAuthenticatorInterface::class);
        $server = $container->get(McpServerInterface::class);
        $tokenManager = $container->get(AgentTokenManager::class);
        $loggerFactory = $container->get(LoggerChannelFactoryInterface::class);
        $logContext = $container->get(LogContextStoreInterface::class);
        self::assertInstanceOf(TokenAuthenticatorInterface::class, $authenticator);
        self::assertInstanceOf(McpServerInterface::class, $server);
        self::assertInstanceOf(AgentTokenManager::class, $tokenManager);
        self::assertInstanceOf(LoggerChannelFactoryInterface::class, $loggerFactory);
        self::assertInstanceOf(LogContextStoreInterface::class, $logContext);

        $issued = $tokenManager->issue('stdio-logging-agent', ['*'], $adminUser->id);
        $runner = new StdioRunner($authenticator, $server, $loggerFactory, $logContext);

        $stdinLines = implode("\n", [
            '{not-valid-json',
            json_encode([
                'jsonrpc' => '2.0',
                'id' => 1,
                'method' => 'initialize',
                'params' => [],
            ], JSON_THROW_ON_ERROR),
            json_encode([
                'jsonrpc' => '2.0',
                'id' => 2,
                'method' => 'tools/call',
                'params' => ['name' => 'config_list', 'arguments' => []],
            ], JSON_THROW_ON_ERROR),
        ]) . "\n";

        [$exitCode, $stdout, $stderr] = $this->invokeRunner(
            $runner,
            ['bin/phrame-mcp'],
            [StdioRunner::ENV_TOKEN_KEY => $issued->plaintextToken],
            $stdinLines,
        );

        self::assertSame(ExitCode::Ok, $exitCode);
        self::assertStringContainsString('[phramecms-mcp]', $stderr);

        $lines = array_values(array_filter(explode("\n", trim($stdout)), static fn(string $line): bool => $line !== ''));
        self::assertCount(3, $lines);

        $parseError = json_decode($lines[0], true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($parseError);
        self::assertSame('2.0', $parseError['jsonrpc'] ?? null);
        self::assertIsArray($parseError['error'] ?? null);

        $initResponse = json_decode($lines[1], true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($initResponse);
        self::assertSame(1, $initResponse['id'] ?? null);
        self::assertArrayHasKey('result', $initResponse);

        $callResponse = json_decode($lines[2], true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($callResponse);
        self::assertSame(2, $callResponse['id'] ?? null);
        self::assertArrayHasKey('result', $callResponse);

        $logFiles = glob($logDir . '/phrame-*.jsonl');
        self::assertIsArray($logFiles);
        self::assertCount(1, $logFiles);

        $logContents = file_get_contents($logFiles[0]);
        self::assertIsString($logContents);
        $logLines = array_values(array_filter(explode("\n", trim($logContents)), static fn(string $line): bool => $line !== ''));
        self::assertNotEmpty($logLines);

        $foundMalformedWarning = false;
        foreach ($logLines as $logLine) {
            $entry = json_decode($logLine, true, 512, JSON_THROW_ON_ERROR);
            self::assertIsArray($entry);
            if (($entry['channel'] ?? null) === 'mcp' && ($entry['level'] ?? null) === 'warning') {
                self::assertSame('mcp', $entry['transport'] ?? null);
                self::assertIsString($entry['message'] ?? null);
                self::assertStringContainsString('malformed JSON-RPC', $entry['message']);
                $foundMalformedWarning = true;
            }
        }
        self::assertTrue($foundMalformedWarning, 'Expected JSONL log file to record malformed JSON-RPC frame warning.');
    }

    /**
     * @return array{StdioRunner, AgentTokenManager, string}
     */
    private function createRunner(): array
    {
        $kernel = AppBootstrap::boot(new AppConfig(
            projectRoot: $this->tempDir,
            dsn: 'memory://',
            configSyncDir: $this->tempDir . '/config/sync',
            logging: new LoggingConfig(sinks: [LogSink::Null], registerErrorHandlers: false),
        ));
        $container = $kernel->container();
        $adminUser = TestSiteSeeder::seed($container);

        $authenticator = $container->get(TokenAuthenticatorInterface::class);
        $server = $container->get(McpServerInterface::class);
        $tokenManager = $container->get(AgentTokenManager::class);
        self::assertInstanceOf(TokenAuthenticatorInterface::class, $authenticator);
        self::assertInstanceOf(McpServerInterface::class, $server);
        self::assertInstanceOf(AgentTokenManager::class, $tokenManager);

        return [new StdioRunner($authenticator, $server), $tokenManager, $adminUser->id];
    }

    /**
     * @param list<string> $argv
     * @param array<string, string> $env
     *
     * @return array{ExitCode, string, string}
     */
    private function invokeRunner(StdioRunner $runner, array $argv, array $env, string $stdinContent): array
    {
        $input = fopen('php://memory', 'wb+');
        $output = fopen('php://memory', 'wb+');
        $error = fopen('php://memory', 'wb+');
        self::assertIsResource($input);
        self::assertIsResource($output);
        self::assertIsResource($error);

        try {
            fwrite($input, $stdinContent);
            rewind($input);

            $exitCode = $runner->run($argv, $env, $input, $output, $error);

            rewind($output);
            rewind($error);
            $out = stream_get_contents($output);
            $err = stream_get_contents($error);

            return [$exitCode, $out === false ? '' : $out, $err === false ? '' : $err];
        } finally {
            fclose($input);
            fclose($output);
            fclose($error);
        }
    }
}
