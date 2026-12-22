<?php

declare(strict_types=1);

namespace App\Tests;

use App\AppBootstrap;
use App\AppConfig;
use App\Mcp\StdioRunner;
use App\Tests\Fixtures\FullStackCustomModule;
use Nyholm\Psr7\ServerRequest;
use PhrameCms\Admin\Http\AdminResponder;
use PhrameCms\Cli\ExitCode;
use PhrameCms\Logging\Config\LoggingConfig;
use PhrameCms\Logging\Config\LogSink;
use PhrameCms\Mcp\Contract\McpServerInterface;
use PhrameCms\Routing\HttpKernel;
use PhrameCms\Routing\Middleware\CsrfMiddleware;
use PhrameCms\User\Contract\TokenAuthenticatorInterface;
use PhrameCms\User\Http\SessionCookie;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Symfony\Component\Process\Process;

final class EndToEndSmokeTest extends TestCase
{
    /**
     * @var list<string>
     */
    private const array EXPECTED_BUILT_IN_MODULES = [
        'phrame.logging',
        'phrame.database',
        'phrame.config',
        'phrame.routing',
        'phrame.user',
        'phrame.entity',
        'phrame.theme',
        'phrame.form',
        'phrame.proposal',
        'phrame.api',
        'phrame.mcp',
        'phrame.cli',
        'phrame.admin',
        'phrame.app',
    ];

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
                if ($item->isLink() || !$item->isDir()) {
                    unlink($item->getPathname());
                } else {
                    rmdir($item->getPathname());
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
                'PHRAME_LOG_DIR' => $this->tempDir . '/var/log',
                'PHRAME_LOG_REGISTER_ERROR_HANDLERS' => '0',
                'PHRAME_MCP_TOKEN' => '',
            ],
        );
        $process->run();

        self::assertSame(ExitCode::AuthorizationDenied->value, $process->getExitCode());
        self::assertSame('', $process->getOutput());
        self::assertStringContainsString('Authentication required', $process->getErrorOutput());
    }

    public function testBinPhrameMcpKeepsStdoutPureOnBootstrapAndRuntimeErrors(): void
    {
        $root = dirname(__DIR__);

        // 1. Invalid configuration under display_errors=1 writes only to stderr and exits 1
        $invalidConfigProcess = new Process(
            command: [PHP_BINARY, '-d', 'display_errors=1', $root . '/bin/phrame-mcp'],
            cwd: $root,
            env: [
                'PHRAME_DSN' => 'memory://',
                'PHRAME_CONFIG_SYNC_DIR' => $this->tempDir . '/config/sync',
                'PHRAME_LOG_DIR' => $this->tempDir . '/var/log',
                'PHRAME_LOG_REGISTER_ERROR_HANDLERS' => '0',
                'PHRAME_HTTP_PORT' => 'not-a-port',
            ],
        );
        $invalidConfigProcess->run();

        self::assertSame(ExitCode::RuntimeError->value, $invalidConfigProcess->getExitCode());
        self::assertSame('', $invalidConfigProcess->getOutput());
        self::assertStringContainsString('[phrame-mcp]', $invalidConfigProcess->getErrorOutput());
        self::assertStringContainsString('PHRAME_HTTP_PORT', $invalidConfigProcess->getErrorOutput());

        // 2. PHP warning during bootstrap (mkdir against a regular file) under display_errors=1
        //    proves display_errors=stderr keeps stdout strictly empty and exits 1
        $blockingFile = $this->tempDir . '/not-a-dir';
        file_put_contents($blockingFile, 'blocker');

        $warningAndBootstrapErrorProcess = new Process(
            command: [PHP_BINARY, '-d', 'display_errors=1', $root . '/bin/phrame-mcp'],
            cwd: $root,
            env: [
                'PHRAME_DSN' => 'sqlite:' . $blockingFile . '/phrame.sqlite',
                'PHRAME_CONFIG_SYNC_DIR' => $this->tempDir . '/config/sync',
                'PHRAME_LOG_DIR' => $this->tempDir . '/var/log',
                'PHRAME_LOG_REGISTER_ERROR_HANDLERS' => '0',
            ],
        );
        $warningAndBootstrapErrorProcess->run();

        self::assertSame(ExitCode::RuntimeError->value, $warningAndBootstrapErrorProcess->getExitCode());
        self::assertSame('', $warningAndBootstrapErrorProcess->getOutput());
        self::assertStringContainsString('[phrame-mcp]', $warningAndBootstrapErrorProcess->getErrorOutput());
        self::assertStringContainsString('Failed to create SQLite database directory', $warningAndBootstrapErrorProcess->getErrorOutput());

        // 3. Invalid database DSN under display_errors=1 keeps stdout empty and exits 1
        $invalidDsnProcess = new Process(
            command: [PHP_BINARY, '-d', 'display_errors=1', $root . '/bin/phrame-mcp'],
            cwd: $root,
            env: [
                'PHRAME_DSN' => 'unsupported://localhost/phrame',
                'PHRAME_CONFIG_SYNC_DIR' => $this->tempDir . '/config/sync',
                'PHRAME_LOG_DIR' => $this->tempDir . '/var/log',
                'PHRAME_LOG_REGISTER_ERROR_HANDLERS' => '0',
            ],
        );
        $invalidDsnProcess->run();

        self::assertSame(ExitCode::RuntimeError->value, $invalidDsnProcess->getExitCode());
        self::assertSame('', $invalidDsnProcess->getOutput());
        self::assertStringContainsString('[phrame-mcp]', $invalidDsnProcess->getErrorOutput());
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
                'PHRAME_LOG_DIR' => $this->tempDir . '/var/log',
                'PHRAME_LOG_REGISTER_ERROR_HANDLERS' => '0',
            ],
        );
        $process->run();

        self::assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        self::assertSame('', $process->getErrorOutput());
        $modules = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($modules);
        self::assertContainsAllBuiltInModules($modules);
    }

    public function testBinPhrameSchemaInstallJsonWorksOnMemory(): void
    {
        $root = dirname(__DIR__);
        $process = new Process(
            command: [PHP_BINARY, $root . '/bin/phrame', 'schema:install', '--json'],
            cwd: $root,
            env: [
                'PHRAME_DSN' => 'memory://',
                'PHRAME_CONFIG_SYNC_DIR' => $this->tempDir . '/config/sync',
                'PHRAME_LOG_DIR' => $this->tempDir . '/var/log',
                'PHRAME_LOG_REGISTER_ERROR_HANDLERS' => '0',
            ],
        );
        $process->run();

        self::assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        self::assertSame('', $process->getErrorOutput());
        $payload = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($payload);
        self::assertTrue($payload['ok']);
        self::assertIsArray($payload['installers']);
        self::assertContains('phrame.config', $payload['installers']);
        self::assertContains('phrame.user', $payload['installers']);
        self::assertContains('phrame.entity', $payload['installers']);
        self::assertContains('phrame.proposal', $payload['installers']);
        self::assertIsArray($payload['tables']);
        self::assertContains('phrame_proposals', $payload['tables']);
    }

    public function testHttpKernelOpenApiEndpointWorksOnMemory(): void
    {
        $kernel = AppBootstrap::boot(new AppConfig(
            projectRoot: $this->tempDir,
            dsn: 'memory://',
            configSyncDir: $this->tempDir . '/config/sync',
            debug: false,
            logging: new LoggingConfig(sinks: [LogSink::Null], registerErrorHandlers: false),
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

    public function testBinPhrameSiteInstallScaffoldsModulesConfigIdempotentlyOnMemory(): void
    {
        $root = dirname(__DIR__);
        $sandbox = $this->createIsolatedProjectSandbox($root);
        $env = [
            'PHRAME_DSN' => 'memory://',
            'PHRAME_CONFIG_SYNC_DIR' => $sandbox . '/config/sync',
            'PHRAME_DEBUG' => '0',
        ];

        self::assertFileDoesNotExist($sandbox . '/config/modules.php');

        // 1. Fresh sandbox with no config/modules.php runs modules:list cleanly
        $preModulesProcess = new Process(
            command: [PHP_BINARY, $sandbox . '/bin/phrame', 'modules:list', '--json'],
            cwd: $sandbox,
            env: $env,
        );
        $preModulesProcess->run();
        self::assertSame(0, $preModulesProcess->getExitCode(), $preModulesProcess->getErrorOutput());
        $preModules = json_decode($preModulesProcess->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($preModules);
        self::assertContainsAllBuiltInModules($preModules);

        // 2. First site:install copies config/modules.php.example -> config/modules.php
        $firstInstall = new Process(
            command: [PHP_BINARY, $sandbox . '/bin/phrame', 'site:install', '--json'],
            cwd: $sandbox,
            env: $env,
        );
        $firstInstall->run();
        self::assertSame(0, $firstInstall->getExitCode(), $firstInstall->getErrorOutput());
        self::assertSame('', $firstInstall->getErrorOutput());
        $firstPayload = json_decode($firstInstall->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($firstPayload);
        self::assertTrue($firstPayload['ok']);
        self::assertTrue($firstPayload['modules_config_created']);
        self::assertFileExists($sandbox . '/config/modules.php');
        self::assertSame(
            file_get_contents($sandbox . '/config/modules.php.example'),
            file_get_contents($sandbox . '/config/modules.php'),
        );

        // 3. Customizing config/modules.php is preserved across subsequent site:install runs and loaded by modules:list
        $customModulesConfig = sprintf(
            "<?php\n\ndeclare(strict_types=1);\n\nreturn [\n    \\%s::class,\n];\n",
            FullStackCustomModule::class,
        );
        file_put_contents($sandbox . '/config/modules.php', $customModulesConfig);

        $secondInstall = new Process(
            command: [PHP_BINARY, $sandbox . '/bin/phrame', 'site:install', '--json'],
            cwd: $sandbox,
            env: $env,
        );
        $secondInstall->run();
        self::assertSame(0, $secondInstall->getExitCode(), $secondInstall->getErrorOutput());
        self::assertSame('', $secondInstall->getErrorOutput());
        $secondPayload = json_decode($secondInstall->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($secondPayload);
        self::assertTrue($secondPayload['ok']);
        self::assertFalse($secondPayload['modules_config_created']);
        self::assertSame($customModulesConfig, file_get_contents($sandbox . '/config/modules.php'));

        $postModulesProcess = new Process(
            command: [PHP_BINARY, $sandbox . '/bin/phrame', 'modules:list', '--json'],
            cwd: $sandbox,
            env: $env,
        );
        $postModulesProcess->run();
        self::assertSame(0, $postModulesProcess->getExitCode(), $postModulesProcess->getErrorOutput());
        $postModules = json_decode($postModulesProcess->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($postModules);
        self::assertContainsAllBuiltInModules($postModules);
        self::assertContains(FullStackCustomModule::NAME, array_column($postModules, 'name'));
    }

    public function testEndToEndSqliteCliHttpAndStdioMcpSmokeFlow(): void
    {
        if (!extension_loaded('pdo_sqlite')) {
            self::markTestSkipped('ext-pdo_sqlite is not loaded in this PHP environment.');
        }

        $root = dirname(__DIR__);
        $sandbox = $this->createIsolatedProjectSandbox($root);
        $dsn = 'sqlite:' . $sandbox . '/var/phrame.sqlite';
        $syncDir = $sandbox . '/config/sync';
        $baseEnv = [
            'PHRAME_DSN' => $dsn,
            'PHRAME_CONFIG_SYNC_DIR' => $syncDir,
            'PHRAME_DEBUG' => '0',
        ];

        // 0. Fresh sandbox has no config/modules.php yet and `modules:list` works cleanly
        self::assertFileDoesNotExist($sandbox . '/config/modules.php');
        $preInstallModules = new Process(
            command: [PHP_BINARY, $sandbox . '/bin/phrame', 'modules:list', '--json'],
            cwd: $sandbox,
            env: [...$baseEnv, 'PHRAME_DSN' => 'memory://'],
        );
        $preInstallModules->run();
        self::assertSame(0, $preInstallModules->getExitCode(), $preInstallModules->getErrorOutput());
        $preModules = json_decode($preInstallModules->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($preModules);
        self::assertContainsAllBuiltInModules($preModules);

        // 1. Run `bin/phrame site:install --issue-agent-token --json`
        $installProcess = new Process(
            command: [PHP_BINARY, $sandbox . '/bin/phrame', 'site:install', '--issue-agent-token', '--json'],
            cwd: $sandbox,
            env: $baseEnv,
        );
        $installProcess->run();

        self::assertSame(0, $installProcess->getExitCode(), $installProcess->getErrorOutput());
        self::assertSame('', $installProcess->getErrorOutput());
        $installPayload = json_decode($installProcess->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($installPayload);
        self::assertTrue($installPayload['ok']);
        self::assertTrue($installPayload['modules_config_created']);
        self::assertTrue($installPayload['anonymous_role_created']);
        self::assertIsArray($installPayload['anonymous_role']);
        self::assertSame('role_anonymous', $installPayload['anonymous_role']['id']);
        self::assertSame('anonymous', $installPayload['anonymous_role']['name']);
        self::assertSame([], $installPayload['anonymous_role']['permissions']);
        self::assertTrue($installPayload['admin_created']);
        self::assertFileExists($sandbox . '/config/modules.php');
        self::assertSame(
            file_get_contents($sandbox . '/config/modules.php.example'),
            file_get_contents($sandbox . '/config/modules.php'),
        );
        self::assertIsArray($installPayload['admin_user']);
        self::assertIsString($installPayload['admin_user']['username']);
        $adminUsername = $installPayload['admin_user']['username'];
        self::assertIsString($installPayload['generated_password']);
        $adminPassword = $installPayload['generated_password'];
        self::assertIsArray($installPayload['agent_token']);
        self::assertIsString($installPayload['agent_token']['plaintext_token']);
        $mintedToken = $installPayload['agent_token']['plaintext_token'];

        // 1b. Customize config/modules.php and confirm a second `site:install` never overwrites it
        $customModulesConfig = sprintf(
            "<?php\n\ndeclare(strict_types=1);\n\nreturn [\n    \\%s::class,\n];\n",
            FullStackCustomModule::class,
        );
        file_put_contents($sandbox . '/config/modules.php', $customModulesConfig);

        $reinstallProcess = new Process(
            command: [PHP_BINARY, $sandbox . '/bin/phrame', 'site:install', '--json'],
            cwd: $sandbox,
            env: $baseEnv,
        );
        $reinstallProcess->run();
        self::assertSame(0, $reinstallProcess->getExitCode(), $reinstallProcess->getErrorOutput());
        $reinstallPayload = json_decode($reinstallProcess->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($reinstallPayload);
        self::assertTrue($reinstallPayload['ok']);
        self::assertFalse($reinstallPayload['modules_config_created']);
        self::assertFalse($reinstallPayload['anonymous_role_created']);
        self::assertFalse($reinstallPayload['admin_created']);
        self::assertSame($customModulesConfig, file_get_contents($sandbox . '/config/modules.php'));

        // 2. Run `bin/phrame modules:list --json` and verify built-in + custom modules load cleanly
        $modulesProcess = new Process(
            command: [PHP_BINARY, $sandbox . '/bin/phrame', 'modules:list', '--json'],
            cwd: $sandbox,
            env: $baseEnv,
        );
        $modulesProcess->run();

        self::assertSame(0, $modulesProcess->getExitCode(), $modulesProcess->getErrorOutput());
        self::assertSame('', $modulesProcess->getErrorOutput());
        $modules = json_decode($modulesProcess->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($modules);
        self::assertContainsAllBuiltInModules($modules);
        self::assertContains(FullStackCustomModule::NAME, array_column($modules, 'name'));

        // 3. Verify `GET /api/v1/openapi.json` and `/admin` login + dashboard via HttpKernel on the same SQLite database
        $kernel = AppBootstrap::boot(new AppConfig(
            projectRoot: $sandbox,
            dsn: $dsn,
            configSyncDir: $syncDir,
            debug: false,
            logging: new LoggingConfig(sinks: [LogSink::Null], registerErrorHandlers: false),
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

        // 3b. Verify Admin UI `/admin/login` (200 HTML), unauthenticated `/admin` (302 -> /admin/login),
        // and signing in with the `site:install` admin credentials renders `/admin` Dashboard (200 HTML).
        $adminLoginFormResponse = $httpKernel->handle(new ServerRequest('GET', '/admin/login'));
        self::assertSame(200, $adminLoginFormResponse->getStatusCode());
        self::assertSame(AdminResponder::HTML_CONTENT_TYPE, $adminLoginFormResponse->getHeaderLine('Content-Type'));
        $adminLoginHtml = (string) $adminLoginFormResponse->getBody();
        self::assertStringContainsString('PhrameCMS Admin', $adminLoginHtml);
        self::assertStringContainsString('action="/admin/login"', $adminLoginHtml);

        $csrfCookie = self::extractCookie($adminLoginFormResponse, CsrfMiddleware::DEFAULT_COOKIE_NAME);
        $csrfToken = self::extractCsrfToken($adminLoginHtml);
        self::assertNotSame('', $csrfCookie);
        self::assertSame($csrfCookie, $csrfToken);

        $adminUnauthResponse = $httpKernel->handle(new ServerRequest('GET', '/admin'));
        self::assertSame(302, $adminUnauthResponse->getStatusCode());
        self::assertSame('/admin/login', $adminUnauthResponse->getHeaderLine('Location'));

        $adminLoginSubmit = (new ServerRequest('POST', '/admin/login'))
            ->withHeader('Content-Type', 'application/x-www-form-urlencoded')
            ->withCookieParams([CsrfMiddleware::DEFAULT_COOKIE_NAME => $csrfCookie])
            ->withParsedBody([
                'username' => $adminUsername,
                'password' => $adminPassword,
                CsrfMiddleware::CSRF_FIELD => $csrfToken,
            ]);
        $adminLoginResponse = $httpKernel->handle($adminLoginSubmit);
        self::assertSame(302, $adminLoginResponse->getStatusCode());
        self::assertSame('/admin', $adminLoginResponse->getHeaderLine('Location'));
        $sessionToken = self::extractSessionCookie($adminLoginResponse);
        self::assertNotSame('', $sessionToken);

        $adminDashboardResponse = $httpKernel->handle(
            (new ServerRequest('GET', '/admin'))
                ->withCookieParams([SessionCookie::DEFAULT_NAME => $sessionToken]),
        );
        self::assertSame(200, $adminDashboardResponse->getStatusCode());
        self::assertSame(AdminResponder::HTML_CONTENT_TYPE, $adminDashboardResponse->getHeaderLine('Content-Type'));
        $adminDashboardHtml = (string) $adminDashboardResponse->getBody();
        self::assertStringContainsString('Overview metrics', $adminDashboardHtml);
        self::assertStringContainsString('Content Model', $adminDashboardHtml);

        // 4. Verify StdioRunner in-process with the minted token
        $authenticator = $container->get(TokenAuthenticatorInterface::class);
        $mcpServer = $container->get(McpServerInterface::class);
        self::assertInstanceOf(TokenAuthenticatorInterface::class, $authenticator);
        self::assertInstanceOf(McpServerInterface::class, $mcpServer);

        $mcpRequests = implode("\n", [
            json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => []], JSON_THROW_ON_ERROR),
            json_encode(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list', 'params' => []], JSON_THROW_ON_ERROR),
            json_encode(['jsonrpc' => '2.0', 'id' => 3, 'method' => 'tools/call', 'params' => ['name' => 'config_list', 'arguments' => []]], JSON_THROW_ON_ERROR),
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
            command: [PHP_BINARY, $sandbox . '/bin/phrame-mcp'],
            cwd: $sandbox,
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

    public function testBinPhrameMcpLiveProcessKeepsStdoutPureJsonRpcWhileLoggingToStderrAndJsonlFile(): void
    {
        $root = dirname(__DIR__);
        $sandbox = $this->createIsolatedProjectSandbox($root);
        $logDir = $sandbox . '/var/log';

        file_put_contents(
            $sandbox . '/config/modules.php',
            <<<'PHP'
            <?php

            declare(strict_types=1);

            use PhrameCms\Core\Contract\ContainerBuilderInterface;
            use PhrameCms\Core\Contract\ModuleInterface;
            use PhrameCms\Core\Security\ActorType;
            use PhrameCms\User\Contract\TokenAuthenticatorInterface;
            use PhrameCms\User\Security\AuthenticatedActor;
            use Psr\Container\ContainerInterface;

            return [
                new class implements ModuleInterface {
                    public function name(): string
                    {
                        return 'app.test_stdio_auth';
                    }

                    /** @return list<string> */
                    public function dependencies(): array
                    {
                        return ['phrame.user'];
                    }

                    public function register(ContainerBuilderInterface $builder): void
                    {
                        $builder->singleton(
                            TokenAuthenticatorInterface::class,
                            static fn(): TokenAuthenticatorInterface => new class implements TokenAuthenticatorInterface {
                                public function authenticate(
                                    #[\SensitiveParameter]
                                    string $bearerToken,
                                    ?string $sessionId = null,
                                ): AuthenticatedActor {
                                    return new AuthenticatedActor(
                                        id: 'tok_stdio_test',
                                        type: ActorType::Agent,
                                        scopes: ['*'],
                                    );
                                }
                            },
                        );
                    }

                    public function boot(ContainerInterface $container): void {}
                },
            ];
            PHP,
        );

        $mcpInput = implode("\n", [
            '{malformed-json-frame',
            json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => []], JSON_THROW_ON_ERROR),
            json_encode(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list', 'params' => []], JSON_THROW_ON_ERROR),
            json_encode(['jsonrpc' => '2.0', 'id' => 3, 'method' => 'tools/call', 'params' => ['name' => 'config_list', 'arguments' => []]], JSON_THROW_ON_ERROR),
        ]) . "\n";

        $process = new Process(
            command: [PHP_BINARY, '-d', 'display_errors=1', $sandbox . '/bin/phrame-mcp'],
            cwd: $sandbox,
            env: [
                'PHRAME_DSN' => 'memory://',
                'PHRAME_CONFIG_SYNC_DIR' => $sandbox . '/config/sync',
                'PHRAME_DEBUG' => '0',
                'PHRAME_LOG_SINKS' => 'stderr,file',
                'PHRAME_LOG_LEVEL' => 'debug',
                'PHRAME_LOG_FORMAT' => 'json',
                'PHRAME_LOG_DIR' => $logDir,
                'PHRAME_LOG_REGISTER_ERROR_HANDLERS' => '0',
                StdioRunner::ENV_TOKEN_KEY => 'test-mcp-token',
            ],
            input: $mcpInput,
        );
        $process->run();

        self::assertSame(0, $process->getExitCode(), $process->getErrorOutput());

        // 1. stdout MUST contain ONLY valid JSON-RPC 2.0 lines (zero log contamination)
        $stdoutLines = array_values(array_filter(
            explode("\n", trim($process->getOutput())),
            static fn(string $line): bool => $line !== '',
        ));
        self::assertCount(4, $stdoutLines);

        $parseError = json_decode($stdoutLines[0], true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($parseError);
        self::assertSame('2.0', $parseError['jsonrpc'] ?? null);
        self::assertArrayHasKey('error', $parseError);

        for ($i = 1; $i <= 3; $i++) {
            $response = json_decode($stdoutLines[$i], true, 512, JSON_THROW_ON_ERROR);
            self::assertIsArray($response);
            self::assertSame('2.0', $response['jsonrpc'] ?? null);
            self::assertSame($i, $response['id'] ?? null);
            self::assertArrayHasKey('result', $response);
        }

        // 2. stderr MUST contain the structured JSON log record for the malformed JSON-RPC frame
        $stderrLines = array_values(array_filter(
            explode("\n", trim($process->getErrorOutput())),
            static fn(string $line): bool => $line !== '',
        ));
        $foundStderrLog = false;
        foreach ($stderrLines as $stderrLine) {
            if (!str_starts_with($stderrLine, '{')) {
                continue;
            }
            $decoded = json_decode($stderrLine, true, 512, JSON_THROW_ON_ERROR);
            if (is_array($decoded) && ($decoded['channel'] ?? null) === 'mcp' && ($decoded['level'] ?? null) === 'warning') {
                self::assertSame('mcp', $decoded['transport'] ?? null);
                $foundStderrLog = true;
            }
        }
        self::assertTrue($foundStderrLog, 'Expected structured JSON mcp warning log on stderr: ' . $process->getErrorOutput());

        // 3. JSONL file in PHRAME_LOG_DIR MUST also record the malformed frame warning
        $logFiles = glob($logDir . '/phrame-*.jsonl');
        self::assertIsArray($logFiles);
        self::assertCount(1, $logFiles);

        $fileContents = file_get_contents($logFiles[0]);
        self::assertIsString($fileContents);
        $fileLines = array_values(array_filter(
            explode("\n", trim($fileContents)),
            static fn(string $line): bool => $line !== '',
        ));
        $foundFileLog = false;
        foreach ($fileLines as $fileLine) {
            $decoded = json_decode($fileLine, true, 512, JSON_THROW_ON_ERROR);
            self::assertIsArray($decoded);
            if (($decoded['channel'] ?? null) === 'mcp' && ($decoded['level'] ?? null) === 'warning') {
                self::assertSame('mcp', $decoded['transport'] ?? null);
                $foundFileLog = true;
            }
        }
        self::assertTrue($foundFileLog, 'Expected JSONL file to contain mcp warning log record.');
    }

    private function createIsolatedProjectSandbox(string $root): string
    {
        $sandbox = $this->tempDir . '/project';
        mkdir($sandbox . '/bin', 0o775, true);
        mkdir($sandbox . '/config', 0o775, true);

        foreach (['bin/phrame', 'bin/phrame-mcp'] as $binary) {
            self::assertTrue(copy($root . '/' . $binary, $sandbox . '/' . $binary));
            self::assertTrue(chmod($sandbox . '/' . $binary, 0o755));
        }

        self::assertTrue(copy(
            $root . '/config/modules.php.example',
            $sandbox . '/config/modules.php.example',
        ));
        self::assertTrue(symlink($root . '/vendor', $sandbox . '/vendor'));

        return $sandbox;
    }

    /**
     * @param array<array-key, mixed> $modules
     */
    private static function assertContainsAllBuiltInModules(array $modules): void
    {
        self::assertGreaterThanOrEqual(count(self::EXPECTED_BUILT_IN_MODULES), count($modules));
        $names = array_column($modules, 'name');

        foreach (self::EXPECTED_BUILT_IN_MODULES as $expectedModule) {
            self::assertContains($expectedModule, $names);
        }
    }

    private static function extractSessionCookie(ResponseInterface $response): string
    {
        return self::extractCookie($response, SessionCookie::DEFAULT_NAME);
    }

    private static function extractCookie(ResponseInterface $response, string $cookieName): string
    {
        $pattern = sprintf('/(?:^|;\s*)%s=([^;]+)/', preg_quote($cookieName, '/'));

        foreach ($response->getHeader('Set-Cookie') as $header) {
            if (preg_match($pattern, $header, $matches) === 1) {
                return $matches[1];
            }
        }

        return '';
    }

    private static function extractCsrfToken(string $html): string
    {
        if (preg_match('/name="_csrf"\s+value="([^"]+)"/', $html, $matches) === 1) {
            return html_entity_decode($matches[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }

        return '';
    }
}
