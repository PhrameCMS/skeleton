<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\FixtureMod;

use PhrameCms\Admin\AdminModule;
use PhrameCms\Routing\Contract\RouteProviderInterface;
use PhrameCms\Routing\Route;
use PhrameCms\Routing\RouteCollection;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final readonly class FixtureRouteProvider implements RouteProviderInterface
{
    public const string PUBLIC_PATH = '/custom/fixture-mod/public';
    public const string ADMIN_PATH = '/admin/fixture-mod';

    public function __construct(
        private FixtureController $controller,
    ) {}

    public function registerRoutes(RouteCollection $routes): void
    {
        $routes->add(new Route(
            name: 'fixture_mod.public',
            methods: ['GET'],
            path: self::PUBLIC_PATH,
            handler: fn(ServerRequestInterface $request): ResponseInterface => $this->controller->publicStatus($request),
            meta: ['public' => true],
        ));

        $routes->add(new Route(
            name: 'fixture_mod.admin_page',
            methods: ['GET'],
            path: self::ADMIN_PATH,
            handler: fn(ServerRequestInterface $request): ResponseInterface => $this->controller->adminPage($request),
            middlewares: [AdminModule::SESSION_AUTH_MIDDLEWARE_SERVICE],
            meta: ['auth' => 'session'],
        ));
    }
}
