<?php

declare(strict_types=1);

namespace App\Http;

/**
 * Static file eligibility guard for PHP's built-in `cli-server` router.
 *
 * Mirrors Nginx static-serving rules: allows real non-PHP files inside `$publicDir`,
 * while rejecting path traversal, null bytes, leading `//` paths, and dot-prefixed
 * path segments except root-level `/.well-known/...`.
 */
final class CliServerStaticGuard
{
    public static function shouldServeStaticFile(string $publicDir, mixed $requestUri): bool
    {
        if (!is_string($requestUri) || $requestUri === '' || str_starts_with($requestUri, '//')) {
            return false;
        }

        $requestPath = parse_url($requestUri, PHP_URL_PATH);
        if (!is_string($requestPath) || $requestPath === '/' || str_starts_with($requestPath, '//')) {
            return false;
        }

        $decodedPath = rawurldecode($requestPath);
        if (str_contains($decodedPath, "\0") || str_starts_with($decodedPath, '//')) {
            return false;
        }

        $publicRoot = realpath($publicDir);
        if ($publicRoot === false) {
            return false;
        }

        $candidate = realpath($publicRoot . DIRECTORY_SEPARATOR . ltrim($decodedPath, '/'));
        if (
            $candidate === false
            || !str_starts_with($candidate, $publicRoot . DIRECTORY_SEPARATOR)
            || !is_file($candidate)
            || str_ends_with(strtolower($candidate), '.php')
        ) {
            return false;
        }

        $relativePath = substr($candidate, strlen($publicRoot) + 1);
        $segments = explode(DIRECTORY_SEPARATOR, $relativePath);
        foreach ($segments as $index => $segment) {
            if (str_starts_with($segment, '.') && !($index === 0 && $segment === '.well-known')) {
                return false;
            }
        }

        return true;
    }
}
