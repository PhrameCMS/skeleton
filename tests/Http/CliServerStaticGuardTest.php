<?php

declare(strict_types=1);

namespace App\Tests\Http;

use App\Http\CliServerStaticGuard;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

final class CliServerStaticGuardTest extends TestCase
{
    private string $tempDir;
    private string $publicDir;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/phrame-skeleton-static-guard-' . bin2hex(random_bytes(8));
        $this->publicDir = $this->tempDir . '/public';
        mkdir($this->publicDir . '/assets', 0o775, true);
        mkdir($this->publicDir . '/.well-known', 0o775, true);
        mkdir($this->publicDir . '/.git', 0o775, true);
        mkdir($this->publicDir . '/sub/.well-known', 0o775, true);

        file_put_contents($this->tempDir . '/outside.txt', 'outside');
        file_put_contents($this->publicDir . '/robots.txt', "User-agent: *\n");
        file_put_contents($this->publicDir . '/assets/app.css', 'body{}');
        file_put_contents($this->publicDir . '/index.php', '<?php echo "hi";');
        file_put_contents($this->publicDir . '/Script.PHP', '<?php echo "hi";');
        file_put_contents($this->publicDir . '/.env', 'SECRET=1');
        file_put_contents($this->publicDir . '/.htaccess', 'Deny from all');
        file_put_contents($this->publicDir . '/.git/config', '[core]');
        file_put_contents($this->publicDir . '/sub/.hidden', 'hidden');
        file_put_contents($this->publicDir . '/.well-known/security.txt', 'Contact: security@example.com');
        file_put_contents($this->publicDir . '/.well-known/.secret', 'secret');
        file_put_contents($this->publicDir . '/sub/.well-known/file.txt', 'nested well-known');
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
     * @return iterable<string, array{mixed, bool}>
     */
    public static function staticRequestProvider(): iterable
    {
        yield 'root path' => ['/', false];
        yield 'empty uri' => ['', false];
        yield 'non-string uri' => [null, false];
        yield 'normal static file' => ['/robots.txt', true];
        yield 'static file with query string' => ['/assets/app.css?v=123', true];
        yield 'root well-known static file allowed' => ['/.well-known/security.txt', true];
        yield 'root dotfile .env rejected' => ['/.env', false];
        yield 'root dotfile .htaccess rejected' => ['/.htaccess', false];
        yield 'percent-encoded dotfile rejected' => ['/%2eenv', false];
        yield 'hidden directory .git rejected' => ['/.git/config', false];
        yield 'nested dotfile rejected' => ['/sub/.hidden', false];
        yield 'dotfile inside well-known rejected' => ['/.well-known/.secret', false];
        yield 'nested well-known directory rejected' => ['/sub/.well-known/file.txt', false];
        yield 'leading double slash rejected' => ['//robots.txt', false];
        yield 'protocol-relative double slash rejected' => ['//evil.com/robots.txt', false];
        yield 'absolute url with double slash path rejected' => ['http://example.com//robots.txt', false];
        yield 'percent-encoded leading double slash rejected' => ['/%2frobots.txt', false];
        yield 'php script rejected' => ['/index.php', false];
        yield 'uppercase PHP script rejected' => ['/Script.PHP', false];
        yield 'path traversal outside public rejected' => ['/../outside.txt', false];
        yield 'percent-encoded path traversal rejected' => ['/%2e%2e/outside.txt', false];
        yield 'null byte raw rejected' => ["/robots.txt\0.png", false];
        yield 'null byte encoded rejected' => ['/robots.txt%00', false];
        yield 'directory rejected' => ['/assets', false];
        yield 'missing file rejected' => ['/missing.txt', false];
    }

    #[DataProvider('staticRequestProvider')]
    public function testShouldServeStaticFileEnforcesDotfileAndPathGuards(mixed $requestUri, bool $expected): void
    {
        self::assertSame($expected, CliServerStaticGuard::shouldServeStaticFile($this->publicDir, $requestUri));
    }

    public function testRejectsNonExistentPublicDirectory(): void
    {
        self::assertFalse(CliServerStaticGuard::shouldServeStaticFile($this->tempDir . '/missing-public', '/robots.txt'));
    }
}
