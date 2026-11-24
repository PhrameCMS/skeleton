<?php

declare(strict_types=1);

namespace App\Tests;

use App\AppBootstrap;
use App\AppConfig;
use App\Mcp\StdioRunner;
use Nyholm\Psr7\ServerRequest;
use PhrameCms\Cli\ExitCode;
use PhrameCms\Mcp\Contract\McpServerInterface;
use PhrameCms\Routing\HttpKernel;
use PhrameCms\User\Contract\TokenAuthenticatorInterface;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Symfony\Component\Process\Process;

final class EndToEndSmokeTest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/phrame-skeleton-e2e-' . bin2hex(random_bytes(8));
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

    public function testBinariesHaveExecutablePermissionsAndPhpShebang(): void
    {
        $root = dirname(__DIR__);

        foreach (['bin/phrame', 'bin/phrame-mcp'] as $relativePath) {
            $fullPath = $root . '/' . $relativePath;
            self::assertFileExists($fullPath);
            self::assertTrue(is_executable($fullPath), sprintf('Expected %s to be executable.', $relativePath));

            $perms = fileperms($fullPath);
            self::assertIsInt($perms);
            self::assertSame(
                0o111,
                $perms & 0o111,
                sprintf('Expected %s to have executable mode bits (0755/umask-adjusted) set.', $relativePath),
            );

            $content = file_get_contents($fullPath);
            self::assertIsString($content);
            self::assertStringStartsWith("#!/usr/bin/env php\n", $content);
        }

        self::assertFileExists($root . '/public/index.php');
    }

    public function testBinPhrameMcpRefusesUnauthenticatedSessions(): void
    {
        $root = dirname(__DIR__);
        $process = new Process(
            command: [PHP_BINARY, $root . '/bin/phrame-mcp'],
            cwd: $root,
            env: [
                'PHRAME_DSN' => 'memory://',
                'PHRAME_CONFIG_SYNC_DIR' => $this->tempDir . '/config/sync',
                'PHRAME_MCP_TOKEN' => '',
            ],
        );
        $process->run();

        self::assertSame(ExitCode::AuthorizationDenied->value, $process->getExitCode());
        self::assertSame('', $process->getOutput());
        self::assertStringContainsString('Authentication required', $process->getErrorOutput());
    }

    public function testBinPhrameModulesListJsonWorksOnMemory(): void
    {
        $root = dirname(__DIR__);
        $process = new Process(
            command: [PHP_BINARY, $root . '/bin/phrame', 'modules:list', '--json'],
            cwd: $root,
            env: [
                'PHRAME_DSN' => 'memory://',
                'PHRAME_CONFIG_SYNC_DIR' => $this->tempDir . '/config/sync',
            ],
        );
        $process->run();

        self::assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        self::assertSame('', $process->getErrorOutput());
        $modules = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($modules);
        self::assertCount(9, $modules);
        $names = array_column($modules, 'name');
        self::assertContains('phrame.app', $names);
        self::assertContains('phrame.cli', $names);
    }

    public function testHttpKernelOpenApiEndpointWorksOnMemory(): void
    {
        $kernel = AppBootstrap::boot(new AppConfig(
            projectRoot: $this->tempDir,
            dsn: 'memory://',
            configSyncDir: $this->tempDir . '/config/sync',
            debug: false,
        ));
        $httpKernel = $kernel->container()->get(HttpKernel::class);
        self::assertInstanceOf(HttpKernel::class, $httpKernel);

        $response = $httpKernel->handle(new ServerRequest('GET', '/api/v1/openapi.json'));
        self::assertSame(200, $response->getStatusCode());
        $doc = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($doc);
        self::assertIsString($doc['openapi']);
        self::assertStringStartsWith('3.1', $doc['openapi']);
    }

    public function testEndToEndSqliteCliHttpAndStdioMcpSmokeFlow(): void
    {
        if (!extension_loaded('pdo_sqlite')) {
            self::markTestSkipped('ext-pdo_sqlite is not loaded in this PHP environment.');
        }

        $root = dirname(__DIR__);
        $dsn = 'sqlite:' . $this->tempDir . '/var/phrame.sqlite';
        $syncDir = $this->tempDir . '/config/sync';
        $baseEnv = [
            'PHRAME_DSN' => $dsn,
            'PHRAME_CONFIG_SYNC_DIR' => $syncDir,
            'PHRAME_DEBUG' => '0',
        ];

        // 1. Run `bin/phrame site:install --issue-agent-token --json`
        $installProcess = new Process(
            command: [PHP_BINARY, $root . '/bin/phrame', 'site:install', '--issue-agent-token', '--json'],
            cwd: $root,
            env: $baseEnv,
        );
        $installProcess->run();

        self::assertSame(0, $installProcess->getExitCode(), $installProcess->getErrorOutput());
        self::assertSame('', $installProcess->getErrorOutput());
        $installPayload = json_decode($installProcess->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($installPayload);
        self::assertTrue($installPayload['ok']);
        self::assertTrue($installPayload['admin_created']);
        self::assertIsArray($installPayload['agent_token']);
        self::assertIsString($installPayload['agent_token']['plaintext_token']);
        $mintedToken = $installPayload['agent_token']['plaintext_token'];

        // 2. Run `bin/phrame modules:list --json`
        $modulesProcess = new Process(
            command: [PHP_BINARY, $root . '/bin/phrame', 'modules:list', '--json'],
            cwd: $root,
            env: $baseEnv,
        );
        $modulesProcess->run();

        self::assertSame(0, $modulesProcess->getExitCode(), $modulesProcess->getErrorOutput());
        self::assertSame('', $modulesProcess->getErrorOutput());
        $modules = json_decode($modulesProcess->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($modules);
        self::assertCount(9, $modules);
        self::assertContains('phrame.app', array_column($modules, 'name'));

        // 3. Verify `GET /api/v1/openapi.json` via HttpKernel on the same SQLite database
        $kernel = AppBootstrap::boot(new AppConfig(
            projectRoot: $this->tempDir,
            dsn: $dsn,
            configSyncDir: $syncDir,
            debug: false,
        ));
        $container = $kernel->container();
        $httpKernel = $container->get(HttpKernel::class);
        self::assertInstanceOf(HttpKernel::class, $httpKernel);

        $openApiResponse = $httpKernel->handle(new ServerRequest('GET', '/api/v1/openapi.json'));
        self::assertSame(200, $openApiResponse->getStatusCode());
        $openApiBody = (string) $openApiResponse->getBody();
        $openApiDoc = json_decode($openApiBody, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($openApiDoc);
        self::assertIsString($openApiDoc['openapi']);
        self::assertStringStartsWith('3.1', $openApiDoc['openapi']);

        // 4. Verify StdioRunner in-process with the minted token
        $authenticator = $container->get(TokenAuthenticatorInterface::class);
        $mcpServer = $container->get(McpServerInterface::class);
        self::assertInstanceOf(TokenAuthenticatorInterface::class, $authenticator);
        self::assertInstanceOf(McpServerInterface::class, $mcpServer);

        $mcpRequests = implode("\n", [
            json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => []], JSON_THROW_ON_ERROR),
            json_encode(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list', 'params' => []], JSON_THROW_ON_ERROR),
            json_encode(['jsonrpc' => '2.0', 'id' => 3, 'method' => 'tools/call', 'params' => ['name' => 'config.list', 'arguments' => []]], JSON_THROW_ON_ERROR),
        ]) . "\n";

        $stdin = fopen('php://memory', 'wb+');
        $stdout = fopen('php://memory', 'wb+');
        $stderr = fopen('php://memory', 'wb+');
        self::assertIsResource($stdin);
        self::assertIsResource($stdout);
        self::assertIsResource($stderr);
        try {
            fwrite($stdin, $mcpRequests);
            rewind($stdin);

            $runnerExit = (new StdioRunner($authenticator, $mcpServer))->run(
                ['bin/phrame-mcp'],
                [StdioRunner::ENV_TOKEN_KEY => $mintedToken],
                $stdin,
                $stdout,
                $stderr,
            );
            self::assertSame(ExitCode::Ok, $runnerExit);
            rewind($stdout);
            rewind($stderr);
            self::assertSame('', stream_get_contents($stderr));
            $runnerOut = stream_get_contents($stdout);
            self::assertIsString($runnerOut);
            $runnerLines = explode("\n", trim($runnerOut));
            self::assertCount(3, $runnerLines);
        } finally {
            fclose($stdin);
            fclose($stdout);
            fclose($stderr);
        }

        // 5. Verify live `bin/phrame-mcp` binary over real stdio pipes with the minted token
        $mcpProcess = new Process(
            command: [PHP_BINARY, $root . '/bin/phrame-mcp'],
            cwd: $root,
            env: [...$baseEnv, StdioRunner::ENV_TOKEN_KEY => $mintedToken],
            input: $mcpRequests,
        );
        $mcpProcess->run();

        self::assertSame(0, $mcpProcess->getExitCode(), $mcpProcess->getErrorOutput());
        self::assertSame('', $mcpProcess->getErrorOutput());
        $mcpLines = explode("\n", trim($mcpProcess->getOutput()));
        self::assertCount(3, $mcpLines);

        foreach ($mcpLines as $index => $line) {
            $decoded = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
            self::assertIsArray($decoded);
            self::assertSame($index + 1, $decoded['id']);
            self::assertArrayHasKey('result', $decoded);
        }
    }
}
