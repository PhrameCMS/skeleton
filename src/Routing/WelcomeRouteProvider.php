<?php

declare(strict_types=1);

namespace App\Routing;

use App\Http\WelcomeController;
use PhrameCms\Routing\Contract\RouteProviderInterface;
use PhrameCms\Routing\Route;
use PhrameCms\Routing\RouteCollection;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Registers the starter GET / welcome/discovery route at low container tag priority
 * so any custom module registering GET / at default priority overrides it with zero collision.
 */
final readonly class WelcomeRouteProvider implements RouteProviderInterface
{
    public const string ROUTE_NAME = 'app.root.welcome';
    public const int ROUTE_PROVIDER_PRIORITY = -1000;

    public function __construct(
        private WelcomeController $controller,
    ) {}

    public function registerRoutes(RouteCollection $routes): void
    {
        $routes->add(new Route(
            name: self::ROUTE_NAME,
            methods: ['GET'],
            path: '/',
            handler: fn(ServerRequestInterface $request): ResponseInterface => $this->controller->show($request),
            meta: ['public' => true],
        ));
    }
}
