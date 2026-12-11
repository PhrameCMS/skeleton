<?php

declare(strict_types=1);

namespace App;

use PhrameCms\Admin\AdminModule;
use PhrameCms\Api\ApiModule;
use PhrameCms\Cli\CliModule;
use PhrameCms\Config\ConfigModule;
use PhrameCms\Config\Contract\ConfigStorageInterface;
use PhrameCms\Config\Contract\SnapshotStoreInterface;
use PhrameCms\Config\Storage\DatabaseConfigStorage;
use PhrameCms\Config\Storage\DatabaseSnapshotStore;
use PhrameCms\Config\Storage\FileConfigStorage;
use PhrameCms\Core\Clock\SystemClock;
use PhrameCms\Core\Contract\ModuleInterface;
use PhrameCms\Core\Kernel;
use PhrameCms\Database\Contract\ConnectionInterface;
use PhrameCms\Database\DatabaseModule;
use PhrameCms\Entity\EntityModule;
use PhrameCms\Form\FormModule;
use PhrameCms\Mcp\McpModule;
use PhrameCms\Proposal\ProposalModule;
use PhrameCms\Routing\RoutingModule;
use PhrameCms\Theme\ThemeModule;
use PhrameCms\User\UserModule;
use Psr\Clock\ClockInterface;
use Psr\Container\ContainerInterface;
use RuntimeException;
use SensitiveParameter;

/**
 * Environment-driven Kernel factory for PhrameCMS skeleton applications.
 */
final class AppBootstrap
{
    /**
     * Boots the PhrameCMS Kernel with all 12 official modules, AppModule,
     * declaratively discovered modules (Composer `extra.phramecms.modules` and
     * `config/modules.php`), plus any explicit `$extraModules`.
     *
     * @param list<ModuleInterface> $extraModules
     */
    public static function boot(AppConfig $config, array $extraModules = []): Kernel
    {
        self::ensureSqliteParentDirectory($config->dsn);

        $builtInModules = [
            new DatabaseModule($config->dsn),
            new ConfigModule(
                storage: static fn(ContainerInterface $container): ConfigStorageInterface => new DatabaseConfigStorage(
                    connection: self::resolveConnection($container),
                    clock: self::resolveClock($container),
                ),
                snapshotStore: static fn(ContainerInterface $container): SnapshotStoreInterface => new DatabaseSnapshotStore(
                    connection: self::resolveConnection($container),
                    clock: self::resolveClock($container),
                ),
                syncStorage: new FileConfigStorage($config->configSyncDir),
            ),
            new RoutingModule(debug: $config->debug),
            new UserModule(),
            new EntityModule(),
            new ThemeModule(
                siteTemplateOverridePaths: $config->siteTemplatesDir !== null ? [$config->siteTemplatesDir] : [],
                siteAssetsOverrideDir: $config->siteAssetsDir,
                debug: $config->debug,
            ),
            new FormModule(),
            new ProposalModule(),
            new ApiModule(),
            new McpModule(auditDefaultLimit: $config->mcpAuditDefaultLimit),
            new CliModule(),
            new AdminModule(
                debug: $config->debug,
                secureCookie: $config->adminSecureCookie ? true : null,
                templateOverridePaths: $config->adminTemplatesDir !== null ? [$config->adminTemplatesDir] : [],
                assetsOverrideDir: $config->adminAssetsDir,
            ),
            new AppModule(
                defaultBaseUrl: $config->resolvedBaseUrl(),
                projectRoot: $config->projectRoot,
            ),
        ];

        $modules = ModuleDiscovery::discover($config, $builtInModules, $extraModules);

        $kernel = new Kernel($modules);
        $kernel->boot();

        return $kernel;
    }

    private static function ensureSqliteParentDirectory(#[SensitiveParameter] string $dsn): void
    {
        $path = self::extractSqliteFilePath($dsn);
        if ($path === null) {
            return;
        }

        $directory = dirname($path);
        if ($directory === '' || $directory === '.' || is_dir($directory)) {
            return;
        }

        if (!mkdir($directory, 0o775, true) && !is_dir($directory)) {
            throw new RuntimeException(sprintf('Failed to create SQLite database directory "%s".', $directory));
        }
    }

    private static function extractSqliteFilePath(#[SensitiveParameter] string $dsn): ?string
    {
        if (preg_match('/^(?:pdo[-_])?sqlite3?:(.*)$/i', trim($dsn), $matches) !== 1) {
            return null;
        }

        $rawPath = $matches[1];
        $queryPos = strpos($rawPath, '?');
        if ($queryPos !== false) {
            $rawPath = substr($rawPath, 0, $queryPos);
        }

        if (str_starts_with($rawPath, '///')) {
            $rawPath = substr($rawPath, 3);
        } elseif (str_starts_with($rawPath, '//localhost/')) {
            $rawPath = substr($rawPath, 12);
        }

        if ($rawPath === '' || $rawPath === ':memory:') {
            return null;
        }

        return $rawPath;
    }

    private static function resolveConnection(ContainerInterface $container): ConnectionInterface
    {
        $connection = $container->get(ConnectionInterface::class);
        if (!$connection instanceof ConnectionInterface) {
            throw new RuntimeException(sprintf(
                'Service "%s" must implement %s, got %s.',
                ConnectionInterface::class,
                ConnectionInterface::class,
                get_debug_type($connection),
            ));
        }

        return $connection;
    }

    private static function resolveClock(ContainerInterface $container): ClockInterface
    {
        if (!$container->has(ClockInterface::class)) {
            return new SystemClock();
        }

        $clock = $container->get(ClockInterface::class);
        if (!$clock instanceof ClockInterface) {
            throw new RuntimeException(sprintf(
                'Service "%s" must implement %s, got %s.',
                ClockInterface::class,
                ClockInterface::class,
                get_debug_type($clock),
            ));
        }

        return $clock;
    }
}
