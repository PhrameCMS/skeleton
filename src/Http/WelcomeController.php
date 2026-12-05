<?php

declare(strict_types=1);

namespace App\Http;

use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamFactoryInterface;
use stdClass;

/**
 * Serves a content-negotiated welcome/discovery response on GET / (and HEAD /)
 * when no custom application module registers a higher-priority root route.
 */
final readonly class WelcomeController
{
    public const string ADMIN_PATH = '/admin';
    public const string OPENAPI_PATH = '/api/v1/openapi.json';
    public const string MCP_PATH = '/mcp';

    public function __construct(
        private ResponseFactoryInterface $responseFactory,
        private StreamFactoryInterface $streamFactory,
        private bool $hasAdmin = true,
        private bool $hasApi = true,
        private bool $hasMcp = true,
    ) {}

    public function show(ServerRequestInterface $request): ResponseInterface
    {
        $isHead = strtoupper($request->getMethod()) === 'HEAD';

        if (self::prefersHtml($request)) {
            $body = $isHead ? '' : $this->renderHtml();

            return $this->responseFactory->createResponse(200)
                ->withHeader('Content-Type', 'text/html; charset=utf-8')
                ->withHeader('Vary', 'Accept')
                ->withHeader('X-Content-Type-Options', 'nosniff')
                ->withHeader('Referrer-Policy', 'no-referrer')
                ->withBody($this->streamFactory->createStream($body));
        }

        $body = $isHead ? '' : $this->renderJson();

        return $this->responseFactory->createResponse(200)
            ->withHeader('Content-Type', 'application/json')
            ->withHeader('Vary', 'Accept')
            ->withHeader('X-Content-Type-Options', 'nosniff')
            ->withHeader('Referrer-Policy', 'no-referrer')
            ->withBody($this->streamFactory->createStream($body));
    }

    private function renderJson(): string
    {
        $links = $this->links();
        $payload = [
            'name' => 'PhrameCMS',
            'status' => 'ok',
            'links' => $links === [] ? new stdClass() : $links,
        ];

        return json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }

    private function renderHtml(): string
    {
        $items = [];

        if ($this->hasAdmin) {
            $items[] = '<li><a href="' . self::ADMIN_PATH . '">Admin UI</a> (<code>' . self::ADMIN_PATH . '</code>)</li>';
        }

        if ($this->hasApi) {
            $items[] = '<li><a href="' . self::OPENAPI_PATH . '">OpenAPI 3.1 Specification</a> (<code>' . self::OPENAPI_PATH . '</code>)</li>';
        }

        if ($this->hasMcp) {
            $items[] = '<li>Streamable HTTP MCP endpoint: <code>' . self::MCP_PATH . '</code></li>';
        }

        $surfacesMarkup = $items === []
            ? '<p>No optional web surfaces are currently mounted.</p>'
            : "<ul>\n" . implode("\n", $items) . "\n</ul>";

        return <<<HTML
            <!DOCTYPE html>
            <html lang="en">
            <head>
            <meta charset="utf-8">
            <meta name="viewport" content="width=device-width, initial-scale=1">
            <title>PhrameCMS</title>
            <link rel="icon" type="image/svg+xml" href="/favicon.svg">
            <style>
            body{font-family:system-ui,-apple-system,sans-serif;max-width:42rem;margin:3rem auto;padding:0 1.25rem;line-height:1.6;color:#111827;background:#ffffff}
            h1{font-size:1.75rem;margin-bottom:.25rem}
            .status{color:#15803d;font-weight:600;margin-top:0}
            ul{padding-left:1.25rem}
            li{margin:.4rem 0}
            code{background:#f3f4f6;padding:.15rem .35rem;border-radius:4px;font-size:.9em}
            a{color:#1d4ed8}
            .hint{margin-top:1.5rem;padding:1rem;background:#f9fafb;border:1px solid #e5e7eb;border-radius:6px}
            </style>
            </head>
            <body>
            <main>
            <h1>PhrameCMS</h1>
            <p class="status">Status: OK</p>
            <h2>Active Surfaces</h2>
            {$surfacesMarkup}
            <section class="hint">
            <h2>Quickstart</h2>
            <p>Initialize the database and admin account with <code>./bin/phrame site:install</code>.</p>
            <p>Override <code>GET /</code> by registering a route via <code>RouteProviderInterface</code> in a custom module (<code>config/modules.php</code>).</p>
            </section>
            </main>
            </body>
            </html>
            HTML;
    }

    /**
     * @return array<string, string>
     */
    private function links(): array
    {
        $links = [];

        if ($this->hasAdmin) {
            $links['admin'] = self::ADMIN_PATH;
        }

        if ($this->hasApi) {
            $links['openapi'] = self::OPENAPI_PATH;
        }

        if ($this->hasMcp) {
            $links['mcp'] = self::MCP_PATH;
        }

        return $links;
    }

    private static function prefersHtml(ServerRequestInterface $request): bool
    {
        $accept = trim($request->getHeaderLine('Accept'));
        if ($accept === '') {
            return false;
        }

        $htmlQuality = null;
        $exactJsonQuality = null;
        $applicationWildcardQuality = null;
        $anyWildcardQuality = null;

        foreach (explode(',', $accept) as $rawRange) {
            $parsed = self::parseMediaRange($rawRange);
            if ($parsed === null) {
                continue;
            }

            $mediaType = $parsed['type'];
            $quality = $parsed['quality'];

            if ($mediaType === 'text/html' || $mediaType === 'application/xhtml+xml') {
                $htmlQuality = $htmlQuality === null ? $quality : max($htmlQuality, $quality);
            } elseif ($mediaType === 'application/json') {
                $exactJsonQuality = $exactJsonQuality === null ? $quality : max($exactJsonQuality, $quality);
            } elseif ($mediaType === 'application/*') {
                $applicationWildcardQuality = $applicationWildcardQuality === null ? $quality : max($applicationWildcardQuality, $quality);
            } elseif ($mediaType === '*/*') {
                $anyWildcardQuality = $anyWildcardQuality === null ? $quality : max($anyWildcardQuality, $quality);
            }
        }

        if ($htmlQuality === null || $htmlQuality <= 0.0) {
            return false;
        }

        $jsonQuality = $exactJsonQuality ?? $applicationWildcardQuality ?? $anyWildcardQuality ?? 0.0;

        return $htmlQuality >= $jsonQuality;
    }

    /**
     * @return array{type: string, quality: float}|null
     */
    private static function parseMediaRange(string $rawRange): ?array
    {
        $trimmed = trim($rawRange);
        if ($trimmed === '') {
            return null;
        }

        $parts = explode(';', $trimmed);
        $mediaType = strtolower(trim($parts[0]));
        if ($mediaType === '') {
            return null;
        }

        $quality = 1.0;
        $partCount = count($parts);
        for ($i = 1; $i < $partCount; ++$i) {
            $parameter = trim($parts[$i]);
            if ($parameter === '' || !str_contains($parameter, '=')) {
                continue;
            }

            [$name, $value] = explode('=', $parameter, 2);
            if (strtolower(trim($name)) !== 'q') {
                continue;
            }

            $rawQuality = trim($value);
            if (preg_match('/^(?:0(?:\.[0-9]{1,3})?|1(?:\.0{1,3})?)$/', $rawQuality) !== 1) {
                return null;
            }

            $quality = (float) $rawQuality;
            break;
        }

        return [
            'type' => $mediaType,
            'quality' => $quality,
        ];
    }
}
