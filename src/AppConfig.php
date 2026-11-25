<?php

declare(strict_types=1);

namespace App;

use InvalidArgumentException;

/**
 * Immutable application runtime configuration derived from environment variables.
 */
final readonly class AppConfig
{
    public const int DEFAULT_MCP_AUDIT_LIMIT = 100;

    public function __construct(
        public string $projectRoot,
        public string $dsn,
        public string $configSyncDir,
        public bool $debug = false,
        public int $mcpAuditDefaultLimit = self::DEFAULT_MCP_AUDIT_LIMIT,
        public bool $adminSecureCookie = false,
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
    }

    /**
     * Builds an AppConfig instance from a project root path and environment map.
     *
     * @param array<string, string> $env
     */
    public static function fromEnvironment(string $projectRoot, array $env = []): self
    {
        $normalizedRoot = self::normalizeRoot($projectRoot);
        $pathPrefix = $normalizedRoot === '/' ? '' : $normalizedRoot;

        $rawDsn = isset($env['PHRAME_DSN']) ? trim($env['PHRAME_DSN']) : '';
        $dsn = $rawDsn !== '' ? $rawDsn : 'sqlite:' . $pathPrefix . '/var/phrame.sqlite';

        $rawSyncDir = isset($env['PHRAME_CONFIG_SYNC_DIR']) ? trim($env['PHRAME_CONFIG_SYNC_DIR']) : '';
        $configSyncDir = $rawSyncDir !== '' ? $rawSyncDir : $pathPrefix . '/config/sync';

        $debug = self::parseBool($env['PHRAME_DEBUG'] ?? null);
        $adminSecureCookie = self::parseBool($env['PHRAME_ADMIN_SECURE_COOKIE'] ?? null);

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

        return new self(
            projectRoot: $normalizedRoot,
            dsn: $dsn,
            configSyncDir: $configSyncDir,
            debug: $debug,
            mcpAuditDefaultLimit: $mcpAuditDefaultLimit,
            adminSecureCookie: $adminSecureCookie,
        );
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

    private static function parseBool(?string $value): bool
    {
        if ($value === null) {
            return false;
        }

        return in_array(strtolower(trim($value)), ['1', 'true', 'yes', 'on'], true);
    }
}
