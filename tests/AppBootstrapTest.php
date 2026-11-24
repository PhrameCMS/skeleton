<?php

declare(strict_types=1);

namespace App\Tests;

use App\AppBootstrap;
use App\AppConfig;
use App\AppModule;
use PhrameCms\Cli\CliApplication;
use PhrameCms\Config\ConfigModule;
use PhrameCms\Config\Contract\ConfigStorageInterface;
use PhrameCms\Config\Contract\SnapshotStoreInterface;
use PhrameCms\Config\Storage\DatabaseConfigStorage;
use PhrameCms\Config\Storage\DatabaseSnapshotStore;
use PhrameCms\Config\Storage\FileConfigStorage;
use PhrameCms\Core\Contract\ContainerBuilderInterface;
use PhrameCms\Core\Contract\ModuleInterface;
use PhrameCms\Core\Operation\OperationBus;
use PhrameCms\Mcp\Contract\McpServerInterface;
use PhrameCms\Routing\HttpKernel;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

final class AppBootstrapTest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/phrame-skeleton-boot-' . bin2hex(random_bytes(8));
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

    public function testBootsAllEightOfficialModulesOnMemoryConnection(): void
    {
        $config = new AppConfig(
            projectRoot: $this->tempDir,
            dsn: 'memory://',
            configSyncDir: $this->tempDir . '/config/sync',
            debug: true,
            mcpAuditDefaultLimit: 75,
        );

        $kernel = AppBootstrap::boot($config);

        self::assertTrue($kernel->isBooted());

        $moduleNames = array_map(
            static fn(ModuleInterface $module): string => $module->name(),
            $kernel->modules(),
        );

        self::assertCount(9, $moduleNames);
        foreach ([
            'phrame.database',
            'phrame.config',
            'phrame.routing',
            'phrame.user',
            'phrame.entity',
            'phrame.api',
            'phrame.mcp',
            'phrame.cli',
            'phrame.app',
        ] as $expectedModule) {
            self::assertContains($expectedModule, $moduleNames);
        }

        $container = $kernel->container();
        self::assertInstanceOf(HttpKernel::class, $container->get(HttpKernel::class));
        self::assertInstanceOf(CliApplication::class, $container->get(CliApplication::class));
        self::assertInstanceOf(OperationBus::class, $container->get(OperationBus::class));
        self::assertInstanceOf(McpServerInterface::class, $container->get(McpServerInterface::class));
        self::assertInstanceOf(DatabaseConfigStorage::class, $container->get(ConfigStorageInterface::class));
        self::assertInstanceOf(DatabaseSnapshotStore::class, $container->get(SnapshotStoreInterface::class));
        self::assertInstanceOf(FileConfigStorage::class, $container->get(ConfigModule::SYNC_STORAGE_SERVICE));
    }

    public function testBootsExtraModulesAlongsideOfficialModules(): void
    {
        $extraModule = new class implements ModuleInterface {
            public function name(): string
            {
                return 'app.test_extra';
            }

            /** @return list<string> */
            public function dependencies(): array
            {
                return ['phrame.cli'];
            }

            public function register(ContainerBuilderInterface $builder): void
            {
                $builder->singleton('app.test_marker', static fn(): string => 'registered');
            }

            public function boot(ContainerInterface $container): void {}
        };

        $config = AppConfig::fromEnvironment($this->tempDir, ['PHRAME_DSN' => 'memory://']);
        $kernel = AppBootstrap::boot($config, [$extraModule]);

        self::assertSame('registered', $kernel->container()->get('app.test_marker'));
        self::assertCount(10, $kernel->modules());
    }

    public function testCreatesParentDirectoryAndBootsOnFileSqliteWhenExtensionLoaded(): void
    {
        if (!extension_loaded('pdo_sqlite')) {
            self::markTestSkipped('ext-pdo_sqlite is not loaded in this PHP environment.');
        }

        $nestedDbPath = $this->tempDir . '/nested/var/phrame.sqlite';
        $config = new AppConfig(
            projectRoot: $this->tempDir,
            dsn: 'sqlite:' . $nestedDbPath,
            configSyncDir: $this->tempDir . '/config/sync',
        );

        self::assertDirectoryDoesNotExist(dirname($nestedDbPath));

        $kernel = AppBootstrap::boot($config);

        self::assertTrue($kernel->isBooted());
        self::assertDirectoryExists(dirname($nestedDbPath));
        self::assertFileExists($nestedDbPath);
        self::assertInstanceOf(HttpKernel::class, $kernel->container()->get(HttpKernel::class));
    }

    public function testBootsOnInMemorySqliteWhenExtensionLoaded(): void
    {
        if (!extension_loaded('pdo_sqlite')) {
            self::markTestSkipped('ext-pdo_sqlite is not loaded in this PHP environment.');
        }

        $config = new AppConfig(
            projectRoot: $this->tempDir,
            dsn: 'sqlite::memory:',
            configSyncDir: $this->tempDir . '/config/sync',
        );

        $kernel = AppBootstrap::boot($config);

        self::assertTrue($kernel->isBooted());
        self::assertDirectoryDoesNotExist($this->tempDir . '/var');
    }

    public function testAppModuleMetadataAndDependencies(): void
    {
        $module = new AppModule();

        self::assertSame('phrame.app', $module->name());
        self::assertSame([
            'phrame.database',
            'phrame.config',
            'phrame.user',
            'phrame.entity',
            'phrame.cli',
        ], $module->dependencies());
    }
}
