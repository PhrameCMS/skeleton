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
        self::assertNull($config->adminTemplatesDir);
        self::assertNull($config->adminAssetsDir);
        self::assertTrue($config->discoverComposerModules);
        self::assertNull($config->baseUrl);
        self::assertSame(8080, $config->httpPort);
        self::assertSame('http://127.0.0.1:8080', $config->resolvedBaseUrl());
    }

    public function testOverridesFromEnvironment(): void
    {
        $config = AppConfig::fromEnvironment('/srv/phrame', [
            'PHRAME_DSN' => '  memory://  ',
            'PHRAME_CONFIG_SYNC_DIR' => '  /etc/phrame/sync  ',
            'PHRAME_DEBUG' => '1',
            'PHRAME_MCP_AUDIT_DEFAULT_LIMIT' => '250',
            'PHRAME_ADMIN_SECURE_COOKIE' => '1',
            'PHRAME_ADMIN_TEMPLATES_DIR' => '  /etc/phrame/templates/admin  ',
            'PHRAME_ADMIN_ASSETS_DIR' => '  /etc/phrame/assets/admin  ',
            'PHRAME_DISCOVER_COMPOSER_MODULES' => '0',
        ]);

        self::assertSame('/srv/phrame', $config->projectRoot);
        self::assertSame('memory://', $config->dsn);
        self::assertSame('/etc/phrame/sync', $config->configSyncDir);
        self::assertTrue($config->debug);
        self::assertSame(250, $config->mcpAuditDefaultLimit);
        self::assertTrue($config->adminSecureCookie);
        self::assertSame('/etc/phrame/templates/admin', $config->adminTemplatesDir);
        self::assertSame('/etc/phrame/assets/admin', $config->adminAssetsDir);
        self::assertFalse($config->discoverComposerModules);

        $withBaseUrl = AppConfig::fromEnvironment('/srv/phrame', [
            'PHRAME_BASE_URL' => ' https://cms.example.com/ ',
            'PHRAME_HTTP_PORT' => '8090',
        ]);
        self::assertSame('https://cms.example.com', $withBaseUrl->baseUrl);
        self::assertSame(8090, $withBaseUrl->httpPort);
        self::assertSame('https://cms.example.com', $withBaseUrl->resolvedBaseUrl());

        $withPortOnly = AppConfig::fromEnvironment('/srv/phrame', [
            'PHRAME_HTTP_PORT' => '8090',
        ]);
        self::assertNull($withPortOnly->baseUrl);
        self::assertSame('http://127.0.0.1:8090', $withPortOnly->resolvedBaseUrl());
    }

    public function testBlankEnvironmentOverridesFallBackToDefaults(): void
    {
        $config = AppConfig::fromEnvironment('/srv/phrame', [
            'PHRAME_DSN' => '   ',
            'PHRAME_CONFIG_SYNC_DIR' => '',
            'PHRAME_DEBUG' => '',
            'PHRAME_MCP_AUDIT_DEFAULT_LIMIT' => '   ',
            'PHRAME_ADMIN_SECURE_COOKIE' => '',
            'PHRAME_ADMIN_TEMPLATES_DIR' => '   ',
            'PHRAME_ADMIN_ASSETS_DIR' => '',
            'PHRAME_DISCOVER_COMPOSER_MODULES' => '   ',
        ]);

        self::assertSame('sqlite:/srv/phrame/var/phrame.sqlite', $config->dsn);
        self::assertSame('/srv/phrame/config/sync', $config->configSyncDir);
        self::assertFalse($config->debug);
        self::assertSame(100, $config->mcpAuditDefaultLimit);
        self::assertFalse($config->adminSecureCookie);
        self::assertNull($config->adminTemplatesDir);
        self::assertNull($config->adminAssetsDir);
        self::assertTrue($config->discoverComposerModules);
        self::assertNull($config->baseUrl);
        self::assertSame(8080, $config->httpPort);
        self::assertSame('http://127.0.0.1:8080', $config->resolvedBaseUrl());
    }

    public function testAutoDetectsExistingAdminOverrideDirectories(): void
    {
        $tempRoot = sys_get_temp_dir() . '/phrame-config-theme-' . bin2hex(random_bytes(8));
        $templatesDir = $tempRoot . '/templates/admin';
        $assetsDir = $tempRoot . '/assets/admin';
        mkdir($templatesDir, 0o775, true);
        mkdir($assetsDir, 0o775, true);

        try {
            $detected = AppConfig::fromEnvironment($tempRoot);
            self::assertSame($templatesDir, $detected->adminTemplatesDir);
            self::assertSame($assetsDir, $detected->adminAssetsDir);

            $blankFallback = AppConfig::fromEnvironment($tempRoot, [
                'PHRAME_ADMIN_TEMPLATES_DIR' => '   ',
                'PHRAME_ADMIN_ASSETS_DIR' => '',
            ]);
            self::assertSame($templatesDir, $blankFallback->adminTemplatesDir);
            self::assertSame($assetsDir, $blankFallback->adminAssetsDir);

            $explicitOverride = AppConfig::fromEnvironment($tempRoot, [
                'PHRAME_ADMIN_TEMPLATES_DIR' => '/custom/admin-templates',
                'PHRAME_ADMIN_ASSETS_DIR' => '/custom/admin-assets',
            ]);
            self::assertSame('/custom/admin-templates', $explicitOverride->adminTemplatesDir);
            self::assertSame('/custom/admin-assets', $explicitOverride->adminAssetsDir);
        } finally {
            rmdir($templatesDir);
            rmdir($tempRoot . '/templates');
            rmdir($assetsDir);
            rmdir($tempRoot . '/assets');
            rmdir($tempRoot);
        }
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

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function discoverComposerModulesFlagProvider(): iterable
    {
        yield 'numeric one' => ['1', true];
        yield 'true lowercase' => ['true', true];
        yield 'TRUE uppercase with spaces' => ['  TRUE  ', true];
        yield 'yes' => ['yes', true];
        yield 'on' => ['ON', true];
        yield 'numeric zero' => ['0', false];
        yield 'false' => ['false', false];
        yield 'FALSE uppercase with spaces' => ['  FALSE  ', false];
        yield 'no' => ['no', false];
        yield 'off' => ['OFF', false];
        yield 'empty falls back to true' => ['', true];
        yield 'unexpected text falls back to true' => ['unexpected', true];
    }

    #[DataProvider('discoverComposerModulesFlagProvider')]
    public function testDiscoverComposerModulesBooleanParsing(string $rawValue, bool $expected): void
    {
        $config = AppConfig::fromEnvironment('/srv/phrame', ['PHRAME_DISCOVER_COMPOSER_MODULES' => $rawValue]);

        self::assertSame($expected, $config->discoverComposerModules);
    }

    public function testConstructorDefaults(): void
    {
        $config = new AppConfig('/srv/phrame', 'memory://', '/srv/phrame/config/sync');

        self::assertFalse($config->debug);
        self::assertSame(AppConfig::DEFAULT_MCP_AUDIT_LIMIT, $config->mcpAuditDefaultLimit);
        self::assertFalse($config->adminSecureCookie);
        self::assertNull($config->adminTemplatesDir);
        self::assertNull($config->adminAssetsDir);
        self::assertTrue($config->discoverComposerModules);
        self::assertNull($config->baseUrl);
        self::assertSame(8080, $config->httpPort);
        self::assertSame('http://127.0.0.1:8080', $config->resolvedBaseUrl());
    }

    public function testConstructorPreservesExplicitAdminOverrideDirs(): void
    {
        $config = new AppConfig(
            projectRoot: '/srv/phrame',
            dsn: 'memory://',
            configSyncDir: '/srv/phrame/config/sync',
            adminTemplatesDir: '/srv/phrame/templates/admin',
            adminAssetsDir: '/srv/phrame/assets/admin',
        );

        self::assertSame('/srv/phrame/templates/admin', $config->adminTemplatesDir);
        self::assertSame('/srv/phrame/assets/admin', $config->adminAssetsDir);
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

    public function testConstructorRejectsEmptyAdminTemplatesDir(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new AppConfig('/srv/phrame', 'memory://', '/srv/phrame/config/sync', adminTemplatesDir: '   ');
    }

    public function testConstructorRejectsEmptyAdminAssetsDir(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new AppConfig('/srv/phrame', 'memory://', '/srv/phrame/config/sync', adminAssetsDir: '   ');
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
