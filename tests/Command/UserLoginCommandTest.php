<?php

declare(strict_types=1);

namespace App\Tests\Command;

use App\AppBootstrap;
use App\AppConfig;
use App\Command\UserLoginCommand;
use App\Tests\Fixtures\TestSiteSeeder;
use DateTimeImmutable;
use DateTimeZone;
use Nyholm\Psr7\Factory\Psr17Factory;
use PhrameCms\Cli\CliApplication;
use PhrameCms\Cli\ExitCode;
use PhrameCms\Logging\Config\LoggingConfig;
use PhrameCms\Logging\Config\LogSink;
use PhrameCms\Routing\HttpKernel;
use PhrameCms\Routing\Middleware\CsrfMiddleware;
use PhrameCms\User\Contract\OneTimeLoginManagerInterface;
use PhrameCms\User\Contract\UserRepositoryInterface;
use PhrameCms\User\Http\SessionCookie;
use PhrameCms\User\Model\User;
use PhrameCms\User\Security\OneTimeLoginManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

final class UserLoginCommandTest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/phrame-skeleton-user-login-' . bin2hex(random_bytes(8));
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

    public function testDefaultAdminUserLoginGeneratesClickableUrlAndRedeemWorksEndToEndOverHttp(): void
    {
        $env = $this->bootInstalledSite(baseUrl: 'https://cms.local:8443/');

        [$exitCode, $stdout, $stderr] = $this->runCli($env['cli'], ['bin/phrame', 'user:login', '--json']);

        self::assertSame(ExitCode::Ok, $exitCode);
        self::assertSame('', $stderr);
        $payload = $this->decodeJson($stdout);

        self::assertTrue($payload['ok']);
        self::assertSame('admin', $payload['username']);
        self::assertIsString($payload['user_id']);
        self::assertIsString($payload['path']);
        self::assertIsString($payload['url']);
        self::assertIsString($payload['expires_at']);
        self::assertSame(900, $payload['ttl_seconds']);
        self::assertStringStartsWith('/admin/login/one-time/', $payload['path']);
        self::assertSame('https://cms.local:8443' . $payload['path'], $payload['url']);

        $token = substr($payload['path'], strlen('/admin/login/one-time/'));
        self::assertSame(64, strlen($token));

        // End-to-end HTTP verification against AdminModule's one-time login endpoints
        $psr17 = new Psr17Factory();
        $getResponse = $env['httpKernel']->handle(
            $psr17->createServerRequest('GET', $payload['url']),
        );
        self::assertSame(200, $getResponse->getStatusCode());
        self::assertSame('no-referrer', $getResponse->getHeaderLine('Referrer-Policy'));
        self::assertSame('no-store', $getResponse->getHeaderLine('Cache-Control'));
        $getBody = (string) $getResponse->getBody();
        self::assertStringContainsString('Log in as admin', $getBody);

        $csrfCookie = self::extractCookieValue($getResponse, CsrfMiddleware::DEFAULT_COOKIE_NAME);
        $csrfToken = self::extractCsrfToken($getBody);
        self::assertNotSame('', $csrfCookie);
        self::assertSame($csrfCookie, $csrfToken);

        $postResponse = $env['httpKernel']->handle(
            $psr17
                ->createServerRequest('POST', 'https://cms.local:8443/admin/login/one-time')
                ->withHeader('Content-Type', 'application/x-www-form-urlencoded')
                ->withCookieParams([CsrfMiddleware::DEFAULT_COOKIE_NAME => $csrfCookie])
                ->withBody($psr17->createStream(http_build_query([
                    'token' => $token,
                    CsrfMiddleware::CSRF_FIELD => $csrfToken,
                ]))),
        );
        self::assertSame(303, $postResponse->getStatusCode());
        self::assertSame('/admin', $postResponse->getHeaderLine('Location'));

        $sessionToken = self::extractCookieValue($postResponse, SessionCookie::DEFAULT_NAME);
        self::assertNotSame('', $sessionToken);

        $dashboard = $env['httpKernel']->handle(
            $psr17
                ->createServerRequest('GET', 'https://cms.local:8443/admin')
                ->withCookieParams([SessionCookie::DEFAULT_NAME => $sessionToken]),
        );
        self::assertSame(200, $dashboard->getStatusCode());
    }

    public function testCustomUserUriTtlRedirectAndEmailLookupAndHumanOutput(): void
    {
        $env = $this->bootInstalledSite();
        $now = new DateTimeImmutable('2026-11-25T12:00:00+00:00', new DateTimeZone('UTC'));
        $env['users']->save(new User(
            id: 'usr_editor',
            username: 'editor',
            email: 'editor@example.com',
            active: true,
            roleIds: [],
            createdAt: $now,
            updatedAt: $now,
        ));

        [$exitCode, $stdout, $stderr] = $this->runCli($env['cli'], [
            'bin/phrame',
            'user:login',
            'editor',
            '--uri=https://cms.example.com/',
            '--ttl=300',
            '--redirect=/admin/content',
            '--json',
        ]);

        self::assertSame(ExitCode::Ok, $exitCode);
        self::assertSame('', $stderr);
        $payload = $this->decodeJson($stdout);
        self::assertTrue($payload['ok']);
        self::assertSame('usr_editor', $payload['user_id']);
        self::assertSame('editor', $payload['username']);
        self::assertSame(300, $payload['ttl_seconds']);
        self::assertIsString($payload['url']);
        self::assertStringStartsWith('https://cms.example.com/admin/login/one-time/', $payload['url']);

        // Lookup by email + human-readable table output
        [$emailExit, $emailOut, $emailErr] = $this->runCli($env['cli'], [
            'bin/phrame',
            'user:login',
            'editor@example.com',
        ]);
        self::assertSame(ExitCode::Ok, $emailExit);
        self::assertSame('', $emailErr);
        self::assertStringContainsString('http://127.0.0.1:8080/admin/login/one-time/', $emailOut);
        self::assertStringContainsString('editor (usr_editor)', $emailOut);
    }

    public function testErrorCasesForUnknownInactiveInvalidTtlInvalidUriAndUnsafeRedirect(): void
    {
        $env = $this->bootInstalledSite();
        $now = new DateTimeImmutable('2026-11-25T12:00:00+00:00', new DateTimeZone('UTC'));
        $env['users']->save(new User(
            id: 'usr_disabled',
            username: 'disabled',
            email: 'disabled@example.com',
            active: false,
            roleIds: [],
            createdAt: $now,
            updatedAt: $now,
        ));

        // Unknown user -> ExitCode::NotFound (4)
        [$notFoundExit, $notFoundOut, $notFoundErr] = $this->runCli($env['cli'], [
            'bin/phrame',
            'user:login',
            'nobody',
        ]);
        self::assertSame(ExitCode::NotFound, $notFoundExit);
        self::assertSame('', $notFoundOut);
        self::assertStringContainsString('nobody', $notFoundErr);

        [$notFoundJsonExit, $notFoundJsonOut] = $this->runCli($env['cli'], [
            'bin/phrame',
            'user:login',
            'nobody',
            '--json',
        ]);
        self::assertSame(ExitCode::NotFound, $notFoundJsonExit);
        self::assertFalse($this->decodeJson($notFoundJsonOut)['ok']);

        // Inactive user -> ExitCode::ValidationError (2)
        [$inactiveExit, $inactiveOut] = $this->runCli($env['cli'], [
            'bin/phrame',
            'user:login',
            'disabled',
            '--json',
        ]);
        self::assertSame(ExitCode::ValidationError, $inactiveExit);
        self::assertFalse($this->decodeJson($inactiveOut)['ok']);

        // Invalid TTL -> ExitCode::ValidationError (2)
        foreach (['0', '-5', 'abc', '999999'] as $badTtl) {
            [$ttlExit, $ttlOut] = $this->runCli($env['cli'], [
                'bin/phrame',
                'user:login',
                'admin',
                '--ttl=' . $badTtl,
                '--json',
            ]);
            self::assertSame(ExitCode::ValidationError, $ttlExit, sprintf('Expected ValidationError for TTL "%s".', $badTtl));
            self::assertFalse($this->decodeJson($ttlOut)['ok']);
        }

        // Invalid --uri -> ExitCode::ValidationError (2)
        [$uriExit, $uriOut] = $this->runCli($env['cli'], [
            'bin/phrame',
            'user:login',
            'admin',
            '--uri=ftp://invalid.example',
            '--json',
        ]);
        self::assertSame(ExitCode::ValidationError, $uriExit);
        self::assertFalse($this->decodeJson($uriOut)['ok']);

        // Unsafe --redirect -> ExitCode::ValidationError (2)
        foreach (['https://evil.example/phish', '//evil.example/phish'] as $badRedirect) {
            [$redirExit, $redirOut] = $this->runCli($env['cli'], [
                'bin/phrame',
                'user:login',
                'admin',
                '--redirect=' . $badRedirect,
                '--json',
            ]);
            self::assertSame(ExitCode::ValidationError, $redirExit);
            self::assertFalse($this->decodeJson($redirOut)['ok']);
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidUriOptionProvider(): iterable
    {
        yield 'empty' => [''];
        yield 'whitespace only' => ['   '];
        yield 'unsupported scheme' => ['ftp://invalid.example'];
        yield 'query string' => ['https://cms.example.com?foo=1'];
        yield 'fragment' => ['https://cms.example.com#section'];
        yield 'userinfo' => ['https://user:pass@cms.example.com'];
        yield 'malformed port' => ['https://cms.example.com:70000'];
    }

    #[DataProvider('invalidUriOptionProvider')]
    public function testRejectsInvalidUriOptionsWithValidationError(string $invalidUri): void
    {
        $env = $this->bootInstalledSite();

        [$exitCode, $stdout] = $this->runCli($env['cli'], [
            'bin/phrame',
            'user:login',
            'admin',
            '--uri=' . $invalidUri,
            '--json',
        ]);

        self::assertSame(ExitCode::ValidationError, $exitCode);
        $payload = $this->decodeJson($stdout);
        self::assertFalse($payload['ok']);
        self::assertSame(ExitCode::ValidationError->value, $payload['exit_code']);
        self::assertArrayNotHasKey('exitCode', $payload);
        self::assertIsArray($payload['error'] ?? null);
        self::assertSame('validation_error', $payload['error']['code'] ?? null);
        self::assertSame('cli_error', $payload['error']['type'] ?? null);
        self::assertIsString($payload['error']['message'] ?? null);
        self::assertStringContainsString('Invalid --uri value', $payload['error']['message']);
    }

    public function testAcceptsValidUriWithPortAndSubpathAndStripsTrailingSlash(): void
    {
        $env = $this->bootInstalledSite();

        [$exitCode, $stdout, $stderr] = $this->runCli($env['cli'], [
            'bin/phrame',
            'user:login',
            'admin',
            '--uri=  https://cms.example.com:8443/subpath/  ',
            '--json',
        ]);

        self::assertSame(ExitCode::Ok, $exitCode);
        self::assertSame('', $stderr);
        $payload = $this->decodeJson($stdout);
        self::assertTrue($payload['ok']);
        self::assertIsString($payload['url'] ?? null);
        self::assertStringStartsWith('https://cms.example.com:8443/subpath/admin/login/one-time/', $payload['url']);
    }

    public function testRejectsInvalidDefaultBaseUrl(): void
    {
        $kernel = AppBootstrap::boot(new AppConfig(
            projectRoot: $this->tempDir,
            dsn: 'memory://',
            configSyncDir: $this->tempDir . '/config/sync',
            logging: new LoggingConfig(sinks: [LogSink::Null], registerErrorHandlers: false),
        ));
        $container = $kernel->container();
        $users = $container->get(UserRepositoryInterface::class);
        $oneTimeLoginManager = $container->get(OneTimeLoginManagerInterface::class);
        self::assertInstanceOf(UserRepositoryInterface::class, $users);
        self::assertInstanceOf(OneTimeLoginManagerInterface::class, $oneTimeLoginManager);

        $command = new UserLoginCommand(
            users: $users,
            oneTimeLoginManager: $oneTimeLoginManager,
            defaultBaseUrl: 'https://cms.example.com?foo=1',
        );
        $cli = new CliApplication([$command]);

        [$exitCode, $raw] = $this->runCli($cli, [
            'bin/phrame',
            'user:login',
            '--json',
        ]);

        self::assertSame(ExitCode::ValidationError, $exitCode);
        $payload = $this->decodeJson($raw);
        self::assertFalse($payload['ok']);
        self::assertSame(ExitCode::ValidationError->value, $payload['exit_code']);
        self::assertArrayNotHasKey('exitCode', $payload);
        self::assertIsArray($payload['error'] ?? null);
        self::assertSame('validation_error', $payload['error']['code'] ?? null);
        self::assertSame('cli_error', $payload['error']['type'] ?? null);
        self::assertIsString($payload['error']['message'] ?? null);
        self::assertStringContainsString('query strings and fragments are not allowed', $payload['error']['message']);
    }

    public function testAcceptsExactMinAndMaxTtlBoundariesAndRejectsAboveMax(): void
    {
        $env = $this->bootInstalledSite();

        [$minExit, $minStdout, $minStderr] = $this->runCli($env['cli'], [
            'bin/phrame',
            'user:login',
            'admin',
            '--ttl=1',
            '--json',
        ]);
        self::assertSame(ExitCode::Ok, $minExit);
        self::assertSame('', $minStderr);
        self::assertSame(1, $this->decodeJson($minStdout)['ttl_seconds'] ?? null);

        $maxTtl = OneTimeLoginManager::MAX_TTL_SECONDS;
        [$maxExit, $maxStdout, $maxStderr] = $this->runCli($env['cli'], [
            'bin/phrame',
            'user:login',
            'admin',
            '--ttl=' . $maxTtl,
            '--json',
        ]);
        self::assertSame(ExitCode::Ok, $maxExit);
        self::assertSame('', $maxStderr);
        self::assertSame($maxTtl, $this->decodeJson($maxStdout)['ttl_seconds'] ?? null);

        [$overExit, $overStdout] = $this->runCli($env['cli'], [
            'bin/phrame',
            'user:login',
            'admin',
            '--ttl=' . ($maxTtl + 1),
            '--json',
        ]);
        self::assertSame(ExitCode::ValidationError, $overExit);
        self::assertFalse($this->decodeJson($overStdout)['ok']);
    }

    /**
     * @return array{
     *     cli: CliApplication,
     *     httpKernel: HttpKernel,
     *     users: UserRepositoryInterface,
     * }
     */
    private function bootInstalledSite(?string $baseUrl = null): array
    {
        $kernel = AppBootstrap::boot(new AppConfig(
            projectRoot: $this->tempDir,
            dsn: 'memory://',
            configSyncDir: $this->tempDir . '/config/sync',
            baseUrl: $baseUrl,
            logging: new LoggingConfig(sinks: [LogSink::Null], registerErrorHandlers: false),
        ));
        $container = $kernel->container();
        TestSiteSeeder::seed($container);

        $cli = $container->get(CliApplication::class);
        $httpKernel = $container->get(HttpKernel::class);
        $users = $container->get(UserRepositoryInterface::class);

        self::assertInstanceOf(CliApplication::class, $cli);
        self::assertInstanceOf(HttpKernel::class, $httpKernel);
        self::assertInstanceOf(UserRepositoryInterface::class, $users);

        return [
            'cli' => $cli,
            'httpKernel' => $httpKernel,
            'users' => $users,
        ];
    }

    /**
     * @param list<string> $argv
     *
     * @return array{ExitCode, string, string}
     */
    private function runCli(CliApplication $cli, array $argv): array
    {
        $stdout = fopen('php://memory', 'r+b');
        $stderr = fopen('php://memory', 'r+b');
        self::assertIsResource($stdout);
        self::assertIsResource($stderr);

        try {
            $exitCode = $cli->run($argv, $stdout, $stderr);
            rewind($stdout);
            rewind($stderr);
            $out = stream_get_contents($stdout);
            $err = stream_get_contents($stderr);
            self::assertIsString($out);
            self::assertIsString($err);

            return [$exitCode, $out, $err];
        } finally {
            fclose($stdout);
            fclose($stderr);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeJson(string $raw): array
    {
        $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    private static function extractCookieValue(ResponseInterface $response, string $cookieName): string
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
