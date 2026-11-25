<?php

declare(strict_types=1);

namespace App\Tests;

use App\AppBootstrap;
use App\AppConfig;
use App\AppModule;
use Nyholm\Psr7\ServerRequest;
use PhrameCms\Admin\Contract\TemplateRendererInterface;
use PhrameCms\Admin\Http\AdminResponder;
use PhrameCms\Cli\CliApplication;
use PhrameCms\Cli\ExitCode;
use PhrameCms\Config\ConfigModule;
use PhrameCms\Config\Contract\ConfigStorageInterface;
use PhrameCms\Config\Contract\SnapshotStoreInterface;
use PhrameCms\Config\Storage\DatabaseConfigStorage;
use PhrameCms\Config\Storage\DatabaseSnapshotStore;
use PhrameCms\Config\Storage\FileConfigStorage;
use PhrameCms\Core\Contract\ContainerBuilderInterface;
use PhrameCms\Core\Contract\ModuleInterface;
use PhrameCms\Core\Operation\OperationBus;
use PhrameCms\Mcp\Contract\McpServerInterface;
use PhrameCms\Routing\HttpKernel;
use PhrameCms\User\Http\SessionCookie;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

final class AppBootstrapTest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/phrame-skeleton-boot-' . bin2hex(random_bytes(8));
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

    public function testBootsAllNineOfficialModulesOnMemoryConnection(): void
    {
        $config = new AppConfig(
            projectRoot: $this->tempDir,
            dsn: 'memory://',
            configSyncDir: $this->tempDir . '/config/sync',
            debug: true,
            mcpAuditDefaultLimit: 75,
        );

        $kernel = AppBootstrap::boot($config);

        self::assertTrue($kernel->isBooted());

        $moduleNames = array_map(
            static fn(ModuleInterface $module): string => $module->name(),
            $kernel->modules(),
        );

        self::assertCount(10, $moduleNames);
        foreach ([
            'phrame.database',
            'phrame.config',
            'phrame.routing',
            'phrame.user',
            'phrame.entity',
            'phrame.api',
            'phrame.mcp',
            'phrame.cli',
            'phrame.admin',
            'phrame.app',
        ] as $expectedModule) {
            self::assertContains($expectedModule, $moduleNames);
        }

        $container = $kernel->container();
        self::assertInstanceOf(HttpKernel::class, $container->get(HttpKernel::class));
        self::assertInstanceOf(CliApplication::class, $container->get(CliApplication::class));
        self::assertInstanceOf(OperationBus::class, $container->get(OperationBus::class));
        self::assertInstanceOf(McpServerInterface::class, $container->get(McpServerInterface::class));
        self::assertInstanceOf(TemplateRendererInterface::class, $container->get(TemplateRendererInterface::class));
        self::assertInstanceOf(AdminResponder::class, $container->get(AdminResponder::class));
        self::assertInstanceOf(DatabaseConfigStorage::class, $container->get(ConfigStorageInterface::class));
        self::assertInstanceOf(DatabaseSnapshotStore::class, $container->get(SnapshotStoreInterface::class));
        self::assertInstanceOf(FileConfigStorage::class, $container->get(ConfigModule::SYNC_STORAGE_SERVICE));
    }

    public function testBootsExtraModulesAlongsideOfficialModules(): void
    {
        $extraModule = new class implements ModuleInterface {
            public function name(): string
            {
                return 'app.test_extra';
            }

            /** @return list<string> */
            public function dependencies(): array
            {
                return ['phrame.cli'];
            }

            public function register(ContainerBuilderInterface $builder): void
            {
                $builder->singleton('app.test_marker', static fn(): string => 'registered');
            }

            public function boot(ContainerInterface $container): void {}
        };

        $config = AppConfig::fromEnvironment($this->tempDir, ['PHRAME_DSN' => 'memory://']);
        $kernel = AppBootstrap::boot($config, [$extraModule]);

        self::assertSame('registered', $kernel->container()->get('app.test_marker'));
        self::assertCount(11, $kernel->modules());
    }

    public function testAdminRoutesLoginFlowAndSecureCookieConfiguration(): void
    {
        $kernel = AppBootstrap::boot(new AppConfig(
            projectRoot: $this->tempDir,
            dsn: 'memory://',
            configSyncDir: $this->tempDir . '/config/sync',
            debug: false,
            adminSecureCookie: false,
        ));
        $container = $kernel->container();
        $cli = $container->get(CliApplication::class);
        $httpKernel = $container->get(HttpKernel::class);
        self::assertInstanceOf(CliApplication::class, $cli);
        self::assertInstanceOf(HttpKernel::class, $httpKernel);

        $this->runSiteInstall($cli, 'AdminPass123!');

        $loginFormResponse = $httpKernel->handle(new ServerRequest('GET', '/admin/login'));
        self::assertSame(200, $loginFormResponse->getStatusCode());
        self::assertSame(AdminResponder::HTML_CONTENT_TYPE, $loginFormResponse->getHeaderLine('Content-Type'));
        $loginHtml = (string) $loginFormResponse->getBody();
        self::assertStringContainsString('PhrameCMS Admin', $loginHtml);
        self::assertStringContainsString('action="/admin/login"', $loginHtml);

        $unauthResponse = $httpKernel->handle(new ServerRequest('GET', '/admin'));
        self::assertSame(302, $unauthResponse->getStatusCode());
        self::assertSame('/admin/login', $unauthResponse->getHeaderLine('Location'));

        $loginSubmit = (new ServerRequest('POST', 'http://127.0.0.1:8080/admin/login'))
            ->withHeader('Content-Type', 'application/x-www-form-urlencoded')
            ->withParsedBody([
                'username' => 'admin',
                'password' => 'AdminPass123!',
            ]);
        $loginResponse = $httpKernel->handle($loginSubmit);
        self::assertSame(302, $loginResponse->getStatusCode());
        self::assertSame('/admin', $loginResponse->getHeaderLine('Location'));

        $setCookie = $loginResponse->getHeaderLine('Set-Cookie');
        self::assertStringContainsString(SessionCookie::DEFAULT_NAME . '=', $setCookie);
        self::assertStringContainsString('HttpOnly', $setCookie);
        self::assertStringNotContainsString('; Secure', $setCookie);

        $sessionToken = self::extractSessionCookie($loginResponse);
        self::assertNotSame('', $sessionToken);

        $dashboardRequest = (new ServerRequest('GET', '/admin'))
            ->withCookieParams([SessionCookie::DEFAULT_NAME => $sessionToken]);
        $dashboardResponse = $httpKernel->handle($dashboardRequest);
        self::assertSame(200, $dashboardResponse->getStatusCode());
        self::assertSame(AdminResponder::HTML_CONTENT_TYPE, $dashboardResponse->getHeaderLine('Content-Type'));
        $dashboardHtml = (string) $dashboardResponse->getBody();
        self::assertStringContainsString('Overview metrics', $dashboardHtml);
        self::assertStringContainsString('Content Model', $dashboardHtml);

        // Verify direct HTTPS requests still auto-set Secure when adminSecureCookie is false
        $httpsLoginSubmit = (new ServerRequest('POST', 'https://example.test/admin/login'))
            ->withHeader('Content-Type', 'application/x-www-form-urlencoded')
            ->withParsedBody([
                'username' => 'admin',
                'password' => 'AdminPass123!',
            ]);
        $httpsLoginResponse = $httpKernel->handle($httpsLoginSubmit);
        self::assertSame(302, $httpsLoginResponse->getStatusCode());
        self::assertStringContainsString('; Secure', $httpsLoginResponse->getHeaderLine('Set-Cookie'));

        // Verify PHRAME_ADMIN_SECURE_COOKIE=1 enforces the Secure attribute even over HTTP (behind TLS proxy)
        $secureKernel = AppBootstrap::boot(new AppConfig(
            projectRoot: $this->tempDir,
            dsn: 'memory://',
            configSyncDir: $this->tempDir . '/config/sync',
            debug: false,
            adminSecureCookie: true,
        ));
        $secureContainer = $secureKernel->container();
        $secureCli = $secureContainer->get(CliApplication::class);
        $secureHttpKernel = $secureContainer->get(HttpKernel::class);
        self::assertInstanceOf(CliApplication::class, $secureCli);
        self::assertInstanceOf(HttpKernel::class, $secureHttpKernel);

        $this->runSiteInstall($secureCli, 'SecurePass123!');

        $secureLoginSubmit = (new ServerRequest('POST', 'http://127.0.0.1:8080/admin/login'))
            ->withHeader('Content-Type', 'application/x-www-form-urlencoded')
            ->withParsedBody([
                'username' => 'admin',
                'password' => 'SecurePass123!',
            ]);
        $secureLoginResponse = $secureHttpKernel->handle($secureLoginSubmit);
        self::assertSame(302, $secureLoginResponse->getStatusCode());
        self::assertStringContainsString('; Secure', $secureLoginResponse->getHeaderLine('Set-Cookie'));
    }

    public function testAdminTemplateAndAssetOverridesRenderOverrideAndFallBackToBuiltIns(): void
    {
        $templatesOverrideDir = $this->tempDir . '/templates/admin';
        $assetsOverrideDir = $this->tempDir . '/assets/admin';
        mkdir($templatesOverrideDir, 0o775, true);
        mkdir($assetsOverrideDir, 0o775, true);

        file_put_contents(
            $templatesOverrideDir . '/login.html.twig',
            <<<'TWIG'
            {% extends '@admin_base/login.html.twig' %}

            {% block title %}Custom Project Login — {{ page_title }}{% endblock %}
            {% block head_extra %}
                <meta name="x-project-override" content="login-override-active">
            {% endblock %}
            TWIG,
        );

        file_put_contents(
            $assetsOverrideDir . '/admin.css',
            ":root { --admin-primary: #e11d48; }\n/* project-css-override */\n",
        );

        $config = AppConfig::fromEnvironment($this->tempDir, ['PHRAME_DSN' => 'memory://']);
        self::assertSame($templatesOverrideDir, $config->adminTemplatesDir);
        self::assertSame($assetsOverrideDir, $config->adminAssetsDir);

        $kernel = AppBootstrap::boot($config);
        $container = $kernel->container();
        $cli = $container->get(CliApplication::class);
        $httpKernel = $container->get(HttpKernel::class);
        self::assertInstanceOf(CliApplication::class, $cli);
        self::assertInstanceOf(HttpKernel::class, $httpKernel);

        $this->runSiteInstall($cli, 'OverridePass123!');

        // GET /admin/login renders the project-level login.html.twig override (extending @admin_base)
        $loginResponse = $httpKernel->handle(new ServerRequest('GET', '/admin/login'));
        self::assertSame(200, $loginResponse->getStatusCode());
        $loginHtml = (string) $loginResponse->getBody();
        self::assertStringContainsString('<title>Custom Project Login —', $loginHtml);
        self::assertStringContainsString('content="login-override-active"', $loginHtml);
        self::assertStringContainsString('action="/admin/login"', $loginHtml);

        // Sign in and verify GET /admin falls back cleanly to built-in phramecms/admin templates
        $loginSubmit = (new ServerRequest('POST', 'http://127.0.0.1:8080/admin/login'))
            ->withHeader('Content-Type', 'application/x-www-form-urlencoded')
            ->withParsedBody([
                'username' => 'admin',
                'password' => 'OverridePass123!',
            ]);
        $postLoginResponse = $httpKernel->handle($loginSubmit);
        self::assertSame(302, $postLoginResponse->getStatusCode());
        $sessionToken = self::extractSessionCookie($postLoginResponse);
        self::assertNotSame('', $sessionToken);

        $dashboardResponse = $httpKernel->handle(
            (new ServerRequest('GET', '/admin'))
                ->withCookieParams([SessionCookie::DEFAULT_NAME => $sessionToken]),
        );
        self::assertSame(200, $dashboardResponse->getStatusCode());
        $dashboardHtml = (string) $dashboardResponse->getBody();
        self::assertStringContainsString('Overview metrics', $dashboardHtml);
        self::assertStringContainsString('Content Model', $dashboardHtml);
        self::assertStringNotContainsString('login-override-active', $dashboardHtml);

        // GET /admin/assets/admin.css serves the project override while admin.js falls back to built-in
        $cssResponse = $httpKernel->handle(new ServerRequest('GET', '/admin/assets/admin.css'));
        self::assertSame(200, $cssResponse->getStatusCode());
        self::assertSame('text/css; charset=utf-8', $cssResponse->getHeaderLine('Content-Type'));
        self::assertStringContainsString('project-css-override', (string) $cssResponse->getBody());

        $jsResponse = $httpKernel->handle(new ServerRequest('GET', '/admin/assets/admin.js'));
        self::assertSame(200, $jsResponse->getStatusCode());
        self::assertSame('application/javascript; charset=utf-8', $jsResponse->getHeaderLine('Content-Type'));
        self::assertNotSame('', trim((string) $jsResponse->getBody()));
    }

    public function testBootsCleanlyWhenAdminOverrideDirectoriesAreAbsent(): void
    {
        self::assertDirectoryDoesNotExist($this->tempDir . '/templates/admin');
        self::assertDirectoryDoesNotExist($this->tempDir . '/assets/admin');

        $config = AppConfig::fromEnvironment($this->tempDir, ['PHRAME_DSN' => 'memory://']);
        self::assertNull($config->adminTemplatesDir);
        self::assertNull($config->adminAssetsDir);

        $kernel = AppBootstrap::boot($config);
        self::assertTrue($kernel->isBooted());

        $httpKernel = $kernel->container()->get(HttpKernel::class);
        self::assertInstanceOf(HttpKernel::class, $httpKernel);

        $loginResponse = $httpKernel->handle(new ServerRequest('GET', '/admin/login'));
        self::assertSame(200, $loginResponse->getStatusCode());
        self::assertStringContainsString('PhrameCMS Admin', (string) $loginResponse->getBody());

        $cssResponse = $httpKernel->handle(new ServerRequest('GET', '/admin/assets/admin.css'));
        self::assertSame(200, $cssResponse->getStatusCode());
        self::assertSame('text/css; charset=utf-8', $cssResponse->getHeaderLine('Content-Type'));
        self::assertStringContainsString('--admin-primary', (string) $cssResponse->getBody());
    }

    public function testCreatesParentDirectoryAndBootsOnFileSqliteWhenExtensionLoaded(): void
    {
        if (!extension_loaded('pdo_sqlite')) {
            self::markTestSkipped('ext-pdo_sqlite is not loaded in this PHP environment.');
        }

        $nestedDbPath = $this->tempDir . '/nested/var/phrame.sqlite';
        $config = new AppConfig(
            projectRoot: $this->tempDir,
            dsn: 'sqlite:' . $nestedDbPath,
            configSyncDir: $this->tempDir . '/config/sync',
        );

        self::assertDirectoryDoesNotExist(dirname($nestedDbPath));

        $kernel = AppBootstrap::boot($config);

        self::assertTrue($kernel->isBooted());
        self::assertDirectoryExists(dirname($nestedDbPath));
        self::assertFileExists($nestedDbPath);
        self::assertInstanceOf(HttpKernel::class, $kernel->container()->get(HttpKernel::class));
    }

    public function testBootsOnInMemorySqliteWhenExtensionLoaded(): void
    {
        if (!extension_loaded('pdo_sqlite')) {
            self::markTestSkipped('ext-pdo_sqlite is not loaded in this PHP environment.');
        }

        $config = new AppConfig(
            projectRoot: $this->tempDir,
            dsn: 'sqlite::memory:',
            configSyncDir: $this->tempDir . '/config/sync',
        );

        $kernel = AppBootstrap::boot($config);

        self::assertTrue($kernel->isBooted());
        self::assertDirectoryDoesNotExist($this->tempDir . '/var');
    }

    public function testAppModuleMetadataAndDependencies(): void
    {
        $module = new AppModule();

        self::assertSame('phrame.app', $module->name());
        self::assertSame([
            'phrame.database',
            'phrame.config',
            'phrame.user',
            'phrame.entity',
            'phrame.cli',
        ], $module->dependencies());
    }

    private function runSiteInstall(CliApplication $cli, string $password): void
    {
        $stdout = fopen('php://memory', 'wb+');
        $stderr = fopen('php://memory', 'wb+');
        self::assertIsResource($stdout);
        self::assertIsResource($stderr);

        try {
            $exitCode = $cli->run(['bin/phrame', 'site:install', '--admin-password=' . $password, '--json'], $stdout, $stderr);
            self::assertSame(ExitCode::Ok, $exitCode);
        } finally {
            fclose($stdout);
            fclose($stderr);
        }
    }

    private static function extractSessionCookie(ResponseInterface $response): string
    {
        $pattern = sprintf('/(?:^|;\s*)%s=([^;]+)/', preg_quote(SessionCookie::DEFAULT_NAME, '/'));

        foreach ($response->getHeader('Set-Cookie') as $header) {
            if (preg_match($pattern, $header, $matches) === 1) {
                return $matches[1];
            }
        }

        return '';
    }
}
