<?php

declare(strict_types=1);

namespace App\Tests;

use App\AppBootstrap;
use App\AppConfig;
use App\ModuleDiscovery;
use App\Tests\Fixtures\AbstractInvalidModule;
use App\Tests\Fixtures\ConfigurableNameModule;
use App\Tests\Fixtures\ConflictingNameModule;
use App\Tests\Fixtures\FullStackCustomModule;
use App\Tests\Fixtures\NotAModuleClass;
use App\Tests\Fixtures\SecondaryCustomModule;
use Composer\Autoload\ClassLoader;
use PhrameCms\Core\Contract\ModuleInterface;
use PhrameCms\Database\DatabaseModule;
use PhrameCms\Logging\Config\LoggingConfig;
use PhrameCms\Logging\Config\LogSink;
use PhrameCms\User\UserModule;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;

final class ModuleDiscoveryTest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/phrame-skeleton-discovery-' . bin2hex(random_bytes(8));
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

    public function testEmptyConfigModulesFileReturnsEmptyList(): void
    {
        $this->writeConfigModules("<?php\n\ndeclare(strict_types=1);\n\nreturn [];\n");

        self::assertSame([], ModuleDiscovery::loadConfigFile($this->tempDir . '/config/modules.php'));
    }

    public function testProjectRootConfigModulesExampleFileExistsAndReturnsEmptyList(): void
    {
        $examplePath = dirname(__DIR__) . '/config/modules.php.example';

        self::assertFileExists($examplePath);

        $raw = (static fn(string $file): mixed => require $file)($examplePath);
        self::assertSame([], $raw);
        self::assertSame([], ModuleDiscovery::loadConfigFile($examplePath));
    }

    public function testProjectRootConfigModulesFileIsOptionalAndValidWhenPresent(): void
    {
        $configPath = dirname(__DIR__) . '/config/modules.php';

        if (!is_file($configPath)) {
            self::assertSame([], ModuleDiscovery::loadConfigFile($configPath));

            return;
        }

        $raw = (static fn(string $file): mixed => require $file)($configPath);
        self::assertIsArray($raw);
        self::assertTrue(array_is_list($raw));

        foreach ($raw as $entry) {
            self::assertTrue(
                $entry instanceof ModuleInterface
                || (is_string($entry) && trim($entry) !== '' && is_subclass_of(ltrim(trim($entry), '\\'), ModuleInterface::class)),
                'Each entry in config/modules.php must be a ModuleInterface instance or class-string.',
            );
        }

        $modules = ModuleDiscovery::loadConfigFile($configPath);
        self::assertTrue(array_is_list($modules));
        self::assertContainsOnlyInstancesOf(ModuleInterface::class, $modules);
    }

    public function testRootModulesDirectoryIsPsr4AutoloadedAndDiscoverable(): void
    {
        $projectRoot = dirname(__DIR__);
        $modulesDir = $projectRoot . '/modules';
        self::assertDirectoryExists($modulesDir);
        self::assertFileExists($modulesDir . '/.gitkeep');

        $composerRaw = file_get_contents($projectRoot . '/composer.json');
        self::assertIsString($composerRaw);
        $composerData = json_decode($composerRaw, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($composerData);
        self::assertIsArray($composerData['autoload'] ?? null);
        self::assertIsArray($composerData['autoload']['psr-4'] ?? null);
        self::assertSame('modules/', $composerData['autoload']['psr-4']['Modules\\'] ?? null);

        $loaders = ClassLoader::getRegisteredLoaders();
        self::assertNotEmpty($loaders);
        $mappedModulesDirs = [];
        foreach ($loaders as $loader) {
            $prefixes = $loader->getPrefixesPsr4();
            foreach ($prefixes['Modules\\'] ?? [] as $dir) {
                $resolved = realpath($dir);
                if ($resolved !== false) {
                    $mappedModulesDirs[] = $resolved;
                }
            }
        }
        $realModulesDir = realpath($modulesDir);
        self::assertIsString($realModulesDir);
        self::assertContains($realModulesDir, $mappedModulesDirs);

        // Verify a custom module placed under root modules/<Feature>/ is autoloaded via Modules\ and discovered cleanly.
        $suffix = bin2hex(random_bytes(6));
        $featureNamespace = 'TempDiscovery' . ucfirst($suffix);
        $featureDir = $modulesDir . '/' . $featureNamespace;
        $moduleFile = $featureDir . '/SampleModule.php';
        $fqcn = 'Modules\\' . $featureNamespace . '\\SampleModule';
        $moduleName = 'site.temp_' . $suffix;

        mkdir($featureDir, 0o775, true);
        try {
            file_put_contents(
                $moduleFile,
                sprintf(
                    <<<'PHP'
                    <?php

                    declare(strict_types=1);

                    namespace Modules\%s;

                    use PhrameCms\Core\Contract\ContainerBuilderInterface;
                    use PhrameCms\Core\Contract\ModuleInterface;
                    use Psr\Container\ContainerInterface;

                    final readonly class SampleModule implements ModuleInterface
                    {
                        public function name(): string
                        {
                            return '%s';
                        }

                        /** @return list<string> */
                        public function dependencies(): array
                        {
                            return [];
                        }

                        public function register(ContainerBuilderInterface $builder): void
                        {
                            $builder->singleton('%s.marker', static fn(): string => 'loaded-from-root-modules');
                        }

                        public function boot(ContainerInterface $container): void {}
                    }
                    PHP,
                    $featureNamespace,
                    $moduleName,
                    $moduleName,
                ),
            );

            $this->writeConfigModules(sprintf(
                "<?php\n\ndeclare(strict_types=1);\n\nreturn [\\%s::class];\n",
                $fqcn,
            ));

            $config = new AppConfig(
                projectRoot: $this->tempDir,
                dsn: 'memory://',
                configSyncDir: $this->tempDir . '/config/sync',
                discoverComposerModules: false,
                logging: new LoggingConfig(sinks: [LogSink::Null], registerErrorHandlers: false),
            );

            $kernel = AppBootstrap::boot($config);
            self::assertContains($moduleName, self::moduleNames($kernel->modules()));
            self::assertSame('loaded-from-root-modules', $kernel->container()->get($moduleName . '.marker'));
        } finally {
            if (is_file($moduleFile)) {
                unlink($moduleFile);
            }
            if (is_dir($featureDir)) {
                rmdir($featureDir);
            }
        }
    }

    public function testQualityToolingConfigurationCoversModulesAndModulesConfigExample(): void
    {
        $projectRoot = dirname(__DIR__);

        $composerRaw = file_get_contents($projectRoot . '/composer.json');
        self::assertIsString($composerRaw);
        $composerData = json_decode($composerRaw, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($composerData);
        self::assertIsArray($composerData['scripts'] ?? null);
        $lintScript = $composerData['scripts']['lint'] ?? null;
        self::assertIsString($lintScript);
        self::assertStringContainsString('modules', $lintScript);
        self::assertStringContainsString('config/modules.php.example', $lintScript);

        $phpstanNeon = file_get_contents($projectRoot . '/phpstan.neon.dist');
        self::assertIsString($phpstanNeon);
        self::assertMatchesRegularExpression('/^\s*-\s+modules\s*$/m', $phpstanNeon);
        self::assertMatchesRegularExpression('/^\s*-\s+config\s*$/m', $phpstanNeon);
        self::assertStringNotContainsString('config/modules.php', $phpstanNeon);

        $csFixer = file_get_contents($projectRoot . '/.php-cs-fixer.dist.php');
        self::assertIsString($csFixer);
        self::assertStringContainsString("'/modules'", $csFixer);
        self::assertStringContainsString("'/config'", $csFixer);
        self::assertStringContainsString("'/config/modules.php.example'", $csFixer);
    }

    public function testMissingFilesAreToleratedCleanly(): void
    {
        $config = new AppConfig(
            projectRoot: $this->tempDir,
            dsn: 'memory://',
            configSyncDir: $this->tempDir . '/config/sync',
        );

        self::assertSame([], ModuleDiscovery::loadConfigFile($this->tempDir . '/config/modules.php'));
        self::assertSame([], ModuleDiscovery::discoverComposerModules($this->tempDir . '/vendor/composer/installed.json'));
        self::assertSame([], ModuleDiscovery::discover($config));
    }

    public function testLoadsClassStringsAndInstancesFromConfigModulesFile(): void
    {
        $this->writeConfigModules(sprintf(
            <<<'PHP'
            <?php

            declare(strict_types=1);

            return [
                '\%s',
                new \%s('custom-configured'),
                new \%s('acme.one'),
                new \%s('acme.two'),
            ];
            PHP,
            SecondaryCustomModule::class,
            FullStackCustomModule::class,
            ConfigurableNameModule::class,
            ConfigurableNameModule::class,
        ));

        $modules = ModuleDiscovery::loadConfigFile($this->tempDir . '/config/modules.php');

        self::assertSame(
            ['acme.secondary', 'acme.widgets', 'acme.one', 'acme.two'],
            self::moduleNames($modules),
        );
        self::assertInstanceOf(FullStackCustomModule::class, $modules[1]);
        self::assertSame('custom-configured', $modules[1]->greeting);
    }

    public function testDiscoversComposerModulesSortedDeterministicallyByPackageName(): void
    {
        $this->writeInstalledJson([
            'packages' => [
                [
                    'name' => 'zebra/widgets',
                    'extra' => [
                        'phramecms' => [
                            'modules' => ['\\' . FullStackCustomModule::class],
                        ],
                    ],
                ],
                [
                    'name' => 'acme/no-extra',
                ],
                [
                    'name' => 'acme/other-extra',
                    'extra' => [
                        'phramecms' => [
                            'version' => '1.0',
                        ],
                    ],
                ],
                [
                    'name' => 'alpha/secondary',
                    'extra' => [
                        'phramecms' => [
                            'modules' => [SecondaryCustomModule::class],
                        ],
                    ],
                ],
            ],
        ]);

        $modules = ModuleDiscovery::discoverComposerModules($this->tempDir . '/vendor/composer/installed.json');

        // Sorted deterministically by package name: alpha/secondary before zebra/widgets
        self::assertSame(['acme.secondary', 'acme.widgets'], self::moduleNames($modules));
    }

    public function testDiscoversComposerModulesFromBarePackageListFormat(): void
    {
        $this->writeInstalledJson([
            [
                'name' => 'acme/secondary',
                'extra' => [
                    'phramecms' => [
                        'modules' => [SecondaryCustomModule::class],
                    ],
                ],
            ],
        ]);

        $modules = ModuleDiscovery::discoverComposerModules($this->tempDir . '/vendor/composer/installed.json');

        self::assertSame(['acme.secondary'], self::moduleNames($modules));
    }

    public function testDisablingComposerDiscoverySkipsInstalledJsonCompletely(): void
    {
        $installedPath = $this->tempDir . '/vendor/composer/installed.json';
        mkdir(dirname($installedPath), 0o775, true);
        file_put_contents($installedPath, '{not-valid-json');

        $this->writeConfigModules(sprintf(
            "<?php\n\ndeclare(strict_types=1);\n\nreturn [\\%s::class];\n",
            SecondaryCustomModule::class,
        ));

        $config = new AppConfig(
            projectRoot: $this->tempDir,
            dsn: 'memory://',
            configSyncDir: $this->tempDir . '/config/sync',
            discoverComposerModules: false,
        );

        $modules = ModuleDiscovery::discover($config);

        self::assertSame(['acme.secondary'], self::moduleNames($modules));
    }

    public function testExcludesBuiltInOfficialModulesBeforeInstantiation(): void
    {
        $this->writeInstalledJson([
            'packages' => [
                [
                    'name' => 'phramecms/database',
                    'extra' => [
                        'phramecms' => [
                            // DatabaseModule requires a constructor argument; must be skipped before instantiation
                            'modules' => [DatabaseModule::class],
                        ],
                    ],
                ],
                [
                    'name' => 'phramecms/user',
                    'extra' => [
                        'phramecms' => [
                            'modules' => [UserModule::class],
                        ],
                    ],
                ],
                [
                    'name' => 'acme/secondary',
                    'extra' => [
                        'phramecms' => [
                            'modules' => [SecondaryCustomModule::class],
                        ],
                    ],
                ],
            ],
        ]);

        $builtIns = [
            new DatabaseModule('memory://'),
            new UserModule(),
        ];

        $config = new AppConfig(
            projectRoot: $this->tempDir . '/',
            dsn: 'memory://',
            configSyncDir: $this->tempDir . '/config/sync',
        );

        $modules = ModuleDiscovery::discover($config, $builtIns);

        self::assertSame(['phrame.database', 'phrame.user', 'acme.secondary'], self::moduleNames($modules));
    }

    public function testDeduplicatesAcrossComposerConfigAndExtraModulesWithPrecedence(): void
    {
        // Composer declares both FullStackCustomModule (twice across packages) and SecondaryCustomModule
        $this->writeInstalledJson([
            'packages' => [
                [
                    'name' => 'acme/pkg-a',
                    'extra' => [
                        'phramecms' => [
                            'modules' => [
                                FullStackCustomModule::class,
                                SecondaryCustomModule::class,
                            ],
                        ],
                    ],
                ],
                [
                    'name' => 'acme/pkg-b',
                    'extra' => [
                        'phramecms' => [
                            'modules' => [
                                FullStackCustomModule::class,
                            ],
                        ],
                    ],
                ],
            ],
        ]);

        // config/modules.php configures FullStackCustomModule with a custom greeting and repeats it
        $this->writeConfigModules(sprintf(
            <<<'PHP'
            <?php

            declare(strict_types=1);

            return [
                new \%s('from-config'),
                \%s::class,
                new \%s('duplicate-config-instance'),
            ];
            PHP,
            FullStackCustomModule::class,
            FullStackCustomModule::class,
            FullStackCustomModule::class,
        ));

        $config = new AppConfig(
            projectRoot: $this->tempDir,
            dsn: 'memory://',
            configSyncDir: $this->tempDir . '/config/sync',
        );

        // Without $extraModules override, config/modules.php instance wins over Composer class-string
        $withConfigOverride = ModuleDiscovery::discover($config);
        self::assertSame(['acme.secondary', 'acme.widgets'], self::moduleNames($withConfigOverride));
        self::assertInstanceOf(FullStackCustomModule::class, $withConfigOverride[1]);
        self::assertSame('from-config', $withConfigOverride[1]->greeting);

        // With $extraModules override, explicit $extraModules instance wins over both config and Composer
        $withExtraOverride = ModuleDiscovery::discover(
            $config,
            extraModules: [new FullStackCustomModule('from-extra')],
        );
        self::assertSame(['acme.secondary', 'acme.widgets'], self::moduleNames($withExtraOverride));
        self::assertInstanceOf(FullStackCustomModule::class, $withExtraOverride[1]);
        self::assertSame('from-extra', $withExtraOverride[1]->greeting);
    }

    public function testFailsClearlyOnDifferentClassesWithDuplicateModuleName(): void
    {
        $this->writeInstalledJson([
            'packages' => [
                [
                    'name' => 'acme/conflicting',
                    'extra' => [
                        'phramecms' => [
                            'modules' => [ConflictingNameModule::class],
                        ],
                    ],
                ],
            ],
        ]);

        $this->writeConfigModules(sprintf(
            "<?php\n\ndeclare(strict_types=1);\n\nreturn [\\%s::class];\n",
            FullStackCustomModule::class,
        ));

        $config = new AppConfig(
            projectRoot: $this->tempDir,
            dsn: 'memory://',
            configSyncDir: $this->tempDir . '/config/sync',
        );

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Duplicate module name "acme.widgets"');
        $this->expectExceptionMessage(ConflictingNameModule::class);
        $this->expectExceptionMessage(FullStackCustomModule::class);
        $this->expectExceptionMessage('Composer package "acme/conflicting"');

        ModuleDiscovery::discover($config);
    }

    public function testFailsClearlyWhenModuleReturnsEmptyName(): void
    {
        $config = new AppConfig(
            projectRoot: $this->tempDir,
            dsn: 'memory://',
            configSyncDir: $this->tempDir . '/config/sync',
        );

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('returned an empty module name');

        ModuleDiscovery::discover($config, extraModules: [new ConfigurableNameModule('   ')]);
    }

    public function testRejectsConfigFileReturningNonArray(): void
    {
        $this->writeConfigModules("<?php\n\ndeclare(strict_types=1);\n\nreturn 'not-an-array';\n");

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('must return a list');

        ModuleDiscovery::loadConfigFile($this->tempDir . '/config/modules.php');
    }

    public function testRejectsConfigFileReturningAssociativeArray(): void
    {
        $this->writeConfigModules(sprintf(
            "<?php\n\ndeclare(strict_types=1);\n\nreturn ['widgets' => \\%s::class];\n",
            FullStackCustomModule::class,
        ));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('sequential 0-indexed array');

        ModuleDiscovery::loadConfigFile($this->tempDir . '/config/modules.php');
    }

    public function testRejectsConfigFileWithInvalidEntryType(): void
    {
        $this->writeConfigModules("<?php\n\ndeclare(strict_types=1);\n\nreturn [123];\n");

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Invalid module entry at index 0');

        ModuleDiscovery::loadConfigFile($this->tempDir . '/config/modules.php');
    }

    public function testRejectsConfigFileWithEmptyClassString(): void
    {
        $this->writeConfigModules("<?php\n\ndeclare(strict_types=1);\n\nreturn ['   '];\n");

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('class-string cannot be empty');

        ModuleDiscovery::loadConfigFile($this->tempDir . '/config/modules.php');
    }

    public function testRejectsNonExistentModuleClass(): void
    {
        $this->writeConfigModules("<?php\n\ndeclare(strict_types=1);\n\nreturn ['App\\\\DoesNotExist\\\\GhostModule'];\n");

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('does not exist or could not be autoloaded');

        ModuleDiscovery::loadConfigFile($this->tempDir . '/config/modules.php');
    }

    public function testRejectsClassNotImplementingModuleInterface(): void
    {
        $this->writeConfigModules(sprintf(
            "<?php\n\ndeclare(strict_types=1);\n\nreturn [\\%s::class];\n",
            NotAModuleClass::class,
        ));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('must implement ' . ModuleInterface::class);

        ModuleDiscovery::loadConfigFile($this->tempDir . '/config/modules.php');
    }

    public function testRejectsAbstractModuleClass(): void
    {
        $this->writeConfigModules(sprintf(
            "<?php\n\ndeclare(strict_types=1);\n\nreturn [\\%s::class];\n",
            AbstractInvalidModule::class,
        ));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('cannot be instantiated');

        ModuleDiscovery::loadConfigFile($this->tempDir . '/config/modules.php');
    }

    public function testRejectsClassWithRequiredConstructorArguments(): void
    {
        $this->writeConfigModules(sprintf(
            "<?php\n\ndeclare(strict_types=1);\n\nreturn [\\%s::class];\n",
            ConfigurableNameModule::class,
        ));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('requires 1 constructor argument(s)');
        $this->expectExceptionMessage('instantiate it directly in config/modules.php');

        ModuleDiscovery::loadConfigFile($this->tempDir . '/config/modules.php');
    }

    public function testRejectsMalformedComposerInstalledJson(): void
    {
        $path = $this->tempDir . '/vendor/composer/installed.json';
        mkdir(dirname($path), 0o775, true);
        file_put_contents($path, '{bad json');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Failed to parse Composer installed metadata');

        ModuleDiscovery::discoverComposerModules($path);
    }

    public function testRejectsInvalidComposerInstalledJsonShapes(): void
    {
        $path = $this->tempDir . '/vendor/composer/installed.json';
        mkdir(dirname($path), 0o775, true);

        file_put_contents($path, '"scalar"');
        try {
            ModuleDiscovery::discoverComposerModules($path);
            self::fail('Expected RuntimeException for scalar installed.json.');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('expected JSON object or array', $e->getMessage());
        }

        file_put_contents($path, '{"packages":"nope"}');
        try {
            ModuleDiscovery::discoverComposerModules($path);
            self::fail('Expected RuntimeException for non-list packages.');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('"packages" must be a list', $e->getMessage());
        }

        file_put_contents($path, '{"unexpected":true}');
        try {
            ModuleDiscovery::discoverComposerModules($path);
            self::fail('Expected RuntimeException for object missing packages.');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('expected a "packages" list', $e->getMessage());
        }
    }

    public function testRejectsInvalidExtraPhramecmsMetadataInComposer(): void
    {
        $this->writeInstalledJson([
            'packages' => [
                [
                    'name' => 'acme/bad-extra',
                    'extra' => [
                        'phramecms' => 'not-an-object',
                    ],
                ],
            ],
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('acme/bad-extra');
        $this->expectExceptionMessage('invalid extra.phramecms metadata');

        ModuleDiscovery::discoverComposerModules($this->tempDir . '/vendor/composer/installed.json');
    }

    public function testRejectsNonListModulesInComposerExtra(): void
    {
        $this->writeInstalledJson([
            'packages' => [
                [
                    'name' => 'acme/bad-modules',
                    'extra' => [
                        'phramecms' => [
                            'modules' => FullStackCustomModule::class,
                        ],
                    ],
                ],
            ],
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('acme/bad-modules');
        $this->expectExceptionMessage('extra.phramecms.modules as a list');

        ModuleDiscovery::discoverComposerModules($this->tempDir . '/vendor/composer/installed.json');
    }

    public function testRejectsInvalidModuleClassEntryInComposerExtra(): void
    {
        $this->writeInstalledJson([
            'packages' => [
                [
                    'name' => 'acme/blank-module',
                    'extra' => [
                        'phramecms' => [
                            'modules' => ['   '],
                        ],
                    ],
                ],
            ],
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('acme/blank-module');
        $this->expectExceptionMessage('expected non-empty class-string');

        ModuleDiscovery::discoverComposerModules($this->tempDir . '/vendor/composer/installed.json');
    }

    public function testConfigFileContinuesLoadingNonReservedModulesAfterReservedClass(): void
    {
        $this->writeConfigModules(sprintf(
            "<?php\n\ndeclare(strict_types=1);\n\nreturn [\\%s::class, \\%s::class];\n",
            FullStackCustomModule::class,
            SecondaryCustomModule::class,
        ));

        $loaded = ModuleDiscovery::loadConfigFile(
            $this->tempDir . '/config/modules.php',
            [FullStackCustomModule::class],
        );

        self::assertSame([SecondaryCustomModule::NAME], self::moduleNames($loaded));
    }

    public function testComposerDiscoveryDeduplicatesAndContinuesPastDuplicateOrExcludedEntries(): void
    {
        $this->writeInstalledJson([
            'packages' => [
                [
                    'name' => 'acme/first',
                    'extra' => [
                        'phramecms' => [
                            'modules' => [
                                FullStackCustomModule::class,
                                FullStackCustomModule::class,
                                SecondaryCustomModule::class,
                            ],
                        ],
                    ],
                ],
                [
                    'name' => 'acme/second',
                    'extra' => [
                        'phramecms' => [
                            'modules' => [
                                FullStackCustomModule::class,
                            ],
                        ],
                    ],
                ],
            ],
        ]);

        $all = ModuleDiscovery::discoverComposerModules($this->tempDir . '/vendor/composer/installed.json');
        self::assertSame([FullStackCustomModule::NAME, SecondaryCustomModule::NAME], self::moduleNames($all));

        $excludingFirst = ModuleDiscovery::discoverComposerModules(
            $this->tempDir . '/vendor/composer/installed.json',
            [FullStackCustomModule::class],
        );
        self::assertSame([SecondaryCustomModule::NAME], self::moduleNames($excludingFirst));
    }

    public function testComposerDiscoveryDeduplicatesCaseVariantDuplicateClassWithoutEmittingSecondEntry(): void
    {
        $this->writeInstalledJson([
            'packages' => [
                [
                    'name' => 'acme/first',
                    'extra' => [
                        'phramecms' => [
                            'modules' => [
                                FullStackCustomModule::class,
                            ],
                        ],
                    ],
                ],
                [
                    'name' => 'acme/second',
                    'extra' => [
                        'phramecms' => [
                            'modules' => [
                                strtolower(FullStackCustomModule::class),
                            ],
                        ],
                    ],
                ],
            ],
        ]);

        $discovered = ModuleDiscovery::discoverComposerModules($this->tempDir . '/vendor/composer/installed.json');
        self::assertCount(1, $discovered);
        self::assertSame([FullStackCustomModule::NAME], self::moduleNames($discovered));
    }

    private function writeConfigModules(string $phpSource): void
    {
        $dir = $this->tempDir . '/config';
        if (!is_dir($dir)) {
            mkdir($dir, 0o775, true);
        }

        file_put_contents($dir . '/modules.php', $phpSource);
    }

    /**
     * @param array<array-key, mixed> $data
     */
    private function writeInstalledJson(array $data): void
    {
        $dir = $this->tempDir . '/vendor/composer';
        if (!is_dir($dir)) {
            mkdir($dir, 0o775, true);
        }

        file_put_contents($dir . '/installed.json', json_encode($data, JSON_THROW_ON_ERROR));
    }

    /**
     * @param list<ModuleInterface> $modules
     *
     * @return list<string>
     */
    private static function moduleNames(array $modules): array
    {
        return array_map(
            static fn(ModuleInterface $module): string => $module->name(),
            $modules,
        );
    }
}
