<?php

declare(strict_types=1);

namespace App\Tests;

use App\AppConfig;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AppConfigTest extends TestCase
{
    public function testDefaultsFromEnvironment(): void
    {
        $config = AppConfig::fromEnvironment('/srv/phrame/');

        self::assertSame('/srv/phrame', $config->projectRoot);
        self::assertSame('sqlite:/srv/phrame/var/phrame.sqlite', $config->dsn);
        self::assertSame('/srv/phrame/config/sync', $config->configSyncDir);
        self::assertFalse($config->debug);
        self::assertSame(100, $config->mcpAuditDefaultLimit);
        self::assertFalse($config->adminSecureCookie);
    }

    public function testOverridesFromEnvironment(): void
    {
        $config = AppConfig::fromEnvironment('/srv/phrame', [
            'PHRAME_DSN' => '  memory://  ',
            'PHRAME_CONFIG_SYNC_DIR' => '  /etc/phrame/sync  ',
            'PHRAME_DEBUG' => '1',
            'PHRAME_MCP_AUDIT_DEFAULT_LIMIT' => '250',
            'PHRAME_ADMIN_SECURE_COOKIE' => '1',
        ]);

        self::assertSame('/srv/phrame', $config->projectRoot);
        self::assertSame('memory://', $config->dsn);
        self::assertSame('/etc/phrame/sync', $config->configSyncDir);
        self::assertTrue($config->debug);
        self::assertSame(250, $config->mcpAuditDefaultLimit);
        self::assertTrue($config->adminSecureCookie);
    }

    public function testBlankEnvironmentOverridesFallBackToDefaults(): void
    {
        $config = AppConfig::fromEnvironment('/srv/phrame', [
            'PHRAME_DSN' => '   ',
            'PHRAME_CONFIG_SYNC_DIR' => '',
            'PHRAME_DEBUG' => '',
            'PHRAME_MCP_AUDIT_DEFAULT_LIMIT' => '   ',
            'PHRAME_ADMIN_SECURE_COOKIE' => '',
        ]);

        self::assertSame('sqlite:/srv/phrame/var/phrame.sqlite', $config->dsn);
        self::assertSame('/srv/phrame/config/sync', $config->configSyncDir);
        self::assertFalse($config->debug);
        self::assertSame(100, $config->mcpAuditDefaultLimit);
        self::assertFalse($config->adminSecureCookie);
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function debugFlagProvider(): iterable
    {
        yield 'numeric one' => ['1', true];
        yield 'true lowercase' => ['true', true];
        yield 'TRUE uppercase with spaces' => ['  TRUE  ', true];
        yield 'yes' => ['yes', true];
        yield 'on' => ['ON', true];
        yield 'numeric zero' => ['0', false];
        yield 'false' => ['false', false];
        yield 'no' => ['no', false];
        yield 'off' => ['off', false];
        yield 'empty' => ['', false];
        yield 'unexpected text' => ['enabled', false];
    }

    #[DataProvider('debugFlagProvider')]
    public function testDebugBooleanParsing(string $rawValue, bool $expected): void
    {
        $config = AppConfig::fromEnvironment('/srv/phrame', ['PHRAME_DEBUG' => $rawValue]);

        self::assertSame($expected, $config->debug);
    }

    #[DataProvider('debugFlagProvider')]
    public function testAdminSecureCookieBooleanParsing(string $rawValue, bool $expected): void
    {
        $config = AppConfig::fromEnvironment('/srv/phrame', ['PHRAME_ADMIN_SECURE_COOKIE' => $rawValue]);

        self::assertSame($expected, $config->adminSecureCookie);
    }

    public function testConstructorDefaults(): void
    {
        $config = new AppConfig('/srv/phrame', 'memory://', '/srv/phrame/config/sync');

        self::assertFalse($config->debug);
        self::assertSame(AppConfig::DEFAULT_MCP_AUDIT_LIMIT, $config->mcpAuditDefaultLimit);
        self::assertFalse($config->adminSecureCookie);
    }

    public function testRejectsEmptyProjectRoot(): void
    {
        $this->expectException(InvalidArgumentException::class);
        AppConfig::fromEnvironment('   ');
    }

    public function testRejectsInvalidMcpAuditDefaultLimit(): void
    {
        $this->expectException(InvalidArgumentException::class);
        AppConfig::fromEnvironment('/srv/phrame', ['PHRAME_MCP_AUDIT_DEFAULT_LIMIT' => '0']);
    }

    public function testRejectsNonIntegerMcpAuditDefaultLimit(): void
    {
        $this->expectException(InvalidArgumentException::class);
        AppConfig::fromEnvironment('/srv/phrame', ['PHRAME_MCP_AUDIT_DEFAULT_LIMIT' => 'abc']);
    }

    public function testConstructorValidation(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new AppConfig('/srv/phrame', '', '/srv/phrame/config/sync');
    }

    public function testConstructorRejectsEmptySyncDir(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new AppConfig('/srv/phrame', 'memory://', '   ');
    }

    public function testConstructorRejectsNonPositiveAuditLimit(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new AppConfig('/srv/phrame', 'memory://', '/srv/phrame/config/sync', false, 0);
    }

    public function testConstructorRejectsEmptyRoot(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new AppConfig(' ', 'memory://', '/srv/phrame/config/sync');
    }

    public function testRootSlashNormalization(): void
    {
        $config = AppConfig::fromEnvironment('/');
        $multiSlash = AppConfig::fromEnvironment('///', ['PHRAME_MCP_AUDIT_DEFAULT_LIMIT' => '1']);

        self::assertSame('/', $config->projectRoot);
        self::assertSame('sqlite:/var/phrame.sqlite', $config->dsn);
        self::assertSame('/config/sync', $config->configSyncDir);
        self::assertSame('/', $multiSlash->projectRoot);
        self::assertSame(1, $multiSlash->mcpAuditDefaultLimit);
    }
}
