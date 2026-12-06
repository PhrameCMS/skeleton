<?php

declare(strict_types=1);

use App\AppBootstrap;
use App\AppConfig;
use App\EnvLoader;
use App\Http\ResponseEmitter;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7Server\ServerRequestCreator;
use PhrameCms\Routing\HttpKernel;
use Psr\Http\Message\ServerRequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Message\UploadedFileFactoryInterface;
use Psr\Http\Message\UriFactoryInterface;

if (PHP_SAPI === 'cli-server') {
    $requestUri = $_SERVER['REQUEST_URI'] ?? '/';
    $requestPath = is_string($requestUri) ? parse_url($requestUri, PHP_URL_PATH) : null;

    if (is_string($requestPath) && $requestPath !== '/') {
        $decodedPath = rawurldecode($requestPath);
        if (!str_contains($decodedPath, "\0")) {
            $publicRoot = realpath(__DIR__);
            $candidate = realpath(__DIR__ . '/' . ltrim($decodedPath, '/'));

            if (
                $publicRoot !== false
                && $candidate !== false
                && str_starts_with($candidate, $publicRoot . DIRECTORY_SEPARATOR)
                && is_file($candidate)
                && !str_ends_with(strtolower($candidate), '.php')
            ) {
                return false;
            }
        }
    }
}

require dirname(__DIR__) . '/vendor/autoload.php';

(static function (): void {
    $projectRoot = dirname(__DIR__);
    $env = EnvLoader::load($projectRoot . '/.env');
    EnvLoader::populate($env);
    $config = AppConfig::fromEnvironment($projectRoot, $env);
    $kernel = AppBootstrap::boot($config);
    $container = $kernel->container();

    $serverRequestFactory = $container->get(ServerRequestFactoryInterface::class);
    $uriFactory = $container->get(UriFactoryInterface::class);
    $streamFactory = $container->get(StreamFactoryInterface::class);
    $uploadedFileFactory = $container->has(UploadedFileFactoryInterface::class)
        ? $container->get(UploadedFileFactoryInterface::class)
        : ($serverRequestFactory instanceof UploadedFileFactoryInterface ? $serverRequestFactory : new Psr17Factory());
    $httpKernel = $container->get(HttpKernel::class);

    if (
        !$serverRequestFactory instanceof ServerRequestFactoryInterface
        || !$uriFactory instanceof UriFactoryInterface
        || !$streamFactory instanceof StreamFactoryInterface
        || !$uploadedFileFactory instanceof UploadedFileFactoryInterface
        || !$httpKernel instanceof HttpKernel
    ) {
        throw new RuntimeException('HTTP SAPI entrypoint could not resolve required PSR-17 factories or HttpKernel.');
    }

    $creator = new ServerRequestCreator(
        serverRequestFactory: $serverRequestFactory,
        uriFactory: $uriFactory,
        uploadedFileFactory: $uploadedFileFactory,
        streamFactory: $streamFactory,
    );

    $response = $httpKernel->handle($creator->fromGlobals());

    (new ResponseEmitter())->emit($response);
})();
