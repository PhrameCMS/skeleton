<?php

declare(strict_types=1);

namespace App\Tests;

use App\AppBootstrap;
use App\AppConfig;
use App\AppModule;
use App\Tests\Fixtures\FullStackCustomModule;
use Monolog\Logger;
use Nyholm\Psr7\ServerRequest;
use PhrameCms\Admin\AdminModule;
use PhrameCms\Admin\Http\AdminResponder;
use PhrameCms\Cli\CliApplication;
use PhrameCms\Cli\ExitCode;
use PhrameCms\Config\ConfigModule;
use PhrameCms\Config\Contract\ConfigStorageInterface;
use PhrameCms\Config\Contract\SnapshotStoreInterface;
use PhrameCms\Config\Storage\DatabaseConfigStorage;
use PhrameCms\Config\Storage\DatabaseSnapshotStore;
use PhrameCms\Config\Storage\FileConfigStorage;
use PhrameCms\Core\Contract\ActorInterface;
use PhrameCms\Core\Contract\ContainerBuilderInterface;
use PhrameCms\Core\Contract\IdempotencyStoreInterface;
use PhrameCms\Core\Contract\LoggerChannelFactoryInterface;
use PhrameCms\Core\Contract\ModuleInterface;
use PhrameCms\Core\Exception\IdempotencyConflictException;
use PhrameCms\Core\Operation\ExecutionContext;
use PhrameCms\Core\Operation\OperationBus;
use PhrameCms\Core\Operation\OperationRegistry;
use PhrameCms\Core\Operation\OperationRequest;
use PhrameCms\Core\Security\ActorType;
use PhrameCms\Database\Contract\ConnectionInterface;
use PhrameCms\Database\Idempotency\DatabaseIdempotencyStore;
use PhrameCms\Database\Idempotency\IdempotencySchemaInstaller;
use PhrameCms\Form\FormProcessor;
use PhrameCms\Logging\Config\LoggingConfig;
use PhrameCms\Logging\Config\LogSink;
use PhrameCms\Logging\Error\PhpErrorHandler;
use PhrameCms\Logging\LoggingModule;
use PhrameCms\Logging\MonologChannelFactory;
use PhrameCms\Mcp\Contract\McpServerInterface;
use PhrameCms\Mcp\Protocol\JsonRpcRequest;
use PhrameCms\Proposal\Contract\ProposalRepositoryInterface;
use PhrameCms\Proposal\Storage\ProposalSchemaInstaller;
use PhrameCms\Routing\HttpKernel;
use PhrameCms\Routing\Middleware\CsrfMiddleware;
use PhrameCms\Routing\RouteCollection;
use PhrameCms\Theme\Contract\HtmlResponderInterface;
use PhrameCms\Theme\Contract\SiteThemeInterface;
use PhrameCms\Theme\Contract\TemplateRendererInterface;
use PhrameCms\Theme\ThemeModule;
use PhrameCms\User\Contract\AuditRepositoryInterface;
use PhrameCms\User\Contract\RoleRepositoryInterface;
use PhrameCms\User\Contract\TokenAuthenticatorInterface;
use PhrameCms\User\Http\SessionCookie;
use PhrameCms\User\Model\AuditQuery;
use PhrameCms\User\Model\Role;
use PhrameCms\User\Security\AgentTokenManager;
use PhrameCms\User\Security\AuthenticatedActor;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\LoggerInterface;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionMethod;
use RuntimeException;
use SensitiveParameter;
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

    public function testBootsAllTwelveOfficialModulesOnMemoryConnection(): void
    {
        $config = new AppConfig(
            projectRoot: $this->tempDir,
            dsn: 'memory://',
            configSyncDir: $this->tempDir . '/config/sync',
            debug: true,
            mcpAuditDefaultLimit: 75,
            logging: self::testLogging(),
        );

        $kernel = AppBootstrap::boot($config);

        self::assertTrue($kernel->isBooted());

        $moduleNames = array_map(
            static fn(ModuleInterface $module): string => $module->name(),
            $kernel->modules(),
        );

        self::assertCount(14, $moduleNames);
        self::assertSame(LoggingModule::NAME, $moduleNames[0]);
        foreach ([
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
        ] as $expectedModule) {
            self::assertContains($expectedModule, $moduleNames);
        }

        $container = $kernel->container();
        self::assertInstanceOf(MonologChannelFactory::class, $container->get(LoggerChannelFactoryInterface::class));
        self::assertInstanceOf(HttpKernel::class, $container->get(HttpKernel::class));
        self::assertInstanceOf(CliApplication::class, $container->get(CliApplication::class));
        self::assertInstanceOf(OperationBus::class, $container->get(OperationBus::class));
        self::assertInstanceOf(McpServerInterface::class, $container->get(McpServerInterface::class));
        self::assertInstanceOf(ProposalRepositoryInterface::class, $container->get(ProposalRepositoryInterface::class));
        self::assertInstanceOf(ProposalSchemaInstaller::class, $container->get(ProposalSchemaInstaller::class));
        $siteRenderer = $container->get(TemplateRendererInterface::class);
        $adminRenderer = $container->get(AdminModule::RENDERER_SERVICE);
        self::assertInstanceOf(TemplateRendererInterface::class, $siteRenderer);
        self::assertInstanceOf(TemplateRendererInterface::class, $adminRenderer);
        self::assertNotSame($siteRenderer, $adminRenderer);
        self::assertInstanceOf(HtmlResponderInterface::class, $container->get(HtmlResponderInterface::class));
        self::assertInstanceOf(FormProcessor::class, $container->get(FormProcessor::class));
        self::assertInstanceOf(AdminResponder::class, $container->get(AdminResponder::class));
        self::assertInstanceOf(DatabaseConfigStorage::class, $container->get(ConfigStorageInterface::class));
        self::assertInstanceOf(DatabaseSnapshotStore::class, $container->get(SnapshotStoreInterface::class));
        self::assertInstanceOf(FileConfigStorage::class, $container->get(ConfigModule::SYNC_STORAGE_SERVICE));

        // Headless skeleton (zero SiteThemeInterface) registers zero /theme/assets/* routes
        $routes = $container->get(RouteCollection::class);
        self::assertInstanceOf(RouteCollection::class, $routes);
        foreach ($routes->all() as $route) {
            self::assertStringNotContainsString(
                '/theme/assets',
                $route->path,
                sprintf('Headless skeleton must not register public theme asset route "%s".', $route->path),
            );
        }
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

        $config = AppConfig::fromEnvironment($this->tempDir, [
            'PHRAME_DSN' => 'memory://',
            'PHRAME_LOG_SINKS' => 'null',
            'PHRAME_LOG_REGISTER_ERROR_HANDLERS' => '0',
        ]);
        $kernel = AppBootstrap::boot($config, [$extraModule]);

        self::assertSame('registered', $kernel->container()->get('app.test_marker'));
        self::assertCount(15, $kernel->modules());
    }

    public function testProposalModuleIsWiredOutOfTheBoxForOperationsAdminAndMcp(): void
    {
        $kernel = AppBootstrap::boot(new AppConfig(
            projectRoot: $this->tempDir,
            dsn: 'memory://',
            configSyncDir: $this->tempDir . '/config/sync',
            debug: false,
            logging: self::testLogging(),
        ));
        $container = $kernel->container();

        // 1. phrame_proposals table is created on boot
        $connection = $container->get(ConnectionInterface::class);
        self::assertInstanceOf(ConnectionInterface::class, $connection);
        self::assertTrue($connection->schema()->hasTable(ProposalSchemaInstaller::TABLE_PROPOSALS));

        // 2. Proposal operations are registered in OperationRegistry
        $registry = $container->get(OperationRegistry::class);
        self::assertInstanceOf(OperationRegistry::class, $registry);
        foreach ([
            'proposal.create',
            'proposal.list',
            'proposal.get',
            'proposal.approve',
            'proposal.reject',
            'proposal.cancel',
        ] as $operationName) {
            self::assertTrue($registry->has($operationName), sprintf('Expected operation "%s" to be registered.', $operationName));
        }

        // 3. site:install installs phrame_proposals and mints a propose-only AI Agent Token
        $cli = $container->get(CliApplication::class);
        self::assertInstanceOf(CliApplication::class, $cli);
        $installPayload = $this->runSiteInstallJson($cli, [
            '--admin-password=ProposalAdmin123!',
            '--issue-agent-token',
            '--agent-name=proposal-assistant',
            '--agent-scopes=config.admin.settings.read,proposal.create,proposal.read,propose.config.admin.settings.write,propose.schema.modify',
        ]);
        self::assertIsArray($installPayload['schemas_installed']);
        self::assertContains(ProposalSchemaInstaller::TABLE_PROPOSALS, $installPayload['schemas_installed']);
        self::assertIsArray($installPayload['agent_token']);
        self::assertIsString($installPayload['agent_token']['plaintext_token']);

        // 4. Propose-only agent can call MCP proposal_create and read phrame://proposals/pending, but cannot self-approve
        $authenticator = $container->get(TokenAuthenticatorInterface::class);
        $mcpServer = $container->get(McpServerInterface::class);
        self::assertInstanceOf(TokenAuthenticatorInterface::class, $authenticator);
        self::assertInstanceOf(McpServerInterface::class, $mcpServer);

        $agentActor = $authenticator->authenticate($installPayload['agent_token']['plaintext_token']);

        $toolsResponse = $mcpServer->handle(
            new JsonRpcRequest(JsonRpcRequest::VERSION, 'tools/list', [], 1),
            $agentActor,
        );
        self::assertNotNull($toolsResponse);
        self::assertFalse($toolsResponse->isError());
        self::assertIsArray($toolsResponse->result);
        self::assertIsArray($toolsResponse->result['tools']);
        $toolNames = array_column($toolsResponse->result['tools'], 'name');
        self::assertContains('proposal_create', $toolNames);
        self::assertNotContains('proposal.create', $toolNames);

        $createResponse = $mcpServer->handle(
            new JsonRpcRequest(
                JsonRpcRequest::VERSION,
                'tools/call',
                [
                    'name' => 'proposal_create',
                    'arguments' => [
                        'operation' => 'config.set',
                        'input' => [
                            'name' => 'admin.settings',
                            'data' => [
                                'brand_name' => 'Proposed Studio CMS',
                                'theme' => 'default',
                            ],
                        ],
                        'reason' => 'Rebrand admin header for Q4 launch',
                    ],
                ],
                2,
            ),
            $agentActor,
        );
        self::assertNotNull($createResponse);
        self::assertFalse($createResponse->isError());
        self::assertIsArray($createResponse->result);
        self::assertFalse($createResponse->result['isError'] ?? false);
        self::assertIsArray($createResponse->result['content'] ?? null);
        self::assertIsArray($createResponse->result['content'][0] ?? null);
        $createText = $createResponse->result['content'][0]['text'] ?? null;
        self::assertIsString($createText);
        $createPayload = json_decode($createText, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($createPayload);
        self::assertIsArray($createPayload['data'] ?? null);
        self::assertIsArray($createPayload['data']['proposal'] ?? null);
        $proposalId = $createPayload['data']['proposal']['id'] ?? null;
        self::assertIsString($proposalId);
        self::assertNotSame('', $proposalId);
        self::assertSame('pending', $createPayload['data']['proposal']['status'] ?? null);

        $resourcesListResponse = $mcpServer->handle(
            new JsonRpcRequest(JsonRpcRequest::VERSION, 'resources/list', [], 3),
            $agentActor,
        );
        self::assertNotNull($resourcesListResponse);
        self::assertFalse($resourcesListResponse->isError());
        self::assertIsArray($resourcesListResponse->result);
        self::assertIsArray($resourcesListResponse->result['resources']);
        $resourceUris = array_column($resourcesListResponse->result['resources'], 'uri');
        self::assertContains('phrame://proposals/pending', $resourceUris);

        $pendingResourceResponse = $mcpServer->handle(
            new JsonRpcRequest(
                JsonRpcRequest::VERSION,
                'resources/read',
                ['uri' => 'phrame://proposals/pending'],
                4,
            ),
            $agentActor,
        );
        self::assertNotNull($pendingResourceResponse);
        self::assertFalse($pendingResourceResponse->isError());
        self::assertIsArray($pendingResourceResponse->result);
        self::assertIsArray($pendingResourceResponse->result['contents']);
        self::assertIsArray($pendingResourceResponse->result['contents'][0] ?? null);
        $pendingJson = $pendingResourceResponse->result['contents'][0]['text'] ?? null;
        self::assertIsString($pendingJson);
        self::assertStringContainsString($proposalId, $pendingJson);

        $selfApproveResponse = $mcpServer->handle(
            new JsonRpcRequest(
                JsonRpcRequest::VERSION,
                'tools/call',
                [
                    'name' => 'proposal_approve',
                    'arguments' => ['id' => $proposalId],
                ],
                5,
            ),
            $agentActor,
        );
        self::assertNotNull($selfApproveResponse);
        self::assertTrue(
            $selfApproveResponse->isError()
            || (is_array($selfApproveResponse->result) && ($selfApproveResponse->result['isError'] ?? false) === true),
        );

        // 5. /admin/proposals route is registered and renders the queued proposal for authenticated human admins
        $httpKernel = $container->get(HttpKernel::class);
        self::assertInstanceOf(HttpKernel::class, $httpKernel);

        $unauthProposals = $httpKernel->handle(new ServerRequest('GET', '/admin/proposals'));
        self::assertSame(302, $unauthProposals->getStatusCode());
        self::assertSame('/admin/login', $unauthProposals->getHeaderLine('Location'));

        $loginResponse = self::submitAdminLogin($httpKernel, 'admin', 'ProposalAdmin123!');
        self::assertSame(302, $loginResponse->getStatusCode());
        $sessionToken = self::extractSessionCookie($loginResponse);
        self::assertNotSame('', $sessionToken);

        $proposalsResponse = $httpKernel->handle(
            (new ServerRequest('GET', '/admin/proposals'))
                ->withCookieParams([SessionCookie::DEFAULT_NAME => $sessionToken]),
        );
        self::assertSame(200, $proposalsResponse->getStatusCode());
        self::assertSame(AdminResponder::HTML_CONTENT_TYPE, $proposalsResponse->getHeaderLine('Content-Type'));
        $proposalsHtml = (string) $proposalsResponse->getBody();
        self::assertStringContainsString('Rebrand admin header for Q4 launch', $proposalsHtml);
        self::assertStringContainsString($proposalId, $proposalsHtml);

        $detailResponse = $httpKernel->handle(
            (new ServerRequest('GET', '/admin/proposals/' . $proposalId))
                ->withCookieParams([SessionCookie::DEFAULT_NAME => $sessionToken]),
        );
        self::assertSame(200, $detailResponse->getStatusCode());
        self::assertSame(AdminResponder::HTML_CONTENT_TYPE, $detailResponse->getHeaderLine('Content-Type'));
        self::assertStringContainsString('Proposed Studio CMS', (string) $detailResponse->getBody());
    }

    public function testAdminRoutesLoginFlowAndSecureCookieConfiguration(): void
    {
        $kernel = AppBootstrap::boot(new AppConfig(
            projectRoot: $this->tempDir,
            dsn: 'memory://',
            configSyncDir: $this->tempDir . '/config/sync',
            debug: false,
            adminSecureCookie: false,
            logging: self::testLogging(),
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

        $loginCsrfCookie = self::extractCookie($loginFormResponse, CsrfMiddleware::DEFAULT_COOKIE_NAME);
        $loginCsrfToken = self::extractCsrfToken($loginHtml);
        self::assertNotSame('', $loginCsrfCookie);
        self::assertSame($loginCsrfCookie, $loginCsrfToken);

        $unauthResponse = $httpKernel->handle(new ServerRequest('GET', '/admin'));
        self::assertSame(302, $unauthResponse->getStatusCode());
        self::assertSame('/admin/login', $unauthResponse->getHeaderLine('Location'));

        $loginSubmit = (new ServerRequest('POST', 'http://127.0.0.1:8080/admin/login'))
            ->withHeader('Content-Type', 'application/x-www-form-urlencoded')
            ->withCookieParams([CsrfMiddleware::DEFAULT_COOKIE_NAME => $loginCsrfCookie])
            ->withParsedBody([
                'username' => 'admin',
                'password' => 'AdminPass123!',
                CsrfMiddleware::CSRF_FIELD => $loginCsrfToken,
            ]);
        $loginResponse = $httpKernel->handle($loginSubmit);
        self::assertSame(302, $loginResponse->getStatusCode());
        self::assertSame('/admin', $loginResponse->getHeaderLine('Location'));

        $setCookie = self::findSetCookieHeader($loginResponse, SessionCookie::DEFAULT_NAME);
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
        $httpsLoginResponse = self::submitAdminLogin(
            $httpKernel,
            'admin',
            'AdminPass123!',
            'https://example.test/admin/login',
        );
        self::assertSame(302, $httpsLoginResponse->getStatusCode());
        self::assertStringContainsString(
            '; Secure',
            self::findSetCookieHeader($httpsLoginResponse, SessionCookie::DEFAULT_NAME),
        );

        // Verify PHRAME_ADMIN_SECURE_COOKIE=1 enforces the Secure attribute even over HTTP (behind TLS proxy)
        $secureKernel = AppBootstrap::boot(new AppConfig(
            projectRoot: $this->tempDir,
            dsn: 'memory://',
            configSyncDir: $this->tempDir . '/config/sync',
            debug: false,
            adminSecureCookie: true,
            logging: self::testLogging(),
        ));
        $secureContainer = $secureKernel->container();
        $secureCli = $secureContainer->get(CliApplication::class);
        $secureHttpKernel = $secureContainer->get(HttpKernel::class);
        self::assertInstanceOf(CliApplication::class, $secureCli);
        self::assertInstanceOf(HttpKernel::class, $secureHttpKernel);

        $this->runSiteInstall($secureCli, 'SecurePass123!');

        $secureLoginResponse = self::submitAdminLogin($secureHttpKernel, 'admin', 'SecurePass123!');
        self::assertSame(302, $secureLoginResponse->getStatusCode());
        self::assertStringContainsString(
            '; Secure',
            self::findSetCookieHeader($secureLoginResponse, SessionCookie::DEFAULT_NAME),
        );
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

        $config = AppConfig::fromEnvironment($this->tempDir, [
            'PHRAME_DSN' => 'memory://',
            'PHRAME_LOG_SINKS' => 'null',
            'PHRAME_LOG_REGISTER_ERROR_HANDLERS' => '0',
        ]);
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
        $overrideCsrfCookie = self::extractCookie($loginResponse, CsrfMiddleware::DEFAULT_COOKIE_NAME);
        $overrideCsrfToken = self::extractCsrfToken($loginHtml);
        self::assertNotSame('', $overrideCsrfCookie);
        self::assertSame($overrideCsrfCookie, $overrideCsrfToken);

        $loginSubmit = (new ServerRequest('POST', 'http://127.0.0.1:8080/admin/login'))
            ->withHeader('Content-Type', 'application/x-www-form-urlencoded')
            ->withCookieParams([CsrfMiddleware::DEFAULT_COOKIE_NAME => $overrideCsrfCookie])
            ->withParsedBody([
                'username' => 'admin',
                'password' => 'OverridePass123!',
                CsrfMiddleware::CSRF_FIELD => $overrideCsrfToken,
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

        $config = AppConfig::fromEnvironment($this->tempDir, [
            'PHRAME_DSN' => 'memory://',
            'PHRAME_LOG_SINKS' => 'null',
            'PHRAME_LOG_REGISTER_ERROR_HANDLERS' => '0',
        ]);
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
            logging: self::testLogging(),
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
            logging: self::testLogging(),
        );

        $kernel = AppBootstrap::boot($config);

        self::assertTrue($kernel->isBooted());
        self::assertDirectoryDoesNotExist($this->tempDir . '/var');
    }

    public function testRelativeSqliteDsnAndDirectoriesResolveAgainstProjectRootRegardlessOfCwd(): void
    {
        $publicDir = $this->tempDir . '/public';
        mkdir($publicDir, 0o775, true);

        $previousCwd = getcwd();
        self::assertIsString($previousCwd);
        self::assertTrue(chdir($publicDir));

        try {
            $config = AppConfig::fromEnvironment($this->tempDir, [
                'PHRAME_DSN' => 'sqlite:var/phrame.sqlite',
                'PHRAME_CONFIG_SYNC_DIR' => 'config/sync',
                'PHRAME_ADMIN_TEMPLATES_DIR' => 'templates/admin',
                'PHRAME_ADMIN_ASSETS_DIR' => 'assets/admin',
                'PHRAME_SITE_TEMPLATES_DIR' => 'templates/site',
                'PHRAME_SITE_ASSETS_DIR' => 'assets/site',
                'PHRAME_LOG_SINKS' => 'null',
                'PHRAME_LOG_REGISTER_ERROR_HANDLERS' => '0',
            ]);

            $expectedDbPath = $this->tempDir . '/var/phrame.sqlite';
            self::assertSame('sqlite:' . $expectedDbPath, $config->dsn);
            self::assertSame($this->tempDir . '/config/sync', $config->configSyncDir);
            self::assertSame($this->tempDir . '/templates/admin', $config->adminTemplatesDir);
            self::assertSame($this->tempDir . '/assets/admin', $config->adminAssetsDir);
            self::assertSame($this->tempDir . '/templates/site', $config->siteTemplatesDir);
            self::assertSame($this->tempDir . '/assets/site', $config->siteAssetsDir);

            if (!extension_loaded('pdo_sqlite')) {
                self::markTestSkipped('ext-pdo_sqlite is not loaded in this PHP environment.');
            }

            $kernel = AppBootstrap::boot($config);

            self::assertTrue($kernel->isBooted());
            self::assertFileExists($expectedDbPath);
            self::assertFileDoesNotExist($publicDir . '/var/phrame.sqlite');
            self::assertDirectoryDoesNotExist($publicDir . '/var');
        } finally {
            chdir($previousCwd);
        }
    }

    public function testDecodesPercentEncodedSqlitePathWhenCreatingParentDirectory(): void
    {
        if (!extension_loaded('pdo_sqlite')) {
            self::markTestSkipped('ext-pdo_sqlite is not loaded in this PHP environment.');
        }

        $config = AppConfig::fromEnvironment($this->tempDir, [
            'PHRAME_DSN' => 'sqlite:var/my%20dir/phrame.sqlite',
            'PHRAME_LOG_SINKS' => 'null',
            'PHRAME_LOG_REGISTER_ERROR_HANDLERS' => '0',
        ]);

        self::assertSame('sqlite:' . $this->tempDir . '/var/my%20dir/phrame.sqlite', $config->dsn);

        $kernel = AppBootstrap::boot($config);

        self::assertTrue($kernel->isBooted());
        self::assertDirectoryExists($this->tempDir . '/var/my dir');
        self::assertFileExists($this->tempDir . '/var/my dir/phrame.sqlite');
        self::assertDirectoryDoesNotExist($this->tempDir . '/var/my%20dir');
    }

    public function testThrowsRuntimeExceptionWhenSqliteParentDirectoryCannotBeCreated(): void
    {
        $blockingFile = $this->tempDir . '/not-a-dir';
        file_put_contents($blockingFile, 'blocker');

        $config = new AppConfig(
            projectRoot: $this->tempDir,
            dsn: 'sqlite:' . $blockingFile . '/phrame.sqlite',
            configSyncDir: $this->tempDir . '/config/sync',
            logging: self::testLogging(),
        );

        $previousHandler = set_error_handler(static fn(): bool => true);
        try {
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('Failed to create SQLite database directory');

            AppBootstrap::boot($config);
        } finally {
            restore_error_handler();
            unset($previousHandler);
        }
    }

    public function testAppModuleMetadataAndDependencies(): void
    {
        $module = new AppModule();

        self::assertSame('phrame.app', $module->name());
        self::assertSame([
            'phrame.database',
            'phrame.user',
            'phrame.cli',
            'phrame.routing',
        ], $module->dependencies());
    }

    public function testDiscoversCustomModuleFromConfigModulesAcrossHttpCliAndMcp(): void
    {
        mkdir($this->tempDir . '/config', 0o775, true);
        file_put_contents(
            $this->tempDir . '/config/modules.php',
            sprintf("<?php\n\ndeclare(strict_types=1);\n\nreturn [new \\%s('from-config')];\n", FullStackCustomModule::class),
        );

        $config = AppConfig::fromEnvironment($this->tempDir, [
            'PHRAME_DSN' => 'memory://',
            'PHRAME_LOG_SINKS' => 'null',
            'PHRAME_LOG_REGISTER_ERROR_HANDLERS' => '0',
        ]);
        $kernel = AppBootstrap::boot($config);
        $container = $kernel->container();

        self::assertCount(15, $kernel->modules());
        self::assertSame('from-config', $container->get('acme.widgets.greeting'));

        // CLI command + site:install custom schema registered automatically
        $cli = $container->get(CliApplication::class);
        self::assertInstanceOf(CliApplication::class, $cli);
        $pingPayload = $this->runCliJson($cli, [FullStackCustomModule::CLI_COMMAND]);
        self::assertSame(['module' => FullStackCustomModule::NAME, 'greeting' => 'from-config'], $pingPayload);

        $installPayload = $this->runSiteInstallJson($cli, [
            '--admin-password=WidgetAdmin123!',
            '--issue-agent-token',
            '--agent-name=widget-bot',
            '--agent-scopes=widgets.read',
        ]);
        self::assertIsArray($installPayload['schemas_installed']);
        self::assertContains(FullStackCustomModule::TABLE_NAME, $installPayload['schemas_installed']);
        self::assertIsArray($installPayload['agent_token']);
        self::assertIsString($installPayload['agent_token']['plaintext_token']);
        $token = $installPayload['agent_token']['plaintext_token'];

        $connection = $container->get(ConnectionInterface::class);
        self::assertInstanceOf(ConnectionInterface::class, $connection);
        self::assertTrue($connection->schema()->hasTable(FullStackCustomModule::TABLE_NAME));

        // HTTP route registered automatically (and respects deny-by-default Bearer auth)
        $httpKernel = $container->get(HttpKernel::class);
        self::assertInstanceOf(HttpKernel::class, $httpKernel);
        $unauthResponse = $httpKernel->handle(new ServerRequest('GET', FullStackCustomModule::ROUTE_PATH));
        self::assertSame(401, $unauthResponse->getStatusCode());

        $httpResponse = $httpKernel->handle(
            (new ServerRequest('GET', FullStackCustomModule::ROUTE_PATH))
                ->withHeader('Authorization', 'Bearer ' . $token),
        );
        self::assertSame(200, $httpResponse->getStatusCode());
        $httpPayload = json_decode((string) $httpResponse->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(['module' => FullStackCustomModule::NAME, 'greeting' => 'from-config'], $httpPayload);

        // OperationRegistry keeps canonical dotted name; MCP exposes underscore tool name
        $operationRegistry = $container->get(OperationRegistry::class);
        self::assertInstanceOf(OperationRegistry::class, $operationRegistry);
        self::assertTrue($operationRegistry->has(FullStackCustomModule::OPERATION_NAME));

        // MCP tool registered automatically and callable by scoped agent
        $authenticator = $container->get(TokenAuthenticatorInterface::class);
        $mcpServer = $container->get(McpServerInterface::class);
        self::assertInstanceOf(TokenAuthenticatorInterface::class, $authenticator);
        self::assertInstanceOf(McpServerInterface::class, $mcpServer);

        $actor = $authenticator->authenticate($token);
        $toolsResponse = $mcpServer->handle(new JsonRpcRequest(JsonRpcRequest::VERSION, 'tools/list', [], 1), $actor);
        self::assertNotNull($toolsResponse);
        self::assertFalse($toolsResponse->isError());
        self::assertIsArray($toolsResponse->result);
        self::assertIsArray($toolsResponse->result['tools']);
        $toolNames = array_column($toolsResponse->result['tools'], 'name');
        self::assertContains('widgets_ping', $toolNames);
        self::assertNotContains(FullStackCustomModule::OPERATION_NAME, $toolNames);

        $callResponse = $mcpServer->handle(
            new JsonRpcRequest(
                JsonRpcRequest::VERSION,
                'tools/call',
                ['name' => 'widgets_ping', 'arguments' => []],
                2,
            ),
            $actor,
        );
        self::assertNotNull($callResponse);
        self::assertFalse($callResponse->isError());
        self::assertIsArray($callResponse->result);
        self::assertIsArray($callResponse->result['content'] ?? null);
        self::assertIsArray($callResponse->result['content'][0] ?? null);
        self::assertIsString($callResponse->result['content'][0]['text'] ?? null);
        self::assertStringContainsString('from-config', $callResponse->result['content'][0]['text']);
    }

    public function testDiscoversCustomModuleFromComposerExtraAndRespectsDisableFlag(): void
    {
        mkdir($this->tempDir . '/vendor/composer', 0o775, true);
        file_put_contents(
            $this->tempDir . '/vendor/composer/installed.json',
            json_encode([
                'packages' => [
                    [
                        'name' => 'acme/widgets',
                        'extra' => [
                            'phramecms' => [
                                'modules' => [FullStackCustomModule::class],
                            ],
                        ],
                    ],
                ],
            ], JSON_THROW_ON_ERROR),
        );

        // Enabled by default
        $enabledConfig = AppConfig::fromEnvironment($this->tempDir, [
            'PHRAME_DSN' => 'memory://',
            'PHRAME_LOG_SINKS' => 'null',
            'PHRAME_LOG_REGISTER_ERROR_HANDLERS' => '0',
        ]);
        self::assertTrue($enabledConfig->discoverComposerModules);
        $enabledKernel = AppBootstrap::boot($enabledConfig);
        self::assertCount(15, $enabledKernel->modules());
        self::assertSame('hello', $enabledKernel->container()->get('acme.widgets.greeting'));

        // Disabled via PHRAME_DISCOVER_COMPOSER_MODULES=0
        $disabledConfig = AppConfig::fromEnvironment($this->tempDir, [
            'PHRAME_DSN' => 'memory://',
            'PHRAME_DISCOVER_COMPOSER_MODULES' => '0',
            'PHRAME_LOG_SINKS' => 'null',
            'PHRAME_LOG_REGISTER_ERROR_HANDLERS' => '0',
        ]);
        self::assertFalse($disabledConfig->discoverComposerModules);
        $disabledKernel = AppBootstrap::boot($disabledConfig);
        self::assertCount(14, $disabledKernel->modules());
        self::assertFalse($disabledKernel->container()->has('acme.widgets.greeting'));
    }

    public function testSiteTemplateAndAssetOverrideDirectoriesWireIntoThemeModule(): void
    {
        $siteTemplates = $this->tempDir . '/templates/site';
        $siteAssets = $this->tempDir . '/assets/site';
        mkdir($siteTemplates, 0o775, true);
        mkdir($siteAssets, 0o775, true);

        file_put_contents($siteTemplates . '/probe.html.twig', 'SITE_OVERRIDE_OK');
        file_put_contents($siteAssets . '/site.css', '/* site override css */');

        $siteThemeModule = new class implements ModuleInterface {
            public function name(): string
            {
                return 'app.test_site_theme';
            }

            /** @return list<string> */
            public function dependencies(): array
            {
                return [ThemeModule::NAME];
            }

            public function register(ContainerBuilderInterface $builder): void
            {
                $builder->singleton(
                    'app.test_site_theme.theme',
                    static fn(): SiteThemeInterface => new class implements SiteThemeInterface {
                        public function id(): string
                        {
                            return 'starter';
                        }

                        public function label(): string
                        {
                            return 'Starter';
                        }

                        public function templatePaths(): array
                        {
                            return [];
                        }

                        public function assets(): array
                        {
                            return [];
                        }

                        public function stylesheets(): array
                        {
                            return ['/theme/assets/site.css'];
                        }

                        public function scripts(): array
                        {
                            return [];
                        }

                        public function variables(): array
                        {
                            return [];
                        }
                    },
                    [SiteThemeInterface::SERVICE_TAG],
                );
            }

            public function boot(\Psr\Container\ContainerInterface $container): void {}
        };

        $config = AppConfig::fromEnvironment($this->tempDir, [
            'PHRAME_DSN' => 'memory://',
            'PHRAME_DISCOVER_COMPOSER_MODULES' => '0',
            'PHRAME_LOG_SINKS' => 'null',
            'PHRAME_LOG_REGISTER_ERROR_HANDLERS' => '0',
        ]);
        self::assertSame($siteTemplates, $config->siteTemplatesDir);
        self::assertSame($siteAssets, $config->siteAssetsDir);

        $kernel = AppBootstrap::boot($config, [$siteThemeModule]);
        $container = $kernel->container();

        $siteRenderer = $container->get(TemplateRendererInterface::class);
        self::assertInstanceOf(TemplateRendererInterface::class, $siteRenderer);
        self::assertSame('SITE_OVERRIDE_OK', trim($siteRenderer->render('probe.html.twig')));

        $httpKernel = $container->get(HttpKernel::class);
        self::assertInstanceOf(HttpKernel::class, $httpKernel);
        $assetResp = $httpKernel->handle(new ServerRequest('GET', '/theme/assets/site.css'));
        self::assertSame(200, $assetResp->getStatusCode());
        self::assertSame('/* site override css */', (string) $assetResp->getBody());
    }

    public function testSqliteHelpersMarkDsnAsSensitiveParameter(): void
    {
        foreach (['ensureSqliteParentDirectory', 'extractSqliteFilePath'] as $methodName) {
            $method = new ReflectionMethod(AppBootstrap::class, $methodName);
            $parameters = $method->getParameters();
            self::assertCount(1, $parameters);
            self::assertSame('dsn', $parameters[0]->getName());
            self::assertNotEmpty(
                $parameters[0]->getAttributes(SensitiveParameter::class),
                sprintf('Expected #[SensitiveParameter] on %s($dsn).', $methodName),
            );
        }
    }

    public function testLoggingModuleBootsFirstResolvesMonologFactoryAndWritesToTempFileSink(): void
    {
        $logDir = $this->tempDir . '/var/log';
        $config = AppConfig::fromEnvironment($this->tempDir, [
            'PHRAME_DSN' => 'memory://',
            'PHRAME_LOG_SINKS' => 'file',
            'PHRAME_LOG_DIR' => $logDir,
            'PHRAME_LOG_LEVEL' => 'debug',
            'PHRAME_LOG_FORMAT' => 'json',
            'PHRAME_LOG_REGISTER_ERROR_HANDLERS' => '0',
        ]);

        $kernel = AppBootstrap::boot($config);
        $modules = $kernel->modules();
        self::assertNotEmpty($modules);
        self::assertSame(LoggingModule::NAME, $modules[0]->name());

        $container = $kernel->container();
        self::assertSame($config->loggingConfig(), $container->get(LoggingConfig::class));

        $factory = $container->get(LoggerChannelFactoryInterface::class);
        self::assertInstanceOf(MonologChannelFactory::class, $factory);

        $phpErrorHandler = $container->get(PhpErrorHandler::class);
        self::assertInstanceOf(PhpErrorHandler::class, $phpErrorHandler);
        self::assertFalse($phpErrorHandler->isRegistered());

        $appLogger = $container->get(LoggerInterface::class);
        self::assertInstanceOf(LoggerInterface::class, $appLogger);
        $appLogger->info('Skeleton bootstrap log check', ['password' => 'do-not-leak', 'feature' => 'logging']);
        $factory->channel('routing')->warning('Routing channel check');

        $logFiles = glob($logDir . '/phrame-*.jsonl');
        self::assertIsArray($logFiles);
        self::assertCount(1, $logFiles);

        $contents = file_get_contents($logFiles[0]);
        self::assertIsString($contents);
        $lines = array_values(array_filter(explode("\n", trim($contents)), static fn(string $line): bool => $line !== ''));
        self::assertCount(2, $lines);

        $first = json_decode($lines[0], true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($first);
        self::assertSame('app', $first['channel'] ?? null);
        self::assertSame('info', $first['level'] ?? null);
        self::assertSame('Skeleton bootstrap log check', $first['message'] ?? null);
        self::assertIsArray($first['context'] ?? null);
        self::assertSame('[REDACTED]', $first['context']['password'] ?? null);
        self::assertSame('logging', $first['context']['feature'] ?? null);

        $second = json_decode($lines[1], true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($second);
        self::assertSame('routing', $second['channel'] ?? null);
        self::assertSame('warning', $second['level'] ?? null);
        self::assertSame('Routing channel check', $second['message'] ?? null);
    }

    public function testLoggingModuleWiresDefaultStderrAndFileSinksAndRegistersErrorHandlerWhenEnabled(): void
    {
        $logDir = $this->tempDir . '/var/log';
        $config = AppConfig::fromEnvironment($this->tempDir, [
            'PHRAME_DSN' => 'memory://',
            'PHRAME_LOG_DIR' => $logDir,
        ]);

        self::assertSame([LogSink::Stderr, LogSink::File], $config->loggingConfig()->sinks);
        self::assertTrue($config->loggingConfig()->registerErrorHandlers);

        $kernel = AppBootstrap::boot($config);
        $container = $kernel->container();
        $phpErrorHandler = $container->get(PhpErrorHandler::class);
        self::assertInstanceOf(PhpErrorHandler::class, $phpErrorHandler);

        try {
            self::assertTrue($phpErrorHandler->isRegistered());

            $factory = $container->get(LoggerChannelFactoryInterface::class);
            self::assertInstanceOf(MonologChannelFactory::class, $factory);

            $logger = $factory->channel('app');
            self::assertInstanceOf(Logger::class, $logger);
            self::assertCount(2, $logger->getHandlers());
        } finally {
            $phpErrorHandler->unregister();
        }
    }

    public function testEnvExampleAndGitignoreDocumentLoggingDefaults(): void
    {
        $projectRoot = dirname(__DIR__);

        $envExample = file_get_contents($projectRoot . '/.env.example');
        self::assertIsString($envExample);
        foreach ([
            'PHRAME_AUDIT_READS=0',
            'PHRAME_LOG_SINKS=stderr,file',
            'PHRAME_LOG_SINKS=stderr',
            'PHRAME_LOG_LEVEL=',
            'PHRAME_LOG_FORMAT=auto',
            'PHRAME_LOG_DIR=',
            'PHRAME_LOG_MAX_FILES=7',
            'PHRAME_LOG_FINGERS_CROSSED=0',
            'PHRAME_LOG_DB_LEVEL=warning',
            'PHRAME_LOG_DB_MAX_ROWS=5000',
            'PHRAME_LOG_REGISTER_ERROR_HANDLERS=1',
        ] as $expectedLine) {
            self::assertStringContainsString($expectedLine, $envExample);
        }

        $gitignore = file_get_contents($projectRoot . '/.gitignore');
        self::assertIsString($gitignore);
        self::assertStringContainsString('/var/log/', $gitignore);
    }

    public function testAuditReadsToggleControlsAnonymousContentReadAuditingInMemory(): void
    {
        // Default PHRAME_AUDIT_READS=0: mutations & denied reads are audited, successful anonymous reads are not.
        $disabledKernel = AppBootstrap::boot(AppConfig::fromEnvironment($this->tempDir, [
            'PHRAME_DSN' => 'memory://',
            'PHRAME_CONFIG_SYNC_DIR' => $this->tempDir . '/config/sync',
            'PHRAME_AUDIT_READS' => '0',
            'PHRAME_LOG_SINKS' => 'null',
            'PHRAME_LOG_REGISTER_ERROR_HANDLERS' => '0',
        ]));
        $disabledContainer = $disabledKernel->container();
        $disabledSetup = $this->seedPublishedArticleSite($disabledContainer);

        $disabledAudit = $disabledContainer->get(AuditRepositoryInterface::class);
        $disabledHttp = $disabledContainer->get(HttpKernel::class);
        self::assertInstanceOf(AuditRepositoryInterface::class, $disabledAudit);
        self::assertInstanceOf(HttpKernel::class, $disabledHttp);

        // Mutations executed during setup (entity.create, entity.transition) were audited even with PHRAME_AUDIT_READS=0
        $mutationAuditBefore = $disabledAudit->query(new AuditQuery(limit: 100, operation: 'entity.create'));
        self::assertGreaterThanOrEqual(1, $mutationAuditBefore->total);
        self::assertSame(0, $disabledAudit->query(new AuditQuery(limit: 100, operation: 'entity.list'))->total);
        self::assertSame(0, $disabledAudit->query(new AuditQuery(limit: 100, operation: 'entity.get'))->total);

        $anonListDisabled = $disabledHttp->handle(new ServerRequest('GET', '/api/v1/content/content/article'));
        self::assertSame(200, $anonListDisabled->getStatusCode(), (string) $anonListDisabled->getBody());
        $anonGetDisabled = $disabledHttp->handle(new ServerRequest(
            'GET',
            sprintf('/api/v1/content/content/article/%s', rawurlencode($disabledSetup['article_id'])),
        ));
        self::assertSame(200, $anonGetDisabled->getStatusCode(), (string) $anonGetDisabled->getBody());

        self::assertSame(0, $disabledAudit->query(new AuditQuery(limit: 100, operation: 'entity.list'))->total);
        self::assertSame(0, $disabledAudit->query(new AuditQuery(limit: 100, operation: 'entity.get'))->total);

        // Denied reads MUST still be audited even when PHRAME_AUDIT_READS=0
        $deniedListResponse = $disabledHttp->handle(
            (new ServerRequest('GET', '/api/v1/content/content/article'))
                ->withHeader('Authorization', 'Bearer ' . $disabledSetup['denied_token']),
        );
        self::assertSame(403, $deniedListResponse->getStatusCode(), (string) $deniedListResponse->getBody());
        $deniedListAudit = $disabledAudit->query(new AuditQuery(limit: 100, operation: 'entity.list'));
        self::assertSame(1, $deniedListAudit->total);
        self::assertFalse($deniedListAudit->records[0]->success);

        // Opt-in PHRAME_AUDIT_READS=1: successful anonymous entity.list & entity.get reads ARE audited
        $enabledKernel = AppBootstrap::boot(AppConfig::fromEnvironment($this->tempDir, [
            'PHRAME_DSN' => 'memory://',
            'PHRAME_CONFIG_SYNC_DIR' => $this->tempDir . '/config/sync',
            'PHRAME_AUDIT_READS' => '1',
            'PHRAME_LOG_SINKS' => 'null',
            'PHRAME_LOG_REGISTER_ERROR_HANDLERS' => '0',
        ]));
        $enabledContainer = $enabledKernel->container();
        $enabledSetup = $this->seedPublishedArticleSite($enabledContainer);

        $enabledAudit = $enabledContainer->get(AuditRepositoryInterface::class);
        $enabledHttp = $enabledContainer->get(HttpKernel::class);
        self::assertInstanceOf(AuditRepositoryInterface::class, $enabledAudit);
        self::assertInstanceOf(HttpKernel::class, $enabledHttp);

        $anonListEnabled = $enabledHttp->handle(new ServerRequest('GET', '/api/v1/content/content/article'));
        self::assertSame(200, $anonListEnabled->getStatusCode(), (string) $anonListEnabled->getBody());
        $anonGetEnabled = $enabledHttp->handle(new ServerRequest(
            'GET',
            sprintf('/api/v1/content/content/article/%s', rawurlencode($enabledSetup['article_id'])),
        ));
        self::assertSame(200, $anonGetEnabled->getStatusCode(), (string) $anonGetEnabled->getBody());

        $enabledListAudit = $enabledAudit->query(new AuditQuery(limit: 100, operation: 'entity.list'));
        self::assertSame(1, $enabledListAudit->total);
        self::assertTrue($enabledListAudit->records[0]->success);
        self::assertSame(AuthenticatedActor::ANONYMOUS_ACTOR_ID, $enabledListAudit->records[0]->actorId);
        self::assertSame(ActorType::Human, $enabledListAudit->records[0]->actorType);

        $enabledGetAudit = $enabledAudit->query(new AuditQuery(limit: 100, operation: 'entity.get'));
        self::assertSame(1, $enabledGetAudit->total);
        self::assertTrue($enabledGetAudit->records[0]->success);
        self::assertSame(AuthenticatedActor::ANONYMOUS_ACTOR_ID, $enabledGetAudit->records[0]->actorId);
        self::assertSame(ActorType::Human, $enabledGetAudit->records[0]->actorType);
    }

    public function testSqliteCrossBootIdempotencyReplayAndInputHashMismatchRejection(): void
    {
        if (!extension_loaded('pdo_sqlite')) {
            self::markTestSkipped('ext-pdo_sqlite is not loaded in this PHP environment.');
        }

        $dsn = 'sqlite:' . $this->tempDir . '/var/idempotency-e2e.sqlite';
        $config = new AppConfig(
            projectRoot: $this->tempDir,
            dsn: $dsn,
            configSyncDir: $this->tempDir . '/config/sync',
            logging: self::testLogging(),
        );

        // Boot 1: install schemas (including phrame_idempotency_records) and execute a live operation with idempotency_key
        $kernel1 = AppBootstrap::boot($config);
        $container1 = $kernel1->container();
        $cli1 = $container1->get(CliApplication::class);
        $connection1 = $container1->get(ConnectionInterface::class);
        $idempotencyStore1 = $container1->get(IdempotencyStoreInterface::class);
        $authenticator1 = $container1->get(TokenAuthenticatorInterface::class);
        $bus1 = $container1->get(OperationBus::class);
        self::assertInstanceOf(CliApplication::class, $cli1);
        self::assertInstanceOf(ConnectionInterface::class, $connection1);
        self::assertInstanceOf(DatabaseIdempotencyStore::class, $idempotencyStore1);
        self::assertInstanceOf(TokenAuthenticatorInterface::class, $authenticator1);
        self::assertInstanceOf(OperationBus::class, $bus1);

        $installPayload = $this->runSiteInstallJson($cli1, [
            '--admin-password=IdempotencyPass123!',
            '--issue-agent-token',
            '--agent-name=idem-worker',
            '--agent-scopes=*',
        ]);
        self::assertIsArray($installPayload['schemas_installed']);
        self::assertContains(IdempotencySchemaInstaller::DEFAULT_TABLE, $installPayload['schemas_installed']);
        self::assertTrue($connection1->schema()->hasTable(IdempotencySchemaInstaller::DEFAULT_TABLE));

        self::assertIsArray($installPayload['agent_token']);
        $plaintextToken = $installPayload['agent_token']['plaintext_token'];
        self::assertIsString($plaintextToken);
        $actor1 = $authenticator1->authenticate($plaintextToken);

        $this->provisionArticleSchema($bus1, $actor1);

        $idempotencyKey = 'idem-cross-boot-' . bin2hex(random_bytes(8));
        $originalInput = [
            'entity_type' => 'content',
            'bundle' => 'article',
            'fields' => [
                'title' => 'Persistent Idempotent Article',
            ],
        ];

        $firstResult = $bus1->execute(new OperationRequest(
            operation: 'entity.create',
            input: $originalInput,
            context: new ExecutionContext(
                actor: $actor1,
                correlationId: bin2hex(random_bytes(8)),
                idempotencyKey: $idempotencyKey,
            ),
        ));
        self::assertIsArray($firstResult->data['entity'] ?? null);
        $createdId = $firstResult->data['entity']['id'] ?? null;
        self::assertIsString($createdId);

        // Boot 2: brand-new Kernel instance backed by the same SQLite database (simulates PHP-FPM / CLI process boundary)
        $kernel2 = AppBootstrap::boot($config);
        $container2 = $kernel2->container();
        $idempotencyStore2 = $container2->get(IdempotencyStoreInterface::class);
        $authenticator2 = $container2->get(TokenAuthenticatorInterface::class);
        $bus2 = $container2->get(OperationBus::class);
        self::assertInstanceOf(DatabaseIdempotencyStore::class, $idempotencyStore2);
        self::assertInstanceOf(TokenAuthenticatorInterface::class, $authenticator2);
        self::assertInstanceOf(OperationBus::class, $bus2);

        $actor2 = $authenticator2->authenticate($plaintextToken);

        // Re-running with the same idempotency_key + identical input replays the original OperationResult without duplicating
        $replayedResult = $bus2->execute(new OperationRequest(
            operation: 'entity.create',
            input: $originalInput,
            context: new ExecutionContext(
                actor: $actor2,
                correlationId: bin2hex(random_bytes(8)),
                idempotencyKey: $idempotencyKey,
            ),
        ));
        self::assertSame($firstResult->data, $replayedResult->data);
        self::assertSame($createdId, $replayedResult->data['entity']['id'] ?? null);

        $listAfterReplay = $bus2->execute(new OperationRequest(
            operation: 'entity.list',
            input: [
                'entity_type' => 'content',
                'bundle' => 'article',
            ],
            context: new ExecutionContext(
                actor: $actor2,
                correlationId: bin2hex(random_bytes(8)),
            ),
        ));
        self::assertSame(1, $listAfterReplay->data['total'] ?? null);

        // Re-running with the same idempotency_key + different input MUST reject with IdempotencyConflictException
        try {
            $bus2->execute(new OperationRequest(
                operation: 'entity.create',
                input: [
                    'entity_type' => 'content',
                    'bundle' => 'article',
                    'fields' => [
                        'title' => 'Conflicting Input Payload',
                    ],
                ],
                context: new ExecutionContext(
                    actor: $actor2,
                    correlationId: bin2hex(random_bytes(8)),
                    idempotencyKey: $idempotencyKey,
                ),
            ));
            self::fail('Expected IdempotencyConflictException when reusing idempotency_key with different input.');
        } catch (IdempotencyConflictException $e) {
            self::assertStringContainsString($idempotencyKey, $e->getMessage());
        }

        $listAfterConflict = $bus2->execute(new OperationRequest(
            operation: 'entity.list',
            input: [
                'entity_type' => 'content',
                'bundle' => 'article',
            ],
            context: new ExecutionContext(
                actor: $actor2,
                correlationId: bin2hex(random_bytes(8)),
            ),
        ));
        self::assertSame(1, $listAfterConflict->data['total'] ?? null);
    }

    public function testSqliteCrossBootAuditReadsToggleControlsAnonymousContentReads(): void
    {
        if (!extension_loaded('pdo_sqlite')) {
            self::markTestSkipped('ext-pdo_sqlite is not loaded in this PHP environment.');
        }

        $dsn = 'sqlite:' . $this->tempDir . '/var/audit-reads-e2e.sqlite';

        // Boot 1: PHRAME_AUDIT_READS=0 (default)
        $kernelDisabled = AppBootstrap::boot(AppConfig::fromEnvironment($this->tempDir, [
            'PHRAME_DSN' => $dsn,
            'PHRAME_CONFIG_SYNC_DIR' => $this->tempDir . '/config/sync',
            'PHRAME_AUDIT_READS' => '0',
            'PHRAME_LOG_SINKS' => 'null',
            'PHRAME_LOG_REGISTER_ERROR_HANDLERS' => '0',
        ]));
        $container1 = $kernelDisabled->container();
        $setup = $this->seedPublishedArticleSite($container1);
        $audit1 = $container1->get(AuditRepositoryInterface::class);
        $http1 = $container1->get(HttpKernel::class);
        self::assertInstanceOf(AuditRepositoryInterface::class, $audit1);
        self::assertInstanceOf(HttpKernel::class, $http1);

        self::assertGreaterThanOrEqual(1, $audit1->query(new AuditQuery(limit: 100, operation: 'entity.create'))->total);
        self::assertSame(0, $audit1->query(new AuditQuery(limit: 100, operation: 'entity.list'))->total);
        self::assertSame(0, $audit1->query(new AuditQuery(limit: 100, operation: 'entity.get'))->total);

        $listResp1 = $http1->handle(new ServerRequest('GET', '/api/v1/content/content/article'));
        self::assertSame(200, $listResp1->getStatusCode(), (string) $listResp1->getBody());
        $getResp1 = $http1->handle(new ServerRequest(
            'GET',
            sprintf('/api/v1/content/content/article/%s', rawurlencode($setup['article_id'])),
        ));
        self::assertSame(200, $getResp1->getStatusCode(), (string) $getResp1->getBody());

        self::assertSame(0, $audit1->query(new AuditQuery(limit: 100, operation: 'entity.list'))->total);
        self::assertSame(0, $audit1->query(new AuditQuery(limit: 100, operation: 'entity.get'))->total);

        // Denied read is still audited when PHRAME_AUDIT_READS=0
        $deniedResp = $http1->handle(
            (new ServerRequest('GET', '/api/v1/content/content/article'))
                ->withHeader('Authorization', 'Bearer ' . $setup['denied_token']),
        );
        self::assertSame(403, $deniedResp->getStatusCode(), (string) $deniedResp->getBody());
        $deniedAudit = $audit1->query(new AuditQuery(limit: 100, operation: 'entity.list'));
        self::assertSame(1, $deniedAudit->total);
        self::assertFalse($deniedAudit->records[0]->success);

        // Boot 2: separate Kernel on the same SQLite DB with PHRAME_AUDIT_READS=1
        $kernelEnabled = AppBootstrap::boot(AppConfig::fromEnvironment($this->tempDir, [
            'PHRAME_DSN' => $dsn,
            'PHRAME_CONFIG_SYNC_DIR' => $this->tempDir . '/config/sync',
            'PHRAME_AUDIT_READS' => '1',
            'PHRAME_LOG_SINKS' => 'null',
            'PHRAME_LOG_REGISTER_ERROR_HANDLERS' => '0',
        ]));
        $container2 = $kernelEnabled->container();
        $audit2 = $container2->get(AuditRepositoryInterface::class);
        $http2 = $container2->get(HttpKernel::class);
        self::assertInstanceOf(AuditRepositoryInterface::class, $audit2);
        self::assertInstanceOf(HttpKernel::class, $http2);

        $listResp2 = $http2->handle(new ServerRequest('GET', '/api/v1/content/content/article'));
        self::assertSame(200, $listResp2->getStatusCode(), (string) $listResp2->getBody());
        $getResp2 = $http2->handle(new ServerRequest(
            'GET',
            sprintf('/api/v1/content/content/article/%s', rawurlencode($setup['article_id'])),
        ));
        self::assertSame(200, $getResp2->getStatusCode(), (string) $getResp2->getBody());

        $listAuditAfter = $audit2->query(new AuditQuery(limit: 100, operation: 'entity.list'));
        self::assertSame(2, $listAuditAfter->total);
        $anonListRecords = array_values(array_filter(
            $listAuditAfter->records,
            static fn($record): bool => $record->success && $record->actorId === AuthenticatedActor::ANONYMOUS_ACTOR_ID,
        ));
        self::assertCount(1, $anonListRecords);

        $getAuditAfter = $audit2->query(new AuditQuery(limit: 100, operation: 'entity.get'));
        self::assertSame(1, $getAuditAfter->total);
        self::assertTrue($getAuditAfter->records[0]->success);
        self::assertSame(AuthenticatedActor::ANONYMOUS_ACTOR_ID, $getAuditAfter->records[0]->actorId);
        self::assertSame(ActorType::Human, $getAuditAfter->records[0]->actorType);
    }

    /**
     * @return array{article_id: string, denied_token: string}
     */
    private function seedPublishedArticleSite(ContainerInterface $container): array
    {
        $cli = $container->get(CliApplication::class);
        $authenticator = $container->get(TokenAuthenticatorInterface::class);
        $bus = $container->get(OperationBus::class);
        $roles = $container->get(RoleRepositoryInterface::class);
        $tokenManager = $container->get(AgentTokenManager::class);
        self::assertInstanceOf(CliApplication::class, $cli);
        self::assertInstanceOf(TokenAuthenticatorInterface::class, $authenticator);
        self::assertInstanceOf(OperationBus::class, $bus);
        self::assertInstanceOf(RoleRepositoryInterface::class, $roles);
        self::assertInstanceOf(AgentTokenManager::class, $tokenManager);

        $installPayload = $this->runSiteInstallJson($cli, [
            '--admin-password=AuditTogglePass123!',
            '--issue-agent-token',
            '--agent-name=audit-seeder',
            '--agent-scopes=*',
        ]);
        self::assertIsArray($installPayload['admin_user']);
        $adminUserId = $installPayload['admin_user']['id'];
        self::assertIsString($adminUserId);
        self::assertIsArray($installPayload['agent_token']);
        $adminToken = $installPayload['agent_token']['plaintext_token'];
        self::assertIsString($adminToken);
        $actor = $authenticator->authenticate($adminToken);

        $this->provisionArticleSchema($bus, $actor);

        $created = $bus->execute(new OperationRequest(
            operation: 'entity.create',
            input: [
                'entity_type' => 'content',
                'bundle' => 'article',
                'fields' => [
                    'title' => 'Public Welcome Post',
                ],
            ],
            context: new ExecutionContext(
                actor: $actor,
                correlationId: bin2hex(random_bytes(8)),
            ),
        ));
        self::assertIsArray($created->data['entity'] ?? null);
        $articleId = $created->data['entity']['id'] ?? null;
        self::assertIsString($articleId);

        $bus->execute(new OperationRequest(
            operation: 'entity.transition',
            input: [
                'id' => $articleId,
                'state' => 'published',
            ],
            context: new ExecutionContext(
                actor: $actor,
                correlationId: bin2hex(random_bytes(8)),
            ),
        ));

        $roles->save(new Role(
            id: AuthenticatedActor::ANONYMOUS_ROLE_ID,
            name: 'anonymous',
            label: 'Anonymous',
            permissions: ['entity.content.article.read_published'],
        ));

        $deniedToken = $tokenManager->issue(
            name: 'no-content-read-bot',
            scopes: ['schema.read'],
            onBehalfOf: $adminUserId,
        )->plaintextToken;

        return [
            'article_id' => $articleId,
            'denied_token' => $deniedToken,
        ];
    }

    private function provisionArticleSchema(OperationBus $bus, ActorInterface $actor): void
    {
        $bus->execute(new OperationRequest(
            operation: 'entity_type.create',
            input: [
                'id' => 'content',
                'label' => 'Content',
            ],
            context: new ExecutionContext(
                actor: $actor,
                correlationId: bin2hex(random_bytes(8)),
            ),
        ));

        $bus->execute(new OperationRequest(
            operation: 'bundle.create',
            input: [
                'entity_type' => 'content',
                'id' => 'article',
                'label' => 'Article',
            ],
            context: new ExecutionContext(
                actor: $actor,
                correlationId: bin2hex(random_bytes(8)),
            ),
        ));

        $bus->execute(new OperationRequest(
            operation: 'field_storage.create',
            input: [
                'entity_type' => 'content',
                'name' => 'title',
                'type' => 'string',
            ],
            context: new ExecutionContext(
                actor: $actor,
                correlationId: bin2hex(random_bytes(8)),
            ),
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
            context: new ExecutionContext(
                actor: $actor,
                correlationId: bin2hex(random_bytes(8)),
            ),
        ));
    }

    private static function testLogging(): LoggingConfig
    {
        return new LoggingConfig(sinks: [LogSink::Null], registerErrorHandlers: false);
    }

    /**
     * @param list<string> $args
     *
     * @return array<string, mixed>
     */
    private function runCliJson(CliApplication $cli, array $args): array
    {
        $stdout = fopen('php://memory', 'wb+');
        $stderr = fopen('php://memory', 'wb+');
        self::assertIsResource($stdout);
        self::assertIsResource($stderr);

        try {
            $exitCode = $cli->run(['bin/phrame', ...$args, '--json'], $stdout, $stderr);
            self::assertSame(ExitCode::Ok, $exitCode);
            rewind($stdout);
            $raw = stream_get_contents($stdout);
            self::assertIsString($raw);
            $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
            self::assertIsArray($decoded);

            $result = [];
            foreach ($decoded as $key => $value) {
                $result[(string) $key] = $value;
            }

            return $result;
        } finally {
            fclose($stdout);
            fclose($stderr);
        }
    }

    private function runSiteInstall(CliApplication $cli, string $password): void
    {
        $this->runSiteInstallJson($cli, ['--admin-password=' . $password]);
    }

    /**
     * @param list<string> $extraArgs
     *
     * @return array<string, mixed>
     */
    private function runSiteInstallJson(CliApplication $cli, array $extraArgs = []): array
    {
        $stdout = fopen('php://memory', 'wb+');
        $stderr = fopen('php://memory', 'wb+');
        self::assertIsResource($stdout);
        self::assertIsResource($stderr);

        try {
            $exitCode = $cli->run(['bin/phrame', 'site:install', ...$extraArgs, '--json'], $stdout, $stderr);
            self::assertSame(ExitCode::Ok, $exitCode);
            rewind($stdout);
            $raw = stream_get_contents($stdout);
            self::assertIsString($raw);
            $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
            self::assertIsArray($decoded);

            $result = [];
            foreach ($decoded as $key => $value) {
                $result[(string) $key] = $value;
            }

            return $result;
        } finally {
            fclose($stdout);
            fclose($stderr);
        }
    }

    private static function submitAdminLogin(
        HttpKernel $httpKernel,
        string $username,
        string $password,
        string $uri = 'http://127.0.0.1:8080/admin/login',
    ): ResponseInterface {
        $formResponse = $httpKernel->handle(new ServerRequest('GET', $uri));
        self::assertSame(200, $formResponse->getStatusCode());

        $csrfCookie = self::extractCookie($formResponse, CsrfMiddleware::DEFAULT_COOKIE_NAME);
        $csrfToken = self::extractCsrfToken((string) $formResponse->getBody());
        self::assertNotSame('', $csrfCookie);
        self::assertSame($csrfCookie, $csrfToken);

        return $httpKernel->handle(
            (new ServerRequest('POST', $uri))
                ->withHeader('Content-Type', 'application/x-www-form-urlencoded')
                ->withCookieParams([CsrfMiddleware::DEFAULT_COOKIE_NAME => $csrfCookie])
                ->withParsedBody([
                    'username' => $username,
                    'password' => $password,
                    CsrfMiddleware::CSRF_FIELD => $csrfToken,
                ]),
        );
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

    private static function findSetCookieHeader(ResponseInterface $response, string $cookieName): string
    {
        $prefix = $cookieName . '=';

        foreach ($response->getHeader('Set-Cookie') as $header) {
            if (str_starts_with($header, $prefix)) {
                return $header;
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
