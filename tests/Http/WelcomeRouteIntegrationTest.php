<?php

declare(strict_types=1);

namespace App\Tests\Http;

use App\AppBootstrap;
use App\AppConfig;
use App\AppModule;
use App\Routing\WelcomeRouteProvider;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\ServerRequest;
use PhrameCms\Cli\CliModule;
use PhrameCms\Core\Contract\ContainerBuilderInterface;
use PhrameCms\Core\Contract\ModuleInterface;
use PhrameCms\Core\Kernel;
use PhrameCms\Database\DatabaseModule;
use PhrameCms\Logging\Config\LoggingConfig;
use PhrameCms\Logging\Config\LogSink;
use PhrameCms\Routing\Contract\RouteProviderInterface;
use PhrameCms\Routing\HttpKernel;
use PhrameCms\Routing\Route;
use PhrameCms\Routing\RouteCollection;
use PhrameCms\Routing\RoutingModule;
use PhrameCms\User\UserModule;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

final class WelcomeRouteIntegrationTest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/phrame-skeleton-welcome-' . bin2hex(random_bytes(8));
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

    /**
     * @param list<ModuleInterface> $extraModules
     */
    private function bootHttpKernel(array $extraModules = []): HttpKernel
    {
        $kernel = AppBootstrap::boot(
            new AppConfig(
                projectRoot: $this->tempDir,
                dsn: 'memory://',
                configSyncDir: $this->tempDir . '/config/sync',
                debug: false,
                discoverComposerModules: false,
                logging: new LoggingConfig(sinks: [LogSink::Null], registerErrorHandlers: false),
            ),
            $extraModules,
        );

        $httpKernel = $kernel->container()->get(HttpKernel::class);
        self::assertInstanceOf(HttpKernel::class, $httpKernel);

        return $httpKernel;
    }

    public function testRootRouteServesNegotiatedHtmlAndJsonDiscoveryOnFreshBoot(): void
    {
        $httpKernel = $this->bootHttpKernel();

        // 1. Browser Accept header -> 200 HTML
        $htmlResponse = $httpKernel->handle(new ServerRequest(
            'GET',
            '/',
            ['Accept' => 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8'],
        ));
        $htmlBody = (string) $htmlResponse->getBody();

        self::assertSame(200, $htmlResponse->getStatusCode());
        self::assertSame('text/html; charset=utf-8', $htmlResponse->getHeaderLine('Content-Type'));
        self::assertSame('nosniff', $htmlResponse->getHeaderLine('X-Content-Type-Options'));
        self::assertSame('no-referrer', $htmlResponse->getHeaderLine('Referrer-Policy'));
        self::assertSame('Accept', $htmlResponse->getHeaderLine('Vary'));
        self::assertStringContainsString('/admin', $htmlBody);
        self::assertStringContainsString('/api/v1/openapi.json', $htmlBody);
        self::assertStringContainsString('/mcp', $htmlBody);
        self::assertStringContainsString('./bin/phrame site:install', $htmlBody);
        self::assertStringNotContainsString($this->tempDir, $htmlBody);
        self::assertStringNotContainsString('memory://', $htmlBody);
        self::assertStringNotContainsString(PHP_VERSION, $htmlBody);

        // 2. Accept: application/json -> 200 JSON discovery payload
        $jsonResponse = $httpKernel->handle(new ServerRequest('GET', '/', ['Accept' => 'application/json']));
        self::assertSame(200, $jsonResponse->getStatusCode());
        self::assertSame('application/json', $jsonResponse->getHeaderLine('Content-Type'));
        $payload = json_decode((string) $jsonResponse->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame([
            'name' => 'PhrameCMS',
            'status' => 'ok',
            'links' => [
                'admin' => '/admin',
                'openapi' => '/api/v1/openapi.json',
                'mcp' => '/mcp',
            ],
        ], $payload);

        // 3. Missing Accept header -> 200 JSON
        $noAcceptResponse = $httpKernel->handle(new ServerRequest('GET', '/'));
        self::assertSame(200, $noAcceptResponse->getStatusCode());
        self::assertSame('application/json', $noAcceptResponse->getHeaderLine('Content-Type'));
        self::assertSame($payload, json_decode((string) $noAcceptResponse->getBody(), true, 512, JSON_THROW_ON_ERROR));

        // 4. Accept: */* -> 200 JSON
        $wildcardResponse = $httpKernel->handle(new ServerRequest('GET', '/', ['Accept' => '*/*']));
        self::assertSame(200, $wildcardResponse->getStatusCode());
        self::assertSame('application/json', $wildcardResponse->getHeaderLine('Content-Type'));
        self::assertSame($payload, json_decode((string) $wildcardResponse->getBody(), true, 512, JSON_THROW_ON_ERROR));

        // 5. Accept q-values: application/json;q=0.9, text/html;q=0.5 -> 200 JSON
        $qValueResponse = $httpKernel->handle(new ServerRequest(
            'GET',
            '/',
            ['Accept' => 'application/json;q=0.9, text/html;q=0.5'],
        ));
        self::assertSame(200, $qValueResponse->getStatusCode());
        self::assertSame('application/json', $qValueResponse->getHeaderLine('Content-Type'));
        self::assertSame($payload, json_decode((string) $qValueResponse->getBody(), true, 512, JSON_THROW_ON_ERROR));
    }

    public function testHeadMethodNotAllowedAndInvalidBearerBehaviorOnRootRoute(): void
    {
        $httpKernel = $this->bootHttpKernel();

        // HEAD / -> 200 OK with empty body
        $headJson = $httpKernel->handle(new ServerRequest('HEAD', '/'));
        self::assertSame(200, $headJson->getStatusCode());
        self::assertSame('application/json', $headJson->getHeaderLine('Content-Type'));
        self::assertSame('', (string) $headJson->getBody());

        $headHtml = $httpKernel->handle(new ServerRequest('HEAD', '/', ['Accept' => 'text/html']));
        self::assertSame(200, $headHtml->getStatusCode());
        self::assertSame('text/html; charset=utf-8', $headHtml->getHeaderLine('Content-Type'));
        self::assertSame('', (string) $headHtml->getBody());

        // POST / -> 405 Method Not Allowed
        $postResponse = $httpKernel->handle(new ServerRequest('POST', '/'));
        self::assertSame(405, $postResponse->getStatusCode());
        self::assertStringContainsString('GET', $postResponse->getHeaderLine('Allow'));

        // Invalid Bearer header on public GET / -> 401 Unauthorized
        $invalidBearerResponse = $httpKernel->handle(new ServerRequest(
            'GET',
            '/',
            ['Authorization' => 'Bearer invalid-token-value'],
        ));
        self::assertSame(401, $invalidBearerResponse->getStatusCode());

        // Malformed Bearer header on public GET / -> 401 Unauthorized
        $malformedBearerResponse = $httpKernel->handle(new ServerRequest(
            'GET',
            '/',
            ['Authorization' => 'Bearer'],
        ));
        self::assertSame(401, $malformedBearerResponse->getStatusCode());
    }

    public function testCustomModuleRootRouteOverridesWelcomeRouteWithZeroCollision(): void
    {
        $customModule = new class implements ModuleInterface {
            public function name(): string
            {
                return 'app.custom_home';
            }

            /** @return list<string> */
            public function dependencies(): array
            {
                return [RoutingModule::NAME];
            }

            public function register(ContainerBuilderInterface $builder): void
            {
                $builder->singleton(
                    'app.custom_home.routes',
                    static fn(): RouteProviderInterface => new class implements RouteProviderInterface {
                        public function registerRoutes(RouteCollection $routes): void
                        {
                            $routes->add(new Route(
                                name: 'app.custom_home.index',
                                methods: ['GET'],
                                path: '/',
                                handler: static function (): ResponseInterface {
                                    $factory = new Psr17Factory();

                                    return $factory->createResponse(200)
                                        ->withHeader('Content-Type', 'text/plain; charset=utf-8')
                                        ->withBody($factory->createStream('Custom Homepage'));
                                },
                                meta: ['public' => true],
                            ));
                        }
                    },
                    [RouteProviderInterface::SERVICE_TAG],
                );
            }

            public function boot(ContainerInterface $container): void {}
        };

        $kernel = AppBootstrap::boot(
            new AppConfig(
                projectRoot: $this->tempDir,
                dsn: 'memory://',
                configSyncDir: $this->tempDir . '/config/sync',
                debug: false,
                discoverComposerModules: false,
                logging: new LoggingConfig(sinks: [LogSink::Null], registerErrorHandlers: false),
            ),
            [$customModule],
        );

        $routes = $kernel->container()->get(RouteCollection::class);
        self::assertInstanceOf(RouteCollection::class, $routes);
        self::assertTrue($routes->has('app.custom_home.index'));
        self::assertTrue($routes->has(WelcomeRouteProvider::ROUTE_NAME));

        $httpKernel = $kernel->container()->get(HttpKernel::class);
        self::assertInstanceOf(HttpKernel::class, $httpKernel);

        $htmlResponse = $httpKernel->handle(new ServerRequest('GET', '/', ['Accept' => 'text/html']));
        self::assertSame(200, $htmlResponse->getStatusCode());
        self::assertSame('text/plain; charset=utf-8', $htmlResponse->getHeaderLine('Content-Type'));
        self::assertSame('Custom Homepage', (string) $htmlResponse->getBody());

        $jsonResponse = $httpKernel->handle(new ServerRequest('GET', '/', ['Accept' => 'application/json']));
        self::assertSame(200, $jsonResponse->getStatusCode());
        self::assertSame('Custom Homepage', (string) $jsonResponse->getBody());
    }

    public function testConfigModulesFileCanOverrideRootRouteCleanly(): void
    {
        mkdir($this->tempDir . '/config', 0o775, true);
        file_put_contents(
            $this->tempDir . '/config/modules.php',
            <<<'PHP'
                <?php

                declare(strict_types=1);

                use Nyholm\Psr7\Factory\Psr17Factory;
                use PhrameCms\Core\Contract\ContainerBuilderInterface;
                use PhrameCms\Core\Contract\ModuleInterface;
                use PhrameCms\Routing\Contract\RouteProviderInterface;
                use PhrameCms\Routing\Route;
                use PhrameCms\Routing\RouteCollection;
                use PhrameCms\Routing\RoutingModule;
                use Psr\Container\ContainerInterface;
                use Psr\Http\Message\ResponseInterface;

                return [
                    new class implements ModuleInterface {
                        public function name(): string
                        {
                            return 'app.config_custom_home';
                        }

                        /** @return list<string> */
                        public function dependencies(): array
                        {
                            return [RoutingModule::NAME];
                        }

                        public function register(ContainerBuilderInterface $builder): void
                        {
                            $builder->singleton(
                                'app.config_custom_home.routes',
                                static fn(): RouteProviderInterface => new class implements RouteProviderInterface {
                                    public function registerRoutes(RouteCollection $routes): void
                                    {
                                        $routes->add(new Route(
                                            name: 'app.config_custom_home.index',
                                            methods: ['GET'],
                                            path: '/',
                                            handler: static function (): ResponseInterface {
                                                $factory = new Psr17Factory();

                                                return $factory->createResponse(200)
                                                    ->withHeader('Content-Type', 'text/plain; charset=utf-8')
                                                    ->withBody($factory->createStream('From config/modules.php'));
                                            },
                                            meta: ['public' => true],
                                        ));
                                    }
                                },
                                [RouteProviderInterface::SERVICE_TAG],
                            );
                        }

                        public function boot(ContainerInterface $container): void {}
                    },
                ];
                PHP,
        );

        $httpKernel = $this->bootHttpKernel();

        $response = $httpKernel->handle(new ServerRequest('GET', '/', ['Accept' => 'text/html']));
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('From config/modules.php', (string) $response->getBody());
    }

    public function testMinimalKernelWithoutOptionalWebSurfacesExcludesUnmountedLinks(): void
    {
        $kernel = new Kernel([
            new DatabaseModule('memory://'),
            new RoutingModule(debug: false),
            new UserModule(),
            new CliModule(),
            new AppModule(),
        ]);
        $kernel->boot();

        $httpKernel = $kernel->container()->get(HttpKernel::class);
        self::assertInstanceOf(HttpKernel::class, $httpKernel);

        $jsonResponse = $httpKernel->handle(new ServerRequest('GET', '/'));
        self::assertSame(200, $jsonResponse->getStatusCode());
        self::assertSame('{"name":"PhrameCMS","status":"ok","links":{}}', (string) $jsonResponse->getBody());

        $htmlResponse = $httpKernel->handle(new ServerRequest('GET', '/', ['Accept' => 'text/html']));
        $htmlBody = (string) $htmlResponse->getBody();
        self::assertSame(200, $htmlResponse->getStatusCode());
        self::assertStringNotContainsString('/admin', $htmlBody);
        self::assertStringNotContainsString('/api/v1/openapi.json', $htmlBody);
        self::assertStringNotContainsString('/mcp', $htmlBody);
    }
}
