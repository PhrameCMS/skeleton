<?php

declare(strict_types=1);

namespace App;

use InvalidArgumentException;
use SensitiveParameter;

/**
 * Immutable application runtime configuration derived from environment variables.
 */
final readonly class AppConfig
{
    public const int DEFAULT_MCP_AUDIT_LIMIT = 100;
    public const int DEFAULT_HTTP_PORT = 8080;

    public ?string $baseUrl;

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
}
