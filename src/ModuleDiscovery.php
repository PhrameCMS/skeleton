<?php

declare(strict_types=1);

namespace App;

use JsonException;
use PhrameCms\Core\Contract\ModuleInterface;
use ReflectionClass;
use RuntimeException;

/**
 * Declarative PhrameCMS module discovery combining built-in modules,
 * installed Composer package metadata (`vendor/composer/installed.json`),
 * project-local `config/modules.php`, and explicit `$extraModules`.
 */
final class ModuleDiscovery
{
    public const string DEFAULT_CONFIG_RELATIVE_PATH = 'config/modules.php';
    public const string DEFAULT_CONFIG_EXAMPLE_RELATIVE_PATH = 'config/modules.php.example';
    public const string DEFAULT_INSTALLED_JSON_RELATIVE_PATH = 'vendor/composer/installed.json';

    /**
     * Discovers, validates, and deterministically merges modules for a project.
     *
     * Precedence when the same module class appears in multiple sources:
     * built-in modules > `$extraModules` > `config/modules.php` > Composer `extra.phramecms.modules`.
     *
     * Returned order is deterministic:
     * built-in modules, Composer-discovered modules (sorted by package name),
     * `config/modules.php` modules, and `$extraModules`.
     *
     * @param list<ModuleInterface> $builtInModules
     * @param list<ModuleInterface> $extraModules
     *
     * @return list<ModuleInterface>
     */
    public static function discover(
        AppConfig $config,
        array $builtInModules = [],
        array $extraModules = [],
    ): array {
        /** @var array<string, array{module: ModuleInterface, source: string}> $keptByName */
        $keptByName = [];
        /** @var array<string, true> $reservedClasses */
        $reservedClasses = [];

        /** @var list<ModuleInterface> $keptBuiltIn */
        $keptBuiltIn = [];
        foreach ($builtInModules as $module) {
            self::registerModule($module, 'built-in modules', $keptBuiltIn, $keptByName, $reservedClasses);
        }

        /** @var list<ModuleInterface> $keptExtra */
        $keptExtra = [];
        foreach ($extraModules as $module) {
            self::registerModule($module, '$extraModules', $keptExtra, $keptByName, $reservedClasses);
        }

        $configFile = self::projectPath($config->projectRoot, self::DEFAULT_CONFIG_RELATIVE_PATH);
        $configModules = self::loadConfigFile($configFile, array_keys($reservedClasses));

        /** @var list<ModuleInterface> $keptConfig */
        $keptConfig = [];
        foreach ($configModules as $module) {
            self::registerModule($module, $configFile, $keptConfig, $keptByName, $reservedClasses);
        }

        /** @var list<ModuleInterface> $keptComposer */
        $keptComposer = [];
        if ($config->discoverComposerModules) {
            $installedJsonPath = self::projectPath($config->projectRoot, self::DEFAULT_INSTALLED_JSON_RELATIVE_PATH);
            $composerEntries = self::discoverComposerEntries($installedJsonPath, array_keys($reservedClasses));

            foreach ($composerEntries as $entry) {
                self::registerModule($entry['module'], $entry['source'], $keptComposer, $keptByName, $reservedClasses);
            }
        }

        return [
            ...$keptBuiltIn,
            ...$keptComposer,
            ...$keptConfig,
            ...$keptExtra,
        ];
    }

    /**
     * Loads and validates project-local modules from `config/modules.php`.
     *
     * Missing config files are tolerated cleanly and return `[]`.
     *
     * @param list<string> $excludedClasses Normalized class names to skip before instantiation when declared as class-strings.
     *
     * @return list<ModuleInterface>
     */
    public static function loadConfigFile(string $configFile, array $excludedClasses = []): array
    {
        if (!is_file($configFile)) {
            return [];
        }

        $loaded = (static fn(string $file): mixed => require $file)($configFile);

        if (!is_array($loaded)) {
            throw new RuntimeException(sprintf(
                'Module configuration file "%s" must return a list of %s instances or class-strings, got %s.',
                $configFile,
                ModuleInterface::class,
                get_debug_type($loaded),
            ));
        }

        if (!array_is_list($loaded)) {
            throw new RuntimeException(sprintf(
                'Module configuration file "%s" must return a list (sequential 0-indexed array) of %s instances or class-strings.',
                $configFile,
                ModuleInterface::class,
            ));
        }

        /** @var array<string, true> $reservedClasses */
        $reservedClasses = self::normalizeExcludedClasses($excludedClasses);
        /** @var array<string, array{module: ModuleInterface, source: string}> $keptByName */
        $keptByName = [];
        /** @var list<ModuleInterface> $modules */
        $modules = [];

        foreach ($loaded as $index => $entry) {
            if ($entry instanceof ModuleInterface) {
                self::registerModule($entry, $configFile, $modules, $keptByName, $reservedClasses);

                continue;
            }

            if (is_string($entry)) {
                $className = ltrim(trim($entry), '\\');
                if ($className === '') {
                    throw new RuntimeException(sprintf(
                        'Invalid module entry at index %d in "%s": class-string cannot be empty.',
                        $index,
                        $configFile,
                    ));
                }

                if (isset($reservedClasses[$className])) {
                    continue;
                }

                $instance = self::instantiateModuleClass($className, sprintf('"%s" (index %d)', $configFile, $index));
                self::registerModule($instance, $configFile, $modules, $keptByName, $reservedClasses);

                continue;
            }

            throw new RuntimeException(sprintf(
                'Invalid module entry at index %d in "%s": expected %s instance or class-string, got %s.',
                $index,
                $configFile,
                ModuleInterface::class,
                get_debug_type($entry),
            ));
        }

        return $modules;
    }

    /**
     * Discovers modules declared via `extra.phramecms.modules` in Composer's `installed.json`.
     *
     * Missing `installed.json` files are tolerated cleanly and return `[]`.
     *
     * @param list<string> $excludedClasses Normalized class names to skip before instantiation.
     *
     * @return list<ModuleInterface>
     */
    public static function discoverComposerModules(string $installedJsonPath, array $excludedClasses = []): array
    {
        return array_map(
            static fn(array $entry): ModuleInterface => $entry['module'],
            self::discoverComposerEntries($installedJsonPath, $excludedClasses),
        );
    }

    /**
     * @param list<string> $excludedClasses
     *
     * @return list<array{module: ModuleInterface, source: string}>
     */
    private static function discoverComposerEntries(string $installedJsonPath, array $excludedClasses): array
    {
        if (!is_file($installedJsonPath)) {
            return [];
        }

        $raw = file_get_contents($installedJsonPath);
        if ($raw === false) {
            throw new RuntimeException(sprintf('Failed to read Composer installed metadata "%s".', $installedJsonPath));
        }

        try {
            $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new RuntimeException(sprintf(
                'Failed to parse Composer installed metadata "%s": %s',
                $installedJsonPath,
                $e->getMessage(),
            ), 0, $e);
        }

        if (!is_array($decoded)) {
            throw new RuntimeException(sprintf(
                'Invalid Composer installed metadata in "%s": expected JSON object or array, got %s.',
                $installedJsonPath,
                get_debug_type($decoded),
            ));
        }

        if (array_key_exists('packages', $decoded)) {
            if (!is_array($decoded['packages']) || !array_is_list($decoded['packages'])) {
                throw new RuntimeException(sprintf(
                    'Invalid Composer installed metadata in "%s": "packages" must be a list.',
                    $installedJsonPath,
                ));
            }
            $rawPackages = $decoded['packages'];
        } elseif (array_is_list($decoded)) {
            $rawPackages = $decoded;
        } else {
            throw new RuntimeException(sprintf(
                'Invalid Composer installed metadata in "%s": expected a "packages" list.',
                $installedJsonPath,
            ));
        }

        /** @var list<array{name: string, package: array<array-key, mixed>}> $sortablePackages */
        $sortablePackages = [];
        foreach ($rawPackages as $package) {
            if (!is_array($package)) {
                continue;
            }

            $rawName = $package['name'] ?? null;
            $packageName = is_string($rawName) && trim($rawName) !== '' ? trim($rawName) : 'unknown-package';
            $sortablePackages[] = [
                'name' => $packageName,
                'package' => $package,
            ];
        }

        usort(
            $sortablePackages,
            static fn(array $a, array $b): int => strcmp($a['name'], $b['name']),
        );

        /** @var array<string, true> $reservedClasses */
        $reservedClasses = self::normalizeExcludedClasses($excludedClasses);
        /** @var array<string, array{module: ModuleInterface, source: string}> $keptByName */
        $keptByName = [];
        /** @var list<ModuleInterface> $discoveredModules */
        $discoveredModules = [];
        /** @var list<array{module: ModuleInterface, source: string}> $entries */
        $entries = [];

        foreach ($sortablePackages as $item) {
            $packageName = $item['name'];
            $package = $item['package'];

            $extra = $package['extra'] ?? null;
            if (!is_array($extra) || !array_key_exists('phramecms', $extra)) {
                continue;
            }

            $phramecms = $extra['phramecms'];
            if (!is_array($phramecms)) {
                throw new RuntimeException(sprintf(
                    'Composer package "%s" declared invalid extra.phramecms metadata: expected an object, got %s.',
                    $packageName,
                    get_debug_type($phramecms),
                ));
            }

            if (!array_key_exists('modules', $phramecms)) {
                continue;
            }

            $moduleClasses = $phramecms['modules'];
            if (!is_array($moduleClasses) || !array_is_list($moduleClasses)) {
                throw new RuntimeException(sprintf(
                    'Composer package "%s" must declare extra.phramecms.modules as a list of module class-strings.',
                    $packageName,
                ));
            }

            $source = sprintf('Composer package "%s"', $packageName);

            foreach ($moduleClasses as $index => $rawClassName) {
                if (!is_string($rawClassName) || trim($rawClassName) === '') {
                    throw new RuntimeException(sprintf(
                        'Composer package "%s" declared invalid module entry at index %d in extra.phramecms.modules: expected non-empty class-string, got %s.',
                        $packageName,
                        $index,
                        get_debug_type($rawClassName),
                    ));
                }

                $className = ltrim(trim($rawClassName), '\\');
                if (isset($reservedClasses[$className])) {
                    continue;
                }

                $instance = self::instantiateModuleClass($className, $source);
                $beforeCount = count($discoveredModules);
                self::registerModule($instance, $source, $discoveredModules, $keptByName, $reservedClasses);

                if (count($discoveredModules) > $beforeCount) {
                    $entries[] = [
                        'module' => $instance,
                        'source' => $source,
                    ];
                }
            }
        }

        return $entries;
    }

    /**
     * @param list<ModuleInterface> $kept
     * @param array<string, array{module: ModuleInterface, source: string}> $keptByName
     * @param array<string, true> $reservedClasses
     */
    private static function registerModule(
        ModuleInterface $module,
        string $source,
        array &$kept,
        array &$keptByName,
        array &$reservedClasses,
    ): void {
        $name = trim($module->name());
        if ($name === '') {
            throw new RuntimeException(sprintf(
                'Module class "%s" declared in %s returned an empty module name.',
                $module::class,
                $source,
            ));
        }

        if (isset($keptByName[$name])) {
            $existing = $keptByName[$name];
            if ($existing['module']::class === $module::class) {
                $reservedClasses[$module::class] = true;

                return;
            }

            throw new RuntimeException(sprintf(
                'Duplicate module name "%s": class "%s" (%s) conflicts with already registered class "%s" (%s).',
                $name,
                $module::class,
                $source,
                $existing['module']::class,
                $existing['source'],
            ));
        }

        $keptByName[$name] = [
            'module' => $module,
            'source' => $source,
        ];
        $reservedClasses[$module::class] = true;
        $kept[] = $module;
    }

    private static function instantiateModuleClass(string $className, string $source): ModuleInterface
    {
        if (!class_exists($className)) {
            throw new RuntimeException(sprintf(
                'Module class "%s" declared in %s does not exist or could not be autoloaded.',
                $className,
                $source,
            ));
        }

        if (!is_subclass_of($className, ModuleInterface::class)) {
            throw new RuntimeException(sprintf(
                'Module class "%s" declared in %s must implement %s.',
                $className,
                $source,
                ModuleInterface::class,
            ));
        }

        $reflection = new ReflectionClass($className);
        if (!$reflection->isInstantiable()) {
            throw new RuntimeException(sprintf(
                'Module class "%s" declared in %s cannot be instantiated.',
                $className,
                $source,
            ));
        }

        $constructor = $reflection->getConstructor();
        if ($constructor !== null && $constructor->getNumberOfRequiredParameters() > 0) {
            throw new RuntimeException(sprintf(
                'Module class "%s" declared in %s requires %d constructor argument(s) and cannot be auto-instantiated; instantiate it directly in config/modules.php instead.',
                $className,
                $source,
                $constructor->getNumberOfRequiredParameters(),
            ));
        }

        return $reflection->newInstance();
    }

    /**
     * @param list<string> $excludedClasses
     *
     * @return array<string, true>
     */
    private static function normalizeExcludedClasses(array $excludedClasses): array
    {
        $normalized = [];
        foreach ($excludedClasses as $className) {
            $trimmed = ltrim(trim($className), '\\');
            if ($trimmed !== '') {
                $normalized[$trimmed] = true;
            }
        }

        return $normalized;
    }

    private static function projectPath(string $projectRoot, string $relativePath): string
    {
        $prefix = rtrim($projectRoot, "/\\");

        return $prefix . '/' . ltrim($relativePath, '/');
    }
}
