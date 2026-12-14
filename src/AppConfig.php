<?php

declare(strict_types=1);

namespace App;

use InvalidArgumentException;
use Monolog\Level;
use PhrameCms\Logging\Config\LogFormat;
use PhrameCms\Logging\Config\LoggingConfig;
use PhrameCms\Logging\Config\LogSink;
use SensitiveParameter;

/**
 * Immutable application runtime configuration derived from environment variables.
 */
final readonly class AppConfig
{
    public const int DEFAULT_MCP_AUDIT_LIMIT = 100;
    public const int DEFAULT_HTTP_PORT = 8080;

    /** @var list<LogSink> */
    public const array DEFAULT_LOG_SINKS = [LogSink::Stderr, LogSink::File];

    public ?string $baseUrl;
    public LoggingConfig $logging;

    public function __construct(
        public string $projectRoot,
        #[SensitiveParameter]
        public string $dsn,
        public string $configSyncDir,
        public bool $debug = false,
        public int $mcpAuditDefaultLimit = self::DEFAULT_MCP_AUDIT_LIMIT,
        public bool $adminSecureCookie = false,
        public ?string $adminTemplatesDir = null,
        public ?string $adminAssetsDir = null,
        public bool $discoverComposerModules = true,
        ?string $baseUrl = null,
        public int $httpPort = self::DEFAULT_HTTP_PORT,
        public ?string $siteTemplatesDir = null,
        public ?string $siteAssetsDir = null,
        ?LoggingConfig $logging = null,
        public bool $auditReads = false,
    ) {
        if (trim($this->projectRoot) === '') {
            throw new InvalidArgumentException('Project root path cannot be empty.');
        }

        if (trim($this->dsn) === '') {
            throw new InvalidArgumentException('Database DSN cannot be empty.');
        }

        if (trim($this->configSyncDir) === '') {
            throw new InvalidArgumentException('Configuration sync directory cannot be empty.');
        }

        if ($this->mcpAuditDefaultLimit < 1) {
            throw new InvalidArgumentException(sprintf(
                'MCP audit default limit must be at least 1, got %d.',
                $this->mcpAuditDefaultLimit,
            ));
        }

        if ($this->adminTemplatesDir !== null && trim($this->adminTemplatesDir) === '') {
            throw new InvalidArgumentException('Admin templates override directory cannot be empty.');
        }

        if ($this->adminAssetsDir !== null && trim($this->adminAssetsDir) === '') {
            throw new InvalidArgumentException('Admin assets override directory cannot be empty.');
        }

        if ($this->siteTemplatesDir !== null && trim($this->siteTemplatesDir) === '') {
            throw new InvalidArgumentException('Site templates override directory cannot be empty.');
        }

        if ($this->siteAssetsDir !== null && trim($this->siteAssetsDir) === '') {
            throw new InvalidArgumentException('Site assets override directory cannot be empty.');
        }

        if ($this->httpPort < 1 || $this->httpPort > 65535) {
            throw new InvalidArgumentException(sprintf(
                'HTTP port must be between 1 and 65535, got %d.',
                $this->httpPort,
            ));
        }

        $this->baseUrl = $baseUrl !== null ? self::normalizeBaseUrl($baseUrl) : null;

        $normalizedRoot = self::normalizeRoot($this->projectRoot);
        $pathPrefix = $normalizedRoot === '/' ? '' : $normalizedRoot;
        $publicDir = $pathPrefix . '/public';

        $this->logging = $logging ?? new LoggingConfig(
            sinks: self::DEFAULT_LOG_SINKS,
            level: $this->debug ? Level::Debug : Level::Info,
            format: LogFormat::Auto,
            debug: $this->debug,
            logDir: $pathPrefix . '/var/log',
            maxFiles: LoggingConfig::DEFAULT_MAX_FILES,
            fingersCrossed: false,
            dbLevel: Level::Warning,
            dbMaxRows: LoggingConfig::DEFAULT_DB_MAX_ROWS,
            registerErrorHandlers: true,
            publicDir: $publicDir,
        );
        self::assertLogDirOutsidePublic($this->logging, $publicDir);
    }

    public function loggingConfig(): LoggingConfig
    {
        return $this->logging;
    }

    public function resolvedBaseUrl(): string
    {
        return $this->baseUrl ?? sprintf('http://127.0.0.1:%d', $this->httpPort);
    }

    /**
     * Builds an AppConfig instance from a project root path and environment map.
     *
     * @param array<string, string> $env
     */
    public static function fromEnvironment(
        string $projectRoot,
        #[SensitiveParameter]
        array $env = [],
    ): self {
        $normalizedRoot = self::normalizeRoot($projectRoot);
        $pathPrefix = $normalizedRoot === '/' ? '' : $normalizedRoot;

        $rawDsn = isset($env['PHRAME_DSN']) ? trim($env['PHRAME_DSN']) : '';
        $dsn = $rawDsn !== ''
            ? SqliteDsn::resolveRelativePath($rawDsn, $normalizedRoot)
            : 'sqlite:' . $pathPrefix . '/var/phrame.sqlite';

        $rawSyncDir = isset($env['PHRAME_CONFIG_SYNC_DIR']) ? trim($env['PHRAME_CONFIG_SYNC_DIR']) : '';
        $configSyncDir = $rawSyncDir !== ''
            ? self::resolveDirectoryPath($rawSyncDir, $normalizedRoot)
            : $pathPrefix . '/config/sync';

        $debug = self::parseBool($env['PHRAME_DEBUG'] ?? null);
        $auditReads = self::parseBool($env['PHRAME_AUDIT_READS'] ?? null);
        $adminSecureCookie = self::parseBool($env['PHRAME_ADMIN_SECURE_COOKIE'] ?? null);
        $discoverComposerModules = self::parseBool($env['PHRAME_DISCOVER_COMPOSER_MODULES'] ?? null, default: true);
        $adminTemplatesDir = self::resolveOptionalDirectory(
            $env['PHRAME_ADMIN_TEMPLATES_DIR'] ?? null,
            $pathPrefix . '/templates/admin',
            $normalizedRoot,
        );
        $adminAssetsDir = self::resolveOptionalDirectory(
            $env['PHRAME_ADMIN_ASSETS_DIR'] ?? null,
            $pathPrefix . '/assets/admin',
            $normalizedRoot,
        );
        $siteTemplatesDir = self::resolveOptionalDirectory(
            $env['PHRAME_SITE_TEMPLATES_DIR'] ?? null,
            $pathPrefix . '/templates/site',
            $normalizedRoot,
        );
        $siteAssetsDir = self::resolveOptionalDirectory(
            $env['PHRAME_SITE_ASSETS_DIR'] ?? null,
            $pathPrefix . '/assets/site',
            $normalizedRoot,
        );

        $mcpAuditDefaultLimit = self::DEFAULT_MCP_AUDIT_LIMIT;
        if (isset($env['PHRAME_MCP_AUDIT_DEFAULT_LIMIT']) && trim($env['PHRAME_MCP_AUDIT_DEFAULT_LIMIT']) !== '') {
            $rawLimit = trim($env['PHRAME_MCP_AUDIT_DEFAULT_LIMIT']);
            $parsedLimit = filter_var($rawLimit, FILTER_VALIDATE_INT);
            if ($parsedLimit === false || $parsedLimit < 1) {
                throw new InvalidArgumentException(sprintf(
                    'Invalid PHRAME_MCP_AUDIT_DEFAULT_LIMIT value "%s"; expected a positive integer.',
                    $rawLimit,
                ));
            }
            $mcpAuditDefaultLimit = $parsedLimit;
        }

        $baseUrl = null;
        if (isset($env['PHRAME_BASE_URL']) && trim($env['PHRAME_BASE_URL']) !== '') {
            $baseUrl = self::normalizeBaseUrl($env['PHRAME_BASE_URL']);
        }

        $httpPort = self::DEFAULT_HTTP_PORT;
        if (isset($env['PHRAME_HTTP_PORT']) && trim($env['PHRAME_HTTP_PORT']) !== '') {
            $rawPort = trim($env['PHRAME_HTTP_PORT']);
            $parsedPort = filter_var($rawPort, FILTER_VALIDATE_INT);
            if ($parsedPort === false || $parsedPort < 1 || $parsedPort > 65535) {
                throw new InvalidArgumentException(sprintf(
                    'Invalid PHRAME_HTTP_PORT value "%s"; expected an integer between 1 and 65535.',
                    $rawPort,
                ));
            }
            $httpPort = $parsedPort;
        }

        $logging = self::parseLoggingConfig($env, $normalizedRoot, $pathPrefix, $debug);

        return new self(
            projectRoot: $normalizedRoot,
            dsn: $dsn,
            configSyncDir: $configSyncDir,
            debug: $debug,
            mcpAuditDefaultLimit: $mcpAuditDefaultLimit,
            adminSecureCookie: $adminSecureCookie,
            adminTemplatesDir: $adminTemplatesDir,
            adminAssetsDir: $adminAssetsDir,
            discoverComposerModules: $discoverComposerModules,
            baseUrl: $baseUrl,
            httpPort: $httpPort,
            siteTemplatesDir: $siteTemplatesDir,
            siteAssetsDir: $siteAssetsDir,
            logging: $logging,
            auditReads: $auditReads,
        );
    }

    public static function normalizeBaseUrl(string $rawUrl): string
    {
        $trimmed = trim($rawUrl);
        if ($trimmed === '') {
            throw new InvalidArgumentException('Base URL cannot be empty.');
        }

        $parts = parse_url($trimmed);
        if (!is_array($parts)) {
            throw new InvalidArgumentException(sprintf(
                'Invalid base URL "%s"; malformed URL.',
                $trimmed,
            ));
        }

        $scheme = isset($parts['scheme']) ? strtolower($parts['scheme']) : '';
        $host = $parts['host'] ?? '';

        if (!in_array($scheme, ['http', 'https'], true) || $host === '') {
            throw new InvalidArgumentException(sprintf(
                'Invalid base URL "%s"; expected an http:// or https:// URL with a host.',
                $trimmed,
            ));
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new InvalidArgumentException(sprintf(
                'Invalid base URL "%s"; userinfo is not allowed.',
                $trimmed,
            ));
        }

        if (isset($parts['query']) || isset($parts['fragment'])) {
            throw new InvalidArgumentException(sprintf(
                'Invalid base URL "%s"; query strings and fragments are not allowed.',
                $trimmed,
            ));
        }

        return rtrim($trimmed, '/');
    }

    private static function resolveOptionalDirectory(
        ?string $envValue,
        string $defaultDirectory,
        string $normalizedRoot,
    ): ?string {
        if ($envValue !== null) {
            $trimmed = trim($envValue);
            if ($trimmed !== '') {
                return self::resolveDirectoryPath($trimmed, $normalizedRoot);
            }
        }

        return is_dir($defaultDirectory) ? $defaultDirectory : null;
    }

    private static function resolveDirectoryPath(string $path, string $normalizedRoot): string
    {
        if (SqliteDsn::isAbsolutePath($path)) {
            return $path;
        }

        return SqliteDsn::joinRelativePath($normalizedRoot, $path);
    }

    private static function normalizeRoot(string $projectRoot): string
    {
        $trimmed = trim($projectRoot);
        if ($trimmed === '') {
            throw new InvalidArgumentException('Project root path cannot be empty.');
        }

        if ($trimmed === '/') {
            return '/';
        }

        $normalized = rtrim($trimmed, "/\\");
        if ($normalized === '') {
            return '/';
        }

        return $normalized;
    }

    private static function parseBool(?string $value, bool $default = false): bool
    {
        if ($value === null) {
            return $default;
        }

        $normalized = strtolower(trim($value));
        if ($normalized === '') {
            return $default;
        }

        if (in_array($normalized, ['1', 'true', 'yes', 'on'], true)) {
            return true;
        }

        if (in_array($normalized, ['0', 'false', 'no', 'off'], true)) {
            return false;
        }

        return $default;
    }

    /**
     * @param array<string, string> $env
     */
    private static function parseLoggingConfig(
        #[SensitiveParameter]
        array $env,
        string $normalizedRoot,
        string $pathPrefix,
        bool $debug,
    ): LoggingConfig {
        $rawSinks = isset($env['PHRAME_LOG_SINKS']) ? trim($env['PHRAME_LOG_SINKS']) : '';
        $sinks = $rawSinks !== '' ? LoggingConfig::parseSinks($rawSinks) : self::DEFAULT_LOG_SINKS;

        $rawLevel = isset($env['PHRAME_LOG_LEVEL']) ? trim($env['PHRAME_LOG_LEVEL']) : '';
        $level = $rawLevel !== ''
            ? LoggingConfig::parseLevel($rawLevel)
            : ($debug ? Level::Debug : Level::Info);

        $rawFormat = isset($env['PHRAME_LOG_FORMAT']) ? trim($env['PHRAME_LOG_FORMAT']) : '';
        $format = $rawFormat !== '' ? LoggingConfig::parseFormat($rawFormat) : LogFormat::Auto;

        $rawLogDir = isset($env['PHRAME_LOG_DIR']) ? trim($env['PHRAME_LOG_DIR']) : '';
        $logDir = $rawLogDir !== ''
            ? self::resolveDirectoryPath($rawLogDir, $normalizedRoot)
            : $pathPrefix . '/var/log';

        $maxFiles = self::parseIntRange(
            $env['PHRAME_LOG_MAX_FILES'] ?? null,
            'PHRAME_LOG_MAX_FILES',
            LoggingConfig::DEFAULT_MAX_FILES,
            LoggingConfig::MIN_MAX_FILES,
            LoggingConfig::MAX_MAX_FILES,
        );

        $fingersCrossed = self::parseBool($env['PHRAME_LOG_FINGERS_CROSSED'] ?? null);

        $rawDbLevel = isset($env['PHRAME_LOG_DB_LEVEL']) ? trim($env['PHRAME_LOG_DB_LEVEL']) : '';
        $dbLevel = $rawDbLevel !== '' ? LoggingConfig::parseLevel($rawDbLevel) : Level::Warning;

        $dbMaxRows = self::parseIntRange(
            $env['PHRAME_LOG_DB_MAX_ROWS'] ?? null,
            'PHRAME_LOG_DB_MAX_ROWS',
            LoggingConfig::DEFAULT_DB_MAX_ROWS,
            LoggingConfig::MIN_DB_MAX_ROWS,
            LoggingConfig::MAX_DB_MAX_ROWS,
        );

        $registerErrorHandlers = self::parseBool($env['PHRAME_LOG_REGISTER_ERROR_HANDLERS'] ?? null, default: true);

        return new LoggingConfig(
            sinks: $sinks,
            level: $level,
            format: $format,
            debug: $debug,
            logDir: $logDir,
            maxFiles: $maxFiles,
            fingersCrossed: $fingersCrossed,
            dbLevel: $dbLevel,
            dbMaxRows: $dbMaxRows,
            registerErrorHandlers: $registerErrorHandlers,
            publicDir: $pathPrefix . '/public',
        );
    }

    private static function parseIntRange(
        ?string $rawValue,
        string $envName,
        int $default,
        int $min,
        int $max,
    ): int {
        if ($rawValue === null || trim($rawValue) === '') {
            return $default;
        }

        $trimmed = trim($rawValue);
        $parsed = filter_var($trimmed, FILTER_VALIDATE_INT);
        if ($parsed === false || $parsed < $min || $parsed > $max) {
            throw new InvalidArgumentException(sprintf(
                'Invalid %s value "%s"; expected an integer between %d and %d.',
                $envName,
                $trimmed,
                $min,
                $max,
            ));
        }

        return $parsed;
    }

    private static function assertLogDirOutsidePublic(LoggingConfig $logging, string $publicDir): void
    {
        if ($logging->logDir === null) {
            return;
        }

        // Re-run LoggingConfig normalization and public-webroot checks on symlink-resolved paths.
        new LoggingConfig(
            sinks: [LogSink::Null],
            logDir: self::resolvePathThroughSymlinks($logging->logDir),
            publicDir: self::resolvePathThroughSymlinks($publicDir),
        );
    }

    private static function resolvePathThroughSymlinks(string $path): string
    {
        $real = realpath($path);
        if ($real !== false) {
            return $real;
        }

        $probe = $path;
        $suffix = [];

        while (($parent = dirname($probe)) !== $probe) {
            if (is_link($probe)) {
                $linkTarget = readlink($probe);
                if ($linkTarget !== false) {
                    $baseDir = realpath($parent) ?: $parent;
                    $resolvedTarget = SqliteDsn::isAbsolutePath($linkTarget)
                        ? $linkTarget
                        : SqliteDsn::joinRelativePath($baseDir, $linkTarget);

                    return $suffix === []
                        ? $resolvedTarget
                        : rtrim($resolvedTarget, '/') . '/' . implode('/', array_reverse($suffix));
                }
            }

            $suffix[] = basename($probe);
            $probe = $parent;

            $realParent = realpath($probe);
            if ($realParent !== false) {
                return rtrim($realParent, '/') . '/' . implode('/', array_reverse($suffix));
            }
        }

        return $path;
    }
}
