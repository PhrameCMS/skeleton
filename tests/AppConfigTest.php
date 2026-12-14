<?php

declare(strict_types=1);

namespace App\Tests;

use App\AppConfig;
use App\SqliteDsn;
use InvalidArgumentException;
use Monolog\Level;
use PhrameCms\Logging\Config\LogFormat;
use PhrameCms\Logging\Config\LoggingConfig;
use PhrameCms\Logging\Config\LogSink;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use SensitiveParameter;
use SensitiveParameterValue;

final class AppConfigTest extends TestCase
{
    public function testDefaultsFromEnvironment(): void
    {
        $config = AppConfig::fromEnvironment('/srv/phrame/');

        self::assertSame('/srv/phrame', $config->projectRoot);
        self::assertSame('sqlite:/srv/phrame/var/phrame.sqlite', $config->dsn);
        self::assertSame('/srv/phrame/config/sync', $config->configSyncDir);
        self::assertFalse($config->debug);
        self::assertFalse($config->auditReads);
        self::assertSame(100, $config->mcpAuditDefaultLimit);
        self::assertFalse($config->adminSecureCookie);
        self::assertNull($config->adminTemplatesDir);
        self::assertNull($config->adminAssetsDir);
        self::assertNull($config->siteTemplatesDir);
        self::assertNull($config->siteAssetsDir);
        self::assertTrue($config->discoverComposerModules);
        self::assertNull($config->baseUrl);
        self::assertSame(8080, $config->httpPort);
        self::assertSame('http://127.0.0.1:8080', $config->resolvedBaseUrl());

        $logging = $config->loggingConfig();
        self::assertSame($config->logging, $logging);
        self::assertSame([LogSink::Stderr, LogSink::File], $logging->sinks);
        self::assertSame(Level::Info, $logging->level);
        self::assertSame(LogFormat::Auto, $logging->format);
        self::assertFalse($logging->debug);
        self::assertSame('/srv/phrame/var/log', $logging->logDir);
        self::assertSame('/srv/phrame/public', $logging->publicDir);
        self::assertSame(LoggingConfig::DEFAULT_MAX_FILES, $logging->maxFiles);
        self::assertFalse($logging->fingersCrossed);
        self::assertSame(Level::Warning, $logging->dbLevel);
        self::assertSame(LoggingConfig::DEFAULT_DB_MAX_ROWS, $logging->dbMaxRows);
        self::assertTrue($logging->registerErrorHandlers);
    }

    public function testOverridesFromEnvironment(): void
    {
        $config = AppConfig::fromEnvironment('/srv/phrame', [
            'PHRAME_DSN' => '  memory://  ',
            'PHRAME_CONFIG_SYNC_DIR' => '  /etc/phrame/sync  ',
            'PHRAME_DEBUG' => '1',
            'PHRAME_AUDIT_READS' => '1',
            'PHRAME_MCP_AUDIT_DEFAULT_LIMIT' => '250',
            'PHRAME_ADMIN_SECURE_COOKIE' => '1',
            'PHRAME_ADMIN_TEMPLATES_DIR' => '  /etc/phrame/templates/admin  ',
            'PHRAME_ADMIN_ASSETS_DIR' => '  /etc/phrame/assets/admin  ',
            'PHRAME_SITE_TEMPLATES_DIR' => '  /etc/phrame/templates/site  ',
            'PHRAME_SITE_ASSETS_DIR' => '  /etc/phrame/assets/site  ',
            'PHRAME_DISCOVER_COMPOSER_MODULES' => '0',
        ]);

        self::assertSame('/srv/phrame', $config->projectRoot);
        self::assertSame('memory://', $config->dsn);
        self::assertSame('/etc/phrame/sync', $config->configSyncDir);
        self::assertTrue($config->debug);
        self::assertTrue($config->auditReads);
        self::assertSame(250, $config->mcpAuditDefaultLimit);
        self::assertTrue($config->adminSecureCookie);
        self::assertSame('/etc/phrame/templates/admin', $config->adminTemplatesDir);
        self::assertSame('/etc/phrame/assets/admin', $config->adminAssetsDir);
        self::assertSame('/etc/phrame/templates/site', $config->siteTemplatesDir);
        self::assertSame('/etc/phrame/assets/site', $config->siteAssetsDir);
        self::assertFalse($config->discoverComposerModules);
        self::assertSame(Level::Debug, $config->loggingConfig()->level);
        self::assertTrue($config->loggingConfig()->debug);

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
            'PHRAME_AUDIT_READS' => '   ',
            'PHRAME_MCP_AUDIT_DEFAULT_LIMIT' => '   ',
            'PHRAME_ADMIN_SECURE_COOKIE' => '',
            'PHRAME_ADMIN_TEMPLATES_DIR' => '   ',
            'PHRAME_ADMIN_ASSETS_DIR' => '',
            'PHRAME_SITE_TEMPLATES_DIR' => '   ',
            'PHRAME_SITE_ASSETS_DIR' => '',
            'PHRAME_DISCOVER_COMPOSER_MODULES' => '   ',
            'PHRAME_BASE_URL' => '   ',
            'PHRAME_HTTP_PORT' => '',
            'PHRAME_LOG_SINKS' => '   ',
            'PHRAME_LOG_LEVEL' => '',
            'PHRAME_LOG_FORMAT' => '   ',
            'PHRAME_LOG_DIR' => '',
            'PHRAME_LOG_MAX_FILES' => '   ',
            'PHRAME_LOG_FINGERS_CROSSED' => '',
            'PHRAME_LOG_DB_LEVEL' => '   ',
            'PHRAME_LOG_DB_MAX_ROWS' => '',
            'PHRAME_LOG_REGISTER_ERROR_HANDLERS' => '   ',
        ]);

        self::assertSame('sqlite:/srv/phrame/var/phrame.sqlite', $config->dsn);
        self::assertSame('/srv/phrame/config/sync', $config->configSyncDir);
        self::assertFalse($config->debug);
        self::assertFalse($config->auditReads);
        self::assertSame(100, $config->mcpAuditDefaultLimit);
        self::assertFalse($config->adminSecureCookie);
        self::assertNull($config->adminTemplatesDir);
        self::assertNull($config->adminAssetsDir);
        self::assertNull($config->siteTemplatesDir);
        self::assertNull($config->siteAssetsDir);
        self::assertTrue($config->discoverComposerModules);
        self::assertNull($config->baseUrl);
        self::assertSame(8080, $config->httpPort);
        self::assertSame('http://127.0.0.1:8080', $config->resolvedBaseUrl());

        $logging = $config->loggingConfig();
        self::assertSame([LogSink::Stderr, LogSink::File], $logging->sinks);
        self::assertSame(Level::Info, $logging->level);
        self::assertSame(LogFormat::Auto, $logging->format);
        self::assertSame('/srv/phrame/var/log', $logging->logDir);
        self::assertSame(7, $logging->maxFiles);
        self::assertFalse($logging->fingersCrossed);
        self::assertSame(Level::Warning, $logging->dbLevel);
        self::assertSame(5000, $logging->dbMaxRows);
        self::assertTrue($logging->registerErrorHandlers);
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

    public function testAutoDetectsExistingSiteOverrideDirectories(): void
    {
        $tempRoot = sys_get_temp_dir() . '/phrame-config-site-theme-' . bin2hex(random_bytes(8));
        $templatesDir = $tempRoot . '/templates/site';
        $assetsDir = $tempRoot . '/assets/site';
        mkdir($templatesDir, 0o775, true);
        mkdir($assetsDir, 0o775, true);

        try {
            $detected = AppConfig::fromEnvironment($tempRoot);
            self::assertSame($templatesDir, $detected->siteTemplatesDir);
            self::assertSame($assetsDir, $detected->siteAssetsDir);
            self::assertNull($detected->adminTemplatesDir);
            self::assertNull($detected->adminAssetsDir);

            $blankFallback = AppConfig::fromEnvironment($tempRoot, [
                'PHRAME_SITE_TEMPLATES_DIR' => '   ',
                'PHRAME_SITE_ASSETS_DIR' => '',
            ]);
            self::assertSame($templatesDir, $blankFallback->siteTemplatesDir);
            self::assertSame($assetsDir, $blankFallback->siteAssetsDir);

            $explicitOverride = AppConfig::fromEnvironment($tempRoot, [
                'PHRAME_SITE_TEMPLATES_DIR' => '/custom/site-templates',
                'PHRAME_SITE_ASSETS_DIR' => '/custom/site-assets',
            ]);
            self::assertSame('/custom/site-templates', $explicitOverride->siteTemplatesDir);
            self::assertSame('/custom/site-assets', $explicitOverride->siteAssetsDir);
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
    public function testAuditReadsBooleanParsing(string $rawValue, bool $expected): void
    {
        $config = AppConfig::fromEnvironment('/srv/phrame', ['PHRAME_AUDIT_READS' => $rawValue]);

        self::assertSame($expected, $config->auditReads);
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
        self::assertFalse($config->auditReads);
        self::assertSame(AppConfig::DEFAULT_MCP_AUDIT_LIMIT, $config->mcpAuditDefaultLimit);
        self::assertFalse($config->adminSecureCookie);
        self::assertNull($config->adminTemplatesDir);
        self::assertNull($config->adminAssetsDir);
        self::assertNull($config->siteTemplatesDir);
        self::assertNull($config->siteAssetsDir);
        self::assertTrue($config->discoverComposerModules);
        self::assertNull($config->baseUrl);
        self::assertSame(8080, $config->httpPort);
        self::assertSame('http://127.0.0.1:8080', $config->resolvedBaseUrl());

        $logging = $config->loggingConfig();
        self::assertSame([LogSink::Stderr, LogSink::File], $logging->sinks);
        self::assertSame(Level::Info, $logging->level);
        self::assertSame(LogFormat::Auto, $logging->format);
        self::assertFalse($logging->debug);
        self::assertSame('/srv/phrame/var/log', $logging->logDir);
        self::assertSame('/srv/phrame/public', $logging->publicDir);
        self::assertSame(7, $logging->maxFiles);
        self::assertFalse($logging->fingersCrossed);
        self::assertSame(Level::Warning, $logging->dbLevel);
        self::assertSame(5000, $logging->dbMaxRows);
        self::assertTrue($logging->registerErrorHandlers);

        $debugConfig = new AppConfig('/', 'memory://', '/config/sync', debug: true);
        self::assertSame(Level::Debug, $debugConfig->loggingConfig()->level);
        self::assertTrue($debugConfig->loggingConfig()->debug);
        self::assertSame('/var/log', $debugConfig->loggingConfig()->logDir);
        self::assertSame('/public', $debugConfig->loggingConfig()->publicDir);

        $customLogging = new LoggingConfig(sinks: [LogSink::Stderr], registerErrorHandlers: false);
        $withCustomLogging = new AppConfig('/srv/phrame', 'memory://', '/srv/phrame/config/sync', logging: $customLogging);
        self::assertSame($customLogging, $withCustomLogging->loggingConfig());
    }

    public function testConstructorPreservesExplicitAdminOverrideDirs(): void
    {
        $config = new AppConfig(
            projectRoot: '/srv/phrame',
            dsn: 'memory://',
            configSyncDir: '/srv/phrame/config/sync',
            adminTemplatesDir: '/srv/phrame/templates/admin',
            adminAssetsDir: '/srv/phrame/assets/admin',
            siteTemplatesDir: '/srv/phrame/templates/site',
            siteAssetsDir: '/srv/phrame/assets/site',
        );

        self::assertSame('/srv/phrame/templates/admin', $config->adminTemplatesDir);
        self::assertSame('/srv/phrame/assets/admin', $config->adminAssetsDir);
        self::assertSame('/srv/phrame/templates/site', $config->siteTemplatesDir);
        self::assertSame('/srv/phrame/assets/site', $config->siteAssetsDir);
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

    public function testConstructorRejectsEmptySiteTemplatesDir(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new AppConfig('/srv/phrame', 'memory://', '/srv/phrame/config/sync', siteTemplatesDir: '   ');
    }

    public function testConstructorRejectsEmptySiteAssetsDir(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new AppConfig('/srv/phrame', 'memory://', '/srv/phrame/config/sync', siteAssetsDir: '   ');
    }

    public function testRootSlashNormalization(): void
    {
        $config = AppConfig::fromEnvironment('/');
        $multiSlash = AppConfig::fromEnvironment('///', ['PHRAME_MCP_AUDIT_DEFAULT_LIMIT' => '1']);

        self::assertSame('/', $config->projectRoot);
        self::assertSame('sqlite:/var/phrame.sqlite', $config->dsn);
        self::assertSame('/config/sync', $config->configSyncDir);
        self::assertSame('/var/log', $config->loggingConfig()->logDir);
        self::assertSame('/public', $config->loggingConfig()->publicDir);
        self::assertSame('/', $multiSlash->projectRoot);
        self::assertSame(1, $multiSlash->mcpAuditDefaultLimit);
    }

    public function testSensitiveParameterAttributesOnConstructorAndFromEnvironment(): void
    {
        $constructor = new ReflectionMethod(AppConfig::class, '__construct');
        $dsnParam = null;
        foreach ($constructor->getParameters() as $parameter) {
            if ($parameter->getName() === 'dsn') {
                $dsnParam = $parameter;
                break;
            }
        }
        self::assertNotNull($dsnParam);
        self::assertNotEmpty($dsnParam->getAttributes(SensitiveParameter::class));

        $fromEnvironment = new ReflectionMethod(AppConfig::class, 'fromEnvironment');
        $envParam = null;
        foreach ($fromEnvironment->getParameters() as $parameter) {
            if ($parameter->getName() === 'env') {
                $envParam = $parameter;
                break;
            }
        }
        self::assertNotNull($envParam);
        self::assertNotEmpty($envParam->getAttributes(SensitiveParameter::class));

        if (!filter_var(ini_get('zend.exception_ignore_args'), FILTER_VALIDATE_BOOL)) {
            try {
                new AppConfig('/srv/phrame', 'postgres://user:supersecret@db.local/phrame', '/srv/phrame/config/sync', httpPort: 0);
                self::fail('Expected InvalidArgumentException for invalid httpPort.');
            } catch (InvalidArgumentException $e) {
                $trace = $e->getTrace();
                self::assertNotEmpty($trace);
                self::assertSame('__construct', $trace[0]['function']);
                self::assertIsArray($trace[0]['args'] ?? null);
                self::assertInstanceOf(SensitiveParameterValue::class, $trace[0]['args'][1] ?? null);
            }

            try {
                AppConfig::fromEnvironment('/srv/phrame', [
                    'PHRAME_MCP_TOKEN' => 'secret-token-value',
                    'PHRAME_HTTP_PORT' => 'invalid',
                ]);
                self::fail('Expected InvalidArgumentException for invalid PHRAME_HTTP_PORT.');
            } catch (InvalidArgumentException $e) {
                $trace = $e->getTrace();
                self::assertNotEmpty($trace);
                self::assertSame('fromEnvironment', $trace[0]['function']);
                self::assertIsArray($trace[0]['args'] ?? null);
                self::assertInstanceOf(SensitiveParameterValue::class, $trace[0]['args'][1] ?? null);
            }
        }
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function validBaseUrlProvider(): iterable
    {
        yield 'https without trailing slash' => ['https://cms.example.com', 'https://cms.example.com'];
        yield 'trimmed with trailing slash' => ['  https://cms.example.com/  ', 'https://cms.example.com'];
        yield 'uppercase scheme with port and subpath' => ['HTTPS://cms.example.com:8443/subpath/', 'HTTPS://cms.example.com:8443/subpath'];
        yield 'http loopback with port' => ['http://127.0.0.1:8080', 'http://127.0.0.1:8080'];
        yield 'ipv6 host with port and trailing slash' => ['https://[::1]:8443/', 'https://[::1]:8443'];
    }

    #[DataProvider('validBaseUrlProvider')]
    public function testAcceptsValidBaseUrlsAndStripsTrailingSlashes(string $rawUrl, string $expected): void
    {
        self::assertSame($expected, AppConfig::normalizeBaseUrl($rawUrl));

        $fromEnv = AppConfig::fromEnvironment('/srv/phrame', ['PHRAME_BASE_URL' => $rawUrl]);
        self::assertSame($expected, $fromEnv->baseUrl);
        self::assertSame($expected, $fromEnv->resolvedBaseUrl());

        $fromCtor = new AppConfig('/srv/phrame', 'memory://', '/srv/phrame/config/sync', baseUrl: $rawUrl);
        self::assertSame($expected, $fromCtor->baseUrl);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function invalidBaseUrlProvider(): iterable
    {
        yield 'empty string' => ['', 'Base URL cannot be empty.'];
        yield 'whitespace only' => ['   ', 'Base URL cannot be empty.'];
        yield 'malformed port' => ['https://cms.example.com:70000', 'malformed URL'];
        yield 'malformed triple slash' => ['https:///no-host', 'malformed URL'];
        yield 'unsupported ftp scheme' => ['ftp://cms.example.com', 'expected an http:// or https:// URL with a host'];
        yield 'missing scheme' => ['cms.example.com', 'expected an http:// or https:// URL with a host'];
        yield 'missing host with scheme' => ['http:/relative', 'expected an http:// or https:// URL with a host'];
        yield 'query string' => ['https://cms.example.com?foo=1', 'query strings and fragments are not allowed'];
        yield 'query string after path' => ['https://cms.example.com/?foo=1', 'query strings and fragments are not allowed'];
        yield 'empty query marker' => ['https://cms.example.com?', 'query strings and fragments are not allowed'];
        yield 'fragment' => ['https://cms.example.com#section', 'query strings and fragments are not allowed'];
        yield 'fragment after path' => ['https://cms.example.com/#frag', 'query strings and fragments are not allowed'];
        yield 'empty fragment marker' => ['https://cms.example.com#', 'query strings and fragments are not allowed'];
        yield 'userinfo user and pass' => ['https://user:pass@cms.example.com', 'userinfo is not allowed'];
        yield 'userinfo user only' => ['https://user@cms.example.com', 'userinfo is not allowed'];
        yield 'userinfo pass only' => ['https://:pass@cms.example.com', 'userinfo is not allowed'];
    }

    #[DataProvider('invalidBaseUrlProvider')]
    public function testRejectsInvalidBaseUrl(string $rawUrl, string $expectedMessagePart): void
    {
        try {
            AppConfig::normalizeBaseUrl($rawUrl);
            self::fail(sprintf('Expected InvalidArgumentException for "%s".', $rawUrl));
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString($expectedMessagePart, $e->getMessage());
        }

        try {
            new AppConfig('/srv/phrame', 'memory://', '/srv/phrame/config/sync', baseUrl: $rawUrl);
            self::fail(sprintf('Expected constructor InvalidArgumentException for "%s".', $rawUrl));
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString($expectedMessagePart, $e->getMessage());
        }

        if (trim($rawUrl) !== '') {
            $this->expectException(InvalidArgumentException::class);
            $this->expectExceptionMessage($expectedMessagePart);
            AppConfig::fromEnvironment('/srv/phrame', ['PHRAME_BASE_URL' => $rawUrl]);
        }
    }

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function validHttpPortProvider(): iterable
    {
        yield 'minimum port 1' => ['1', 1];
        yield 'maximum port 65535' => ['65535', 65535];
        yield 'trimmed port' => [' 8090 ', 8090];
    }

    #[DataProvider('validHttpPortProvider')]
    public function testAcceptsValidHttpPortBoundaries(string $rawPort, int $expectedPort): void
    {
        $config = AppConfig::fromEnvironment('/srv/phrame', ['PHRAME_HTTP_PORT' => $rawPort]);

        self::assertSame($expectedPort, $config->httpPort);
        self::assertSame(sprintf('http://127.0.0.1:%d', $expectedPort), $config->resolvedBaseUrl());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidHttpPortEnvProvider(): iterable
    {
        yield 'zero' => ['0'];
        yield 'above 65535' => ['70000'];
        yield 'boundary 65536' => ['65536'];
        yield 'non-numeric' => ['abc'];
        yield 'negative' => ['-1'];
        yield 'float' => ['80.5'];
    }

    #[DataProvider('invalidHttpPortEnvProvider')]
    public function testRejectsInvalidHttpPortFromEnvironment(string $rawPort): void
    {
        $this->expectException(InvalidArgumentException::class);
        AppConfig::fromEnvironment('/srv/phrame', ['PHRAME_HTTP_PORT' => $rawPort]);
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function invalidHttpPortConstructorProvider(): iterable
    {
        yield 'zero' => [0];
        yield 'negative' => [-1];
        yield 'above 65535' => [65536];
    }

    #[DataProvider('invalidHttpPortConstructorProvider')]
    public function testConstructorRejectsOutOfRangeHttpPort(int $port): void
    {
        $this->expectException(InvalidArgumentException::class);
        new AppConfig('/srv/phrame', 'memory://', '/srv/phrame/config/sync', httpPort: $port);
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function sqliteDsnResolutionProvider(): iterable
    {
        yield 'relative sqlite:' => [
            '/srv/phrame',
            'sqlite:var/phrame.sqlite',
            'sqlite:/srv/phrame/var/phrame.sqlite',
        ];
        yield 'relative sqlite: with leading dot-slash' => [
            '/srv/phrame',
            'sqlite:./var/phrame.sqlite',
            'sqlite:/srv/phrame/var/phrame.sqlite',
        ];
        yield 'relative sqlite: with repeated dot-slash' => [
            '/srv/phrame',
            'sqlite:././var/phrame.sqlite',
            'sqlite:/srv/phrame/var/phrame.sqlite',
        ];
        yield 'relative sqlite: dot' => [
            '/srv/phrame',
            'sqlite:.',
            'sqlite:/srv/phrame',
        ];
        yield 'relative sqlite: dot-slash only' => [
            '/srv/phrame',
            'sqlite:./',
            'sqlite:/srv/phrame',
        ];
        yield 'relative sqlite:///' => [
            '/srv/phrame',
            'sqlite:///var/phrame.sqlite',
            'sqlite:////srv/phrame/var/phrame.sqlite',
        ];
        yield 'relative sqlite://localhost/' => [
            '/srv/phrame',
            'sqlite://localhost/var/phrame.sqlite',
            'sqlite://localhost//srv/phrame/var/phrame.sqlite',
        ];
        yield 'relative sqlite://LOCALHOST/ preserves authority casing' => [
            '/srv/phrame',
            'sqlite://LOCALHOST/var/phrame.sqlite',
            'sqlite://LOCALHOST//srv/phrame/var/phrame.sqlite',
        ];
        yield 'relative sqlite3: with query string' => [
            '/srv/phrame',
            'sqlite3:var/phrame.sqlite?mode=ro',
            'sqlite3:/srv/phrame/var/phrame.sqlite?mode=ro',
        ];
        yield 'relative pdo-sqlite: with query string' => [
            '/srv/phrame',
            'pdo-sqlite:///var/phrame.sqlite?mode=ro&cache=shared',
            'pdo-sqlite:////srv/phrame/var/phrame.sqlite?mode=ro&cache=shared',
        ];
        yield 'relative pdo_sqlite:' => [
            '/srv/phrame',
            'pdo_sqlite:var/phrame.sqlite',
            'pdo_sqlite:/srv/phrame/var/phrame.sqlite',
        ];
        yield 'relative uppercase SQLITE:' => [
            '/srv/phrame',
            'SQLITE:var/phrame.sqlite',
            'SQLITE:/srv/phrame/var/phrame.sqlite',
        ];
        yield 'relative percent-encoded sqlite with query' => [
            '/srv/phrame',
            'sqlite:var/my%20dir/phrame.sqlite?mode=ro',
            'sqlite:/srv/phrame/var/my%20dir/phrame.sqlite?mode=ro',
        ];
        yield 'relative sqlite with root slash projectRoot' => [
            '/',
            'sqlite:var/phrame.sqlite',
            'sqlite:/var/phrame.sqlite',
        ];
        yield 'absolute sqlite:/ unchanged' => [
            '/srv/phrame',
            'sqlite:/abs/var/phrame.sqlite',
            'sqlite:/abs/var/phrame.sqlite',
        ];
        yield 'absolute sqlite://// unchanged' => [
            '/srv/phrame',
            'sqlite:////abs/var/phrame.sqlite?mode=ro',
            'sqlite:////abs/var/phrame.sqlite?mode=ro',
        ];
        yield 'absolute sqlite://localhost// unchanged' => [
            '/srv/phrame',
            'sqlite://localhost//abs/var/phrame.sqlite',
            'sqlite://localhost//abs/var/phrame.sqlite',
        ];
        yield 'absolute percent-encoded leading slash unchanged' => [
            '/srv/phrame',
            'sqlite:%2Fabs%2Fphrame.sqlite',
            'sqlite:%2Fabs%2Fphrame.sqlite',
        ];
        yield 'absolute windows drive backslash unchanged' => [
            '/srv/phrame',
            'sqlite:C:\data\phrame.sqlite',
            'sqlite:C:\data\phrame.sqlite',
        ];
        yield 'absolute windows drive slash unchanged' => [
            '/srv/phrame',
            'sqlite:C:/data/phrame.sqlite',
            'sqlite:C:/data/phrame.sqlite',
        ];
        yield 'absolute unc path unchanged' => [
            '/srv/phrame',
            'sqlite:\\\\server\\share\\phrame.sqlite',
            'sqlite:\\\\server\\share\\phrame.sqlite',
        ];
        yield 'in-memory sqlite::memory: unchanged' => [
            '/srv/phrame',
            'sqlite::memory:',
            'sqlite::memory:',
        ];
        yield 'in-memory sqlite:///:memory: unchanged' => [
            '/srv/phrame',
            'sqlite:///:memory:?cache=shared',
            'sqlite:///:memory:?cache=shared',
        ];
        yield 'in-memory sqlite://localhost/:memory: unchanged' => [
            '/srv/phrame',
            'sqlite://localhost/:memory:',
            'sqlite://localhost/:memory:',
        ];
        yield 'empty sqlite path unchanged' => [
            '/srv/phrame',
            'sqlite:',
            'sqlite:',
        ];
        yield 'non-sqlite memory:// unchanged' => [
            '/srv/phrame',
            'memory://',
            'memory://',
        ];
        yield 'non-sqlite pgsql:// unchanged' => [
            '/srv/phrame',
            'pgsql://user:pass@localhost:5432/phrame',
            'pgsql://user:pass@localhost:5432/phrame',
        ];
        yield 'non-sqlite mysql:// unchanged' => [
            '/srv/phrame',
            'mysql://user:pass@127.0.0.1:3306/phrame',
            'mysql://user:pass@127.0.0.1:3306/phrame',
        ];
    }

    #[DataProvider('sqliteDsnResolutionProvider')]
    public function testFromEnvironmentResolvesRelativeSqliteDsnsAndPreservesOthers(
        string $projectRoot,
        string $rawDsn,
        string $expectedDsn,
    ): void {
        $config = AppConfig::fromEnvironment($projectRoot, ['PHRAME_DSN' => $rawDsn]);

        self::assertSame($expectedDsn, $config->dsn);
    }

    public function testFromEnvironmentResolvesRelativeDirectoryEnvVarsAgainstProjectRoot(): void
    {
        $config = AppConfig::fromEnvironment('/srv/phrame/', [
            'PHRAME_DSN' => 'memory://',
            'PHRAME_CONFIG_SYNC_DIR' => 'config/custom-sync',
            'PHRAME_ADMIN_TEMPLATES_DIR' => './themes/admin/templates',
            'PHRAME_ADMIN_ASSETS_DIR' => 'themes/admin/assets',
            'PHRAME_SITE_TEMPLATES_DIR' => './themes/site/templates',
            'PHRAME_SITE_ASSETS_DIR' => '../shared/site-assets',
        ]);

        self::assertSame('/srv/phrame/config/custom-sync', $config->configSyncDir);
        self::assertSame('/srv/phrame/themes/admin/templates', $config->adminTemplatesDir);
        self::assertSame('/srv/phrame/themes/admin/assets', $config->adminAssetsDir);
        self::assertSame('/srv/phrame/themes/site/templates', $config->siteTemplatesDir);
        self::assertSame('/srv/phrame/../shared/site-assets', $config->siteAssetsDir);

        $rootConfig = AppConfig::fromEnvironment('/', [
            'PHRAME_DSN' => 'memory://',
            'PHRAME_CONFIG_SYNC_DIR' => 'config/custom-sync',
            'PHRAME_ADMIN_TEMPLATES_DIR' => '.',
        ]);
        self::assertSame('/config/custom-sync', $rootConfig->configSyncDir);
        self::assertSame('/', $rootConfig->adminTemplatesDir);
    }

    /**
     * @return iterable<string, array{string, ?string}>
     */
    public static function sqliteExtractFilePathProvider(): iterable
    {
        yield 'simple absolute' => ['sqlite:/srv/phrame/var/phrame.sqlite', '/srv/phrame/var/phrame.sqlite'];
        yield 'simple relative' => ['sqlite:var/phrame.sqlite', 'var/phrame.sqlite'];
        yield 'triple slash relative' => ['sqlite:///var/phrame.sqlite', 'var/phrame.sqlite'];
        yield 'quadruple slash absolute' => ['sqlite:////srv/phrame/var/phrame.sqlite', '/srv/phrame/var/phrame.sqlite'];
        yield 'localhost relative' => ['sqlite://localhost/var/phrame.sqlite', 'var/phrame.sqlite'];
        yield 'localhost absolute with query' => ['sqlite://localhost//srv/phrame/var/phrame.sqlite?mode=ro', '/srv/phrame/var/phrame.sqlite'];
        yield 'percent-encoded directory and filename' => ['sqlite:/srv/my%20app/var/my%20db.sqlite?mode=ro', '/srv/my app/var/my db.sqlite'];
        yield 'sqlite3 scheme' => ['sqlite3:/srv/var/phrame.sqlite', '/srv/var/phrame.sqlite'];
        yield 'pdo-sqlite scheme' => ['pdo-sqlite:///var/my%20dir/phrame.sqlite', 'var/my dir/phrame.sqlite'];
        yield 'pdo_sqlite scheme' => ['pdo_sqlite:/srv/var/phrame.sqlite', '/srv/var/phrame.sqlite'];
        yield 'trimmed whitespace' => ['  sqlite:/srv/var/phrame.sqlite  ', '/srv/var/phrame.sqlite'];
        yield 'in-memory colon' => ['sqlite::memory:', null];
        yield 'in-memory triple slash' => ['sqlite:///:memory:?cache=shared', null];
        yield 'in-memory localhost' => ['sqlite://localhost/:memory:', null];
        yield 'empty path' => ['sqlite:', null];
        yield 'empty triple slash path' => ['sqlite:///', null];
        yield 'non-sqlite memory' => ['memory://', null];
        yield 'non-sqlite postgres' => ['pgsql://user:pass@localhost/phrame', null];
    }

    #[DataProvider('sqliteExtractFilePathProvider')]
    public function testSqliteDsnExtractsDecodedFilePath(string $dsn, ?string $expected): void
    {
        self::assertSame($expected, SqliteDsn::extractFilePath($dsn));
    }

    public function testSqliteDsnIsAbsolutePathHandlesEmptyAndRelativePaths(): void
    {
        self::assertFalse(SqliteDsn::isAbsolutePath(''));
        self::assertFalse(SqliteDsn::isAbsolutePath('var/phrame.sqlite'));
        self::assertFalse(SqliteDsn::isAbsolutePath('./var/phrame.sqlite'));
        self::assertTrue(SqliteDsn::isAbsolutePath('/var/phrame.sqlite'));
        self::assertTrue(SqliteDsn::isAbsolutePath('\\server\\share'));
        self::assertTrue(SqliteDsn::isAbsolutePath('C:\\data\\phrame.sqlite'));
        self::assertTrue(SqliteDsn::isAbsolutePath('d:/data/phrame.sqlite'));
    }

    public function testSqliteDsnMarksDsnParametersAsSensitive(): void
    {
        foreach (['resolveRelativePath', 'extractFilePath', 'parse'] as $methodName) {
            $method = new ReflectionMethod(SqliteDsn::class, $methodName);
            $parameters = $method->getParameters();
            self::assertNotEmpty($parameters);
            self::assertSame('dsn', $parameters[0]->getName());
            self::assertNotEmpty(
                $parameters[0]->getAttributes(SensitiveParameter::class),
                sprintf('Expected #[SensitiveParameter] on SqliteDsn::%s($dsn).', $methodName),
            );
        }
    }

    public function testLoggingOverridesFromEnvironment(): void
    {
        $config = AppConfig::fromEnvironment('/srv/phrame/', [
            'PHRAME_DEBUG' => '1',
            'PHRAME_LOG_SINKS' => ' stderr , file , db , stderr ',
            'PHRAME_LOG_LEVEL' => ' ERROR ',
            'PHRAME_LOG_FORMAT' => ' JSON ',
            'PHRAME_LOG_DIR' => '  storage/logs  ',
            'PHRAME_LOG_MAX_FILES' => ' 30 ',
            'PHRAME_LOG_FINGERS_CROSSED' => '1',
            'PHRAME_LOG_DB_LEVEL' => ' critical ',
            'PHRAME_LOG_DB_MAX_ROWS' => ' 25000 ',
            'PHRAME_LOG_REGISTER_ERROR_HANDLERS' => '0',
        ]);

        $logging = $config->loggingConfig();
        self::assertSame([LogSink::Stderr, LogSink::File, LogSink::Db], $logging->sinks);
        self::assertSame(Level::Error, $logging->level);
        self::assertSame(LogFormat::Json, $logging->format);
        self::assertTrue($logging->debug);
        self::assertSame('/srv/phrame/storage/logs', $logging->logDir);
        self::assertSame('/srv/phrame/public', $logging->publicDir);
        self::assertSame(30, $logging->maxFiles);
        self::assertTrue($logging->fingersCrossed);
        self::assertSame(Level::Critical, $logging->dbLevel);
        self::assertSame(25000, $logging->dbMaxRows);
        self::assertFalse($logging->registerErrorHandlers);

        $siblingPublicName = AppConfig::fromEnvironment('/srv/phrame', [
            'PHRAME_LOG_SINKS' => 'stderr,file',
            'PHRAME_LOG_FORMAT' => 'line',
            'PHRAME_LOG_DIR' => 'public-logs',
        ]);
        self::assertSame('/srv/phrame/public-logs', $siblingPublicName->loggingConfig()->logDir);
        self::assertSame(LogFormat::Line, $siblingPublicName->loggingConfig()->format);

        $absoluteLogDir = AppConfig::fromEnvironment('/srv/phrame', [
            'PHRAME_LOG_DIR' => '/var/log/phramecms',
        ]);
        self::assertSame('/var/log/phramecms', $absoluteLogDir->loggingConfig()->logDir);
    }

    #[DataProvider('debugFlagProvider')]
    public function testLogFingersCrossedBooleanParsing(string $rawValue, bool $expected): void
    {
        $config = AppConfig::fromEnvironment('/srv/phrame', ['PHRAME_LOG_FINGERS_CROSSED' => $rawValue]);

        self::assertSame($expected, $config->loggingConfig()->fingersCrossed);
    }

    #[DataProvider('discoverComposerModulesFlagProvider')]
    public function testLogRegisterErrorHandlersBooleanParsing(string $rawValue, bool $expected): void
    {
        $config = AppConfig::fromEnvironment('/srv/phrame', ['PHRAME_LOG_REGISTER_ERROR_HANDLERS' => $rawValue]);

        self::assertSame($expected, $config->loggingConfig()->registerErrorHandlers);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function invalidLogSinksProvider(): iterable
    {
        yield 'stdout alone' => ['stdout', 'stdout'];
        yield 'STDOUT uppercase' => ['STDOUT', 'stdout'];
        yield 'stderr plus stdout' => ['stderr, stdout', 'stdout'];
        yield 'unknown sink' => ['kafka', 'Unknown log sink'];
        yield 'mixed valid and unknown' => ['stderr,papertrail', 'Unknown log sink'];
        yield 'commas only' => [', ,', 'At least one log sink'];
    }

    #[DataProvider('invalidLogSinksProvider')]
    public function testRejectsInvalidLogSinks(string $rawSinks, string $expectedMessage): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($expectedMessage);

        AppConfig::fromEnvironment('/srv/phrame', ['PHRAME_LOG_SINKS' => $rawSinks]);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidLogLevelProvider(): iterable
    {
        yield 'verbose' => ['verbose'];
        yield 'warn abbreviation' => ['warn'];
        yield 'fatal' => ['fatal'];
        yield 'numeric' => ['200'];
    }

    #[DataProvider('invalidLogLevelProvider')]
    public function testRejectsInvalidLogLevel(string $rawLevel): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid PSR-3 log level');

        AppConfig::fromEnvironment('/srv/phrame', ['PHRAME_LOG_LEVEL' => $rawLevel]);
    }

    #[DataProvider('invalidLogLevelProvider')]
    public function testRejectsInvalidLogDbLevel(string $rawLevel): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid PSR-3 log level');

        AppConfig::fromEnvironment('/srv/phrame', ['PHRAME_LOG_DB_LEVEL' => $rawLevel]);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidLogFormatProvider(): iterable
    {
        yield 'xml' => ['xml'];
        yield 'pretty' => ['pretty'];
        yield 'text' => ['text'];
    }

    #[DataProvider('invalidLogFormatProvider')]
    public function testRejectsInvalidLogFormat(string $rawFormat): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid log format');

        AppConfig::fromEnvironment('/srv/phrame', ['PHRAME_LOG_FORMAT' => $rawFormat]);
    }

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function validLogMaxFilesProvider(): iterable
    {
        yield 'min 1' => ['1', 1];
        yield 'max 365' => ['365', 365];
        yield 'trimmed' => [' 14 ', 14];
    }

    #[DataProvider('validLogMaxFilesProvider')]
    public function testAcceptsValidLogMaxFilesBoundaries(string $raw, int $expected): void
    {
        $config = AppConfig::fromEnvironment('/srv/phrame', ['PHRAME_LOG_MAX_FILES' => $raw]);

        self::assertSame($expected, $config->loggingConfig()->maxFiles);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidLogMaxFilesProvider(): iterable
    {
        yield 'zero' => ['0'];
        yield 'negative' => ['-1'];
        yield 'above max 366' => ['366'];
        yield 'non-numeric' => ['abc'];
        yield 'float' => ['7.5'];
    }

    #[DataProvider('invalidLogMaxFilesProvider')]
    public function testRejectsInvalidLogMaxFiles(string $raw): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('PHRAME_LOG_MAX_FILES');

        AppConfig::fromEnvironment('/srv/phrame', ['PHRAME_LOG_MAX_FILES' => $raw]);
    }

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function validLogDbMaxRowsProvider(): iterable
    {
        yield 'min 100' => ['100', 100];
        yield 'max 100000' => ['100000', 100_000];
        yield 'trimmed' => [' 2500 ', 2500];
    }

    #[DataProvider('validLogDbMaxRowsProvider')]
    public function testAcceptsValidLogDbMaxRowsBoundaries(string $raw, int $expected): void
    {
        $config = AppConfig::fromEnvironment('/srv/phrame', ['PHRAME_LOG_DB_MAX_ROWS' => $raw]);

        self::assertSame($expected, $config->loggingConfig()->dbMaxRows);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidLogDbMaxRowsProvider(): iterable
    {
        yield 'below min 99' => ['99'];
        yield 'zero' => ['0'];
        yield 'negative' => ['-10'];
        yield 'above max 100001' => ['100001'];
        yield 'non-numeric' => ['abc'];
        yield 'float' => ['100.5'];
    }

    #[DataProvider('invalidLogDbMaxRowsProvider')]
    public function testRejectsInvalidLogDbMaxRows(string $raw): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('PHRAME_LOG_DB_MAX_ROWS');

        AppConfig::fromEnvironment('/srv/phrame', ['PHRAME_LOG_DB_MAX_ROWS' => $raw]);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidLogDirProvider(): iterable
    {
        yield 'relative public' => ['public'];
        yield 'relative public subdir' => ['public/logs'];
        yield 'dot-slash public subdir' => ['./public/logs'];
        yield 'dot-dot traversal into public' => ['var/../public/logs'];
        yield 'deep dot-dot traversal into public' => ['var/log/../../public'];
        yield 'absolute project public' => ['/srv/phrame/public'];
        yield 'absolute project public subdir' => ['/srv/phrame/public/nested'];
        yield 'external public segment' => ['/tmp/other/public/logs'];
        yield 'null byte' => ["var/log\0bad"];
    }

    #[DataProvider('invalidLogDirProvider')]
    public function testRejectsLogDirInsidePublicWebrootOrMalformed(string $rawLogDir): void
    {
        $this->expectException(InvalidArgumentException::class);

        AppConfig::fromEnvironment('/srv/phrame', ['PHRAME_LOG_DIR' => $rawLogDir]);
    }

    public function testRejectsSymlinkedLogDirsPointingIntoPublicWebrootAndAllowsSafeSymlinks(): void
    {
        $tempRoot = sys_get_temp_dir() . '/phrame-config-logdir-' . bin2hex(random_bytes(8));
        $publicDir = $tempRoot . '/public';
        $varDir = $tempRoot . '/var';
        $safeExternalDir = $tempRoot . '/external-logs';
        $altRoot = $tempRoot . '/alt-site';
        $altWebroot = $altRoot . '/webroot';

        mkdir($publicDir, 0o775, true);
        mkdir($varDir, 0o775, true);
        mkdir($safeExternalDir, 0o775, true);
        mkdir($altWebroot, 0o775, true);

        $directLink = $varDir . '/link-to-public';
        $danglingRelLink = $varDir . '/dangling-rel';
        $danglingAbsLink = $varDir . '/dangling-abs';
        $safeLink = $varDir . '/safe-link';
        $altPublicLink = $altRoot . '/public';

        self::assertTrue(symlink($publicDir, $directLink));
        self::assertTrue(symlink('../public/future-logs', $danglingRelLink));
        self::assertTrue(symlink($publicDir . '/future-abs', $danglingAbsLink));
        self::assertTrue(symlink($safeExternalDir, $safeLink));
        self::assertTrue(symlink($altWebroot, $altPublicLink));

        try {
            foreach ([
                'var/link-to-public',
                'var/link-to-public/nested/sub',
                'var/dangling-rel',
                'var/dangling-rel/child',
                'var/dangling-abs',
            ] as $badLogDir) {
                try {
                    AppConfig::fromEnvironment($tempRoot, ['PHRAME_LOG_DIR' => $badLogDir]);
                    self::fail(sprintf('Expected symlinked logDir "%s" to be rejected.', $badLogDir));
                } catch (InvalidArgumentException $e) {
                    self::assertStringContainsString('public', strtolower($e->getMessage()));
                }
            }

            // Direct constructor also enforces symlink check against project publicDir
            try {
                new AppConfig(
                    projectRoot: $tempRoot,
                    dsn: 'memory://',
                    configSyncDir: $tempRoot . '/config/sync',
                    logging: new LoggingConfig(
                        sinks: [LogSink::File],
                        logDir: $directLink . '/nested',
                    ),
                );
                self::fail('Expected constructor to reject symlinked ancestor pointing into public/.');
            } catch (InvalidArgumentException $e) {
                self::assertStringContainsString('public', strtolower($e->getMessage()));
            }

            // Symlinked public/ directory pointing to webroot/ also blocks logs inside webroot/
            try {
                AppConfig::fromEnvironment($altRoot, ['PHRAME_LOG_DIR' => 'webroot/logs']);
                self::fail('Expected logDir inside symlinked public webroot target to be rejected.');
            } catch (InvalidArgumentException $e) {
                self::assertStringContainsString('public', strtolower($e->getMessage()));
            }

            // Safe symlink outside public/ is allowed cleanly
            $safeConfig = AppConfig::fromEnvironment($tempRoot, ['PHRAME_LOG_DIR' => 'var/safe-link/sub']);
            self::assertSame($safeLink . '/sub', $safeConfig->loggingConfig()->logDir);
        } finally {
            @unlink($directLink);
            @unlink($danglingRelLink);
            @unlink($danglingAbsLink);
            @unlink($safeLink);
            @unlink($altPublicLink);
            @rmdir($altWebroot);
            @rmdir($altRoot);
            @rmdir($safeExternalDir);
            @rmdir($varDir);
            @rmdir($publicDir);
            @rmdir($tempRoot);
        }
    }
}
