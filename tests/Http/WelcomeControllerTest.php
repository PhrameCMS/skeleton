<?php

declare(strict_types=1);

namespace App\Tests\Http;

use App\Http\WelcomeController;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class WelcomeControllerTest extends TestCase
{
    private function createController(
        bool $hasAdmin = true,
        bool $hasApi = true,
        bool $hasMcp = true,
    ): WelcomeController {
        $factory = new Psr17Factory();

        return new WelcomeController(
            responseFactory: $factory,
            streamFactory: $factory,
            hasAdmin: $hasAdmin,
            hasApi: $hasApi,
            hasMcp: $hasMcp,
        );
    }

    public function testBrowserAcceptHeaderReturnsSelfContainedHtmlWelcomePage(): void
    {
        $controller = $this->createController();
        $request = new ServerRequest(
            'GET',
            '/',
            ['Accept' => 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8'],
        );

        $response = $controller->show($request);
        $body = (string) $response->getBody();

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('text/html; charset=utf-8', $response->getHeaderLine('Content-Type'));
        self::assertSame('Accept', $response->getHeaderLine('Vary'));
        self::assertSame('nosniff', $response->getHeaderLine('X-Content-Type-Options'));
        self::assertSame('no-referrer', $response->getHeaderLine('Referrer-Policy'));

        self::assertStringStartsWith('<!DOCTYPE html>', $body);
        self::assertStringContainsString('<title>PhrameCMS</title>', $body);
        self::assertStringContainsString('href="/admin"', $body);
        self::assertStringContainsString('href="/api/v1/openapi.json"', $body);
        self::assertStringContainsString('/mcp', $body);
        self::assertStringContainsString('./bin/phrame site:install', $body);
        self::assertStringContainsString('RouteProviderInterface', $body);

        // Zero external URLs, zero scripts, zero internal runtime metadata
        self::assertStringNotContainsString('http://', $body);
        self::assertStringNotContainsString('https://', $body);
        self::assertStringNotContainsString('<script', strtolower($body));
        self::assertStringNotContainsString(PHP_VERSION, $body);
    }

    public function testJsonAcceptHeaderReturnsDiscoveryPayload(): void
    {
        $controller = $this->createController();
        $request = new ServerRequest('GET', '/', ['Accept' => 'application/json']);

        $response = $controller->show($request);
        $rawBody = (string) $response->getBody();

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('application/json', $response->getHeaderLine('Content-Type'));
        self::assertSame('Accept', $response->getHeaderLine('Vary'));
        self::assertSame('nosniff', $response->getHeaderLine('X-Content-Type-Options'));
        self::assertSame('no-referrer', $response->getHeaderLine('Referrer-Policy'));
        self::assertSame(
            '{"name":"PhrameCMS","status":"ok","links":{"admin":"/admin","openapi":"/api/v1/openapi.json","mcp":"/mcp"}}',
            $rawBody,
        );
    }

    #[DataProvider('acceptNegotiationProvider')]
    public function testAcceptHeaderNegotiation(?string $acceptHeader, string $expectedContentType): void
    {
        $controller = $this->createController();
        $headers = $acceptHeader === null ? [] : ['Accept' => $acceptHeader];
        $request = new ServerRequest('GET', '/', $headers);

        $response = $controller->show($request);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame($expectedContentType, $response->getHeaderLine('Content-Type'));
    }

    /**
     * @return iterable<string, array{0: ?string, 1: string}>
     */
    public static function acceptNegotiationProvider(): iterable
    {
        yield 'missing accept header defaults to json' => [null, 'application/json'];
        yield 'empty accept header defaults to json' => ['', 'application/json'];
        yield 'whitespace accept header defaults to json' => ['   ', 'application/json'];
        yield 'wildcard accept defaults to json' => ['*/*', 'application/json'];
        yield 'text wildcard is not explicit html' => ['text/*', 'application/json'];
        yield 'explicit json' => ['application/json', 'application/json'];
        yield 'explicit text/html' => ['text/html', 'text/html; charset=utf-8'];
        yield 'explicit xhtml' => ['application/xhtml+xml', 'text/html; charset=utf-8'];
        yield 'standard browser accept' => [
            'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
            'text/html; charset=utf-8',
        ];
        yield 'higher json q-value wins over html' => [
            'application/json;q=0.9, text/html;q=0.5',
            'application/json',
        ];
        yield 'equal q-value prefers html' => [
            'text/html;q=0.8, application/json;q=0.8',
            'text/html; charset=utf-8',
        ];
        yield 'higher html q-value wins over json' => [
            'application/json;q=0.5, text/html;q=0.9',
            'text/html; charset=utf-8',
        ];
        yield 'html with q=0 is unacceptable' => [
            'text/html;q=0',
            'application/json',
        ];
        yield 'html with q=0.0 and json q=0 still returns json' => [
            'text/html;q=0.0, application/json;q=0',
            'application/json',
        ];
        yield 'wildcard higher than html prefers json' => [
            'text/html;q=0.5, */*;q=0.8',
            'application/json',
        ];
        yield 'application wildcard higher than html prefers json' => [
            'text/html;q=0.5, application/*;q=0.8',
            'application/json',
        ];
        yield 'explicit json q=0 overrides higher wildcard' => [
            'text/html;q=0.5, application/json;q=0, */*;q=0.8',
            'text/html; charset=utf-8',
        ];
        yield 'duplicate html ranges use highest quality' => [
            'text/html;q=0.4, text/html;q=0.9, application/json;q=0.7',
            'text/html; charset=utf-8',
        ];
        yield 'duplicate html ranges descending use highest quality' => [
            'text/html;q=0.9, text/html;q=0.4, application/json;q=0.7',
            'text/html; charset=utf-8',
        ];
        yield 'duplicate json ranges use highest quality' => [
            'application/json;q=0.4, application/json;q=0.9, text/html;q=0.7',
            'application/json',
        ];
        yield 'duplicate json ranges descending use highest quality' => [
            'application/json;q=0.9, application/json;q=0.4, text/html;q=0.7',
            'application/json',
        ];
        yield 'duplicate application wildcard ranges use highest quality' => [
            'application/*;q=0.4, application/*;q=0.9, text/html;q=0.7',
            'application/json',
        ];
        yield 'duplicate application wildcard ranges descending use highest quality' => [
            'application/*;q=0.9, application/*;q=0.4, text/html;q=0.7',
            'application/json',
        ];
        yield 'duplicate any wildcard ranges use highest quality' => [
            '*/*;q=0.4, */*;q=0.9, text/html;q=0.7',
            'application/json',
        ];
        yield 'duplicate any wildcard ranges descending use highest quality' => [
            '*/*;q=0.9, */*;q=0.4, text/html;q=0.7',
            'application/json',
        ];
        yield 'exact json overrides higher application wildcard' => [
            'text/html;q=0.5, application/json;q=0.2, application/*;q=0.9',
            'text/html; charset=utf-8',
        ];
        yield 'application wildcard overrides higher any wildcard' => [
            'text/html;q=0.5, application/*;q=0.2, */*;q=0.9',
            'text/html; charset=utf-8',
        ];
        yield 'extra media parameters before q-value' => [
            'text/html; level=1; q=0.8, application/json; q=0.5',
            'text/html; charset=utf-8',
        ];
        yield 'case-insensitive media type and three-digit q-value' => [
            'TEXT/HTML; Q=1.000, Application/JSON; Q=0.5',
            'text/html; charset=utf-8',
        ];
        yield 'invalid q-value ignores html entry' => [
            'text/html;q=invalid, application/json;q=0.5',
            'application/json',
        ];
        yield 'out-of-range q-value ignores html entry' => [
            'text/html;q=1.5',
            'application/json',
        ];
        yield 'prefixed invalid q-value ignores html entry' => [
            'text/html;q=20.5',
            'application/json',
        ];
        yield 'suffixed invalid q-value ignores html entry' => [
            'text/html;q=0.5x',
            'application/json',
        ];
        yield 'four-digit decimal q-value ignores html entry' => [
            'text/html;q=0.5000',
            'application/json',
        ];
        yield 'over-one three-digit q-value ignores html entry' => [
            'text/html;q=1.0001',
            'application/json',
        ];
        yield 'empty segments and bare parameters are skipped cleanly' => [
            ' , ;q=0.5, text/html;foo;q=0.8',
            'text/html; charset=utf-8',
        ];
    }

    public function testMountedSurfaceFlagsFilterJsonLinksAndHtmlSurfaces(): void
    {
        $adminOnly = $this->createController(hasAdmin: true, hasApi: false, hasMcp: false);
        self::assertSame(
            '{"name":"PhrameCMS","status":"ok","links":{"admin":"/admin"}}',
            (string) $adminOnly->show(new ServerRequest('GET', '/'))->getBody(),
        );
        $adminHtml = (string) $adminOnly->show(new ServerRequest('GET', '/', ['Accept' => 'text/html']))->getBody();
        self::assertStringContainsString('href="/admin"', $adminHtml);
        self::assertStringNotContainsString('/api/v1/openapi.json', $adminHtml);
        self::assertStringNotContainsString('/mcp', $adminHtml);

        $apiOnly = $this->createController(hasAdmin: false, hasApi: true, hasMcp: false);
        self::assertSame(
            '{"name":"PhrameCMS","status":"ok","links":{"openapi":"/api/v1/openapi.json"}}',
            (string) $apiOnly->show(new ServerRequest('GET', '/'))->getBody(),
        );
        $apiHtml = (string) $apiOnly->show(new ServerRequest('GET', '/', ['Accept' => 'text/html']))->getBody();
        self::assertStringNotContainsString('/admin', $apiHtml);
        self::assertStringContainsString('href="/api/v1/openapi.json"', $apiHtml);
        self::assertStringNotContainsString('/mcp', $apiHtml);

        $mcpOnly = $this->createController(hasAdmin: false, hasApi: false, hasMcp: true);
        self::assertSame(
            '{"name":"PhrameCMS","status":"ok","links":{"mcp":"/mcp"}}',
            (string) $mcpOnly->show(new ServerRequest('GET', '/'))->getBody(),
        );
        $mcpHtml = (string) $mcpOnly->show(new ServerRequest('GET', '/', ['Accept' => 'text/html']))->getBody();
        self::assertStringNotContainsString('/admin', $mcpHtml);
        self::assertStringNotContainsString('/api/v1/openapi.json', $mcpHtml);
        self::assertStringContainsString('/mcp', $mcpHtml);

        $none = $this->createController(hasAdmin: false, hasApi: false, hasMcp: false);
        self::assertSame(
            '{"name":"PhrameCMS","status":"ok","links":{}}',
            (string) $none->show(new ServerRequest('GET', '/'))->getBody(),
        );
        $noneHtml = (string) $none->show(new ServerRequest('GET', '/', ['Accept' => 'text/html']))->getBody();
        self::assertStringContainsString('No optional web surfaces are currently mounted.', $noneHtml);
        self::assertStringNotContainsString('/admin', $noneHtml);
        self::assertStringNotContainsString('/api/v1/openapi.json', $noneHtml);
        self::assertStringNotContainsString('/mcp', $noneHtml);
    }

    public function testHeadRequestsReturnHeadersWithEmptyBody(): void
    {
        $controller = $this->createController();

        $htmlHead = $controller->show(new ServerRequest('HEAD', '/', ['Accept' => 'text/html']));
        self::assertSame(200, $htmlHead->getStatusCode());
        self::assertSame('text/html; charset=utf-8', $htmlHead->getHeaderLine('Content-Type'));
        self::assertSame('Accept', $htmlHead->getHeaderLine('Vary'));
        self::assertSame('nosniff', $htmlHead->getHeaderLine('X-Content-Type-Options'));
        self::assertSame('no-referrer', $htmlHead->getHeaderLine('Referrer-Policy'));
        self::assertSame('', (string) $htmlHead->getBody());

        $jsonHead = $controller->show(new ServerRequest('HEAD', '/', ['Accept' => 'application/json']));
        self::assertSame(200, $jsonHead->getStatusCode());
        self::assertSame('application/json', $jsonHead->getHeaderLine('Content-Type'));
        self::assertSame('Accept', $jsonHead->getHeaderLine('Vary'));
        self::assertSame('nosniff', $jsonHead->getHeaderLine('X-Content-Type-Options'));
        self::assertSame('no-referrer', $jsonHead->getHeaderLine('Referrer-Policy'));
        self::assertSame('', (string) $jsonHead->getBody());
    }
}
