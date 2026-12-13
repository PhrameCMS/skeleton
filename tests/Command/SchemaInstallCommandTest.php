<?php

declare(strict_types=1);

namespace App\Tests\Command;

use App\AppBootstrap;
use App\AppConfig;
use App\Command\SchemaInstallCommand;
use App\Tests\Fixtures\FullStackCustomModule;
use PhrameCms\Cli\CliApplication;
use PhrameCms\Cli\ExitCode;
use PhrameCms\Cli\Input\CliInput;
use PhrameCms\Cli\Output\CliOutputInterface;
use PhrameCms\Database\Contract\ConnectionInterface;
use PhrameCms\Database\Contract\SchemaInstallerInterface;
use PhrameCms\Database\Schema\SchemaInstallRunner;
use PhrameCms\Logging\Config\LoggingConfig;
use PhrameCms\Logging\Config\LogSink;
use PhrameCms\User\Contract\AgentTokenRepositoryInterface;
use PhrameCms\User\Contract\RoleRepositoryInterface;
use PhrameCms\User\Contract\UserRepositoryInterface;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

final class SchemaInstallCommandTest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/phrame-skeleton-schema-install-' . bin2hex(random_bytes(8));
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

    public function testInstallsOfficialAndCustomModuleSchemasInJsonAndTableModeWithoutTouchingUsersOrTokens(): void
    {
        $kernel = AppBootstrap::boot(
            new AppConfig(
                projectRoot: $this->tempDir,
                dsn: 'memory://',
                configSyncDir: $this->tempDir . '/config/sync',
                logging: new LoggingConfig(sinks: [LogSink::Null], registerErrorHandlers: false),
            ),
            extraModules: [new FullStackCustomModule()],
        );
        $container = $kernel->container();
        $connection = $container->get(ConnectionInterface::class);
        $cli = $container->get(CliApplication::class);
        self::assertInstanceOf(ConnectionInterface::class, $connection);
        self::assertInstanceOf(CliApplication::class, $cli);

        self::assertFalse($connection->schema()->hasTable(FullStackCustomModule::TABLE_NAME));

        [$exitCode, $stdout, $stderr] = $this->runCli($cli, ['bin/phrame', 'schema:install', '--json']);

        self::assertSame(ExitCode::Ok, $exitCode);
        self::assertSame('', $stderr);
        self::assertTrue($connection->schema()->hasTable(FullStackCustomModule::TABLE_NAME));

        $payload = $this->decodeJson($stdout);
        self::assertTrue($payload['ok']);
        self::assertIsArray($payload['installers']);
        self::assertContains('phrame.config', $payload['installers']);
        self::assertContains('phrame.user', $payload['installers']);
        self::assertContains('phrame.entity', $payload['installers']);
        self::assertContains('phrame.proposal', $payload['installers']);
        self::assertContains(FullStackCustomModule::NAME, $payload['installers']);

        self::assertIsArray($payload['tables']);
        self::assertContains('phrame_config', $payload['tables']);
        self::assertContains('phrame_users', $payload['tables']);
        self::assertContains('phrame_entities', $payload['tables']);
        self::assertContains('phrame_proposals', $payload['tables']);
        self::assertContains(FullStackCustomModule::TABLE_NAME, $payload['tables']);

        self::assertIsArray($payload['tables_by_installer']);
        self::assertSame([FullStackCustomModule::TABLE_NAME], $payload['tables_by_installer'][FullStackCustomModule::NAME] ?? null);

        // Must NOT create any admin roles, users, or agent tokens
        $roles = $container->get(RoleRepositoryInterface::class);
        $users = $container->get(UserRepositoryInterface::class);
        $tokens = $container->get(AgentTokenRepositoryInterface::class);
        self::assertInstanceOf(RoleRepositoryInterface::class, $roles);
        self::assertInstanceOf(UserRepositoryInterface::class, $users);
        self::assertInstanceOf(AgentTokenRepositoryInterface::class, $tokens);

        self::assertSame([], $roles->list());
        self::assertSame([], $users->list());
        self::assertSame([], $tokens->list());

        // Re-running in human-readable table mode is idempotent and displays custom installer + table
        [$tableExit, $tableStdout, $tableStderr] = $this->runCli($cli, ['bin/phrame', 'schema:install']);
        self::assertSame(ExitCode::Ok, $tableExit);
        self::assertSame('', $tableStderr);
        self::assertStringContainsString('Database schema installation complete.', $tableStdout);
        self::assertStringContainsString('Installer', $tableStdout);
        self::assertStringContainsString('Tables', $tableStdout);
        self::assertStringContainsString(FullStackCustomModule::NAME, $tableStdout);
        self::assertStringContainsString(FullStackCustomModule::TABLE_NAME, $tableStdout);
    }

    public function testInstallsNewlyAddedCustomModuleSchemaOnExistingSqliteSiteWithoutModifyingAdminOrTokens(): void
    {
        if (!extension_loaded('pdo_sqlite')) {
            self::markTestSkipped('ext-pdo_sqlite is not loaded in this PHP environment.');
        }

        $dsn = 'sqlite:' . $this->tempDir . '/var/phrame.sqlite';
        $config = new AppConfig(
            projectRoot: $this->tempDir,
            dsn: $dsn,
            configSyncDir: $this->tempDir . '/config/sync',
            logging: new LoggingConfig(sinks: [LogSink::Null], registerErrorHandlers: false),
        );

        // 1. Initial site:install without custom module
        $initialKernel = AppBootstrap::boot($config);
        $initialCli = $initialKernel->container()->get(CliApplication::class);
        self::assertInstanceOf(CliApplication::class, $initialCli);

        [$installExit] = $this->runCli($initialCli, [
            'bin/phrame',
            'site:install',
            '--admin-password=ExistingAdminPassword123!',
            '--issue-agent-token',
            '--agent-name=existing-bot',
            '--json',
        ]);
        self::assertSame(ExitCode::Ok, $installExit);

        // 2. Add custom module via config/modules.php on the existing site
        mkdir($this->tempDir . '/config', 0o775, true);
        file_put_contents(
            $this->tempDir . '/config/modules.php',
            sprintf("<?php\n\ndeclare(strict_types=1);\n\nreturn [\\%s::class];\n", FullStackCustomModule::class),
        );

        // 3. Boot again and run schema:install — installs acme_widgets while preserving admin user & tokens untouched
        $upgradedKernel = AppBootstrap::boot($config);
        $upgradedContainer = $upgradedKernel->container();
        $upgradedCli = $upgradedContainer->get(CliApplication::class);
        $connection = $upgradedContainer->get(ConnectionInterface::class);
        $users = $upgradedContainer->get(UserRepositoryInterface::class);
        $tokens = $upgradedContainer->get(AgentTokenRepositoryInterface::class);
        self::assertInstanceOf(CliApplication::class, $upgradedCli);
        self::assertInstanceOf(ConnectionInterface::class, $connection);
        self::assertInstanceOf(UserRepositoryInterface::class, $users);
        self::assertInstanceOf(AgentTokenRepositoryInterface::class, $tokens);

        self::assertFalse($connection->schema()->hasTable(FullStackCustomModule::TABLE_NAME));

        [$schemaExit, $schemaStdout, $schemaStderr] = $this->runCli($upgradedCli, ['bin/phrame', 'schema:install', '--json']);
        self::assertSame(ExitCode::Ok, $schemaExit);
        self::assertSame('', $schemaStderr);
        self::assertTrue($connection->schema()->hasTable(FullStackCustomModule::TABLE_NAME));

        $payload = $this->decodeJson($schemaStdout);
        self::assertTrue($payload['ok']);
        self::assertIsArray($payload['tables']);
        self::assertContains(FullStackCustomModule::TABLE_NAME, $payload['tables']);

        // Existing admin user and token remain completely untouched
        self::assertCount(1, $users->list());
        self::assertCount(1, $tokens->list());
    }

    public function testHandlesZeroInstallersAndInstallerWithNoTables(): void
    {
        $emptyCommand = new SchemaInstallCommand(new SchemaInstallRunner([]));

        self::assertSame('schema:install', $emptyCommand->name());
        self::assertNotSame('', $emptyCommand->description());
        self::assertSame([], $emptyCommand->arguments());
        self::assertSame([], $emptyCommand->options());

        $textLines = [];
        $unusedJson = null;
        $unusedRows = [];
        $textOutput = self::captureOutput(jsonMode: false, lines: $textLines, jsonPayload: $unusedJson, tableRows: $unusedRows);
        self::assertSame(ExitCode::Ok, $emptyCommand->execute(new CliInput('schema:install'), $textOutput));
        self::assertSame(['No schema installers registered.'], $textLines);

        $unusedLines = [];
        $jsonPayload = null;
        $unusedRows2 = [];
        $jsonOutput = self::captureOutput(jsonMode: true, lines: $unusedLines, jsonPayload: $jsonPayload, tableRows: $unusedRows2);
        self::assertSame(ExitCode::Ok, $emptyCommand->execute(new CliInput('schema:install', jsonMode: true), $jsonOutput));
        self::assertSame([
            'ok' => true,
            'installers' => [],
            'tables' => [],
            'tables_by_installer' => [],
        ], $jsonPayload);

        // Installer declaring zero tables renders "-" in table mode
        $emptyTablesInstaller = new class implements SchemaInstallerInterface {
            public function name(): string
            {
                return 'acme.empty';
            }

            /** @return list<string> */
            public function tables(): array
            {
                return [];
            }

            public function isInstalled(): bool
            {
                return true;
            }

            public function install(): void {}
        };

        $tableRows = [];
        $tableLines = [];
        $unusedJson2 = null;
        $tableOutput = self::captureOutput(jsonMode: false, lines: $tableLines, jsonPayload: $unusedJson2, tableRows: $tableRows);
        $commandWithEmptyTables = new SchemaInstallCommand(new SchemaInstallRunner([$emptyTablesInstaller]));

        self::assertSame(ExitCode::Ok, $commandWithEmptyTables->execute(new CliInput('schema:install'), $tableOutput));
        self::assertSame([['acme.empty', '-']], $tableRows);
    }

    public function testSchemaInstallCommandHasZeroSymfonyConsoleImports(): void
    {
        $source = file_get_contents(dirname(__DIR__, 2) . '/src/Command/SchemaInstallCommand.php');
        self::assertIsString($source);
        self::assertStringNotContainsString('Symfony\\Component\\Console', $source);
    }

    /**
     * @param list<string> $lines
     * @param array<array-key, mixed>|null $jsonPayload
     * @param list<list<string>> $tableRows
     */
    private static function captureOutput(
        bool $jsonMode,
        array &$lines,
        ?array &$jsonPayload,
        array &$tableRows,
    ): CliOutputInterface {

        return new class ($jsonMode, $lines, $jsonPayload, $tableRows) implements CliOutputInterface {
            /**
             * @param list<string> $lines
             * @param array<array-key, mixed>|null $jsonPayload
             * @param list<list<string>> $tableRows
             */
            public function __construct(
                private readonly bool $jsonMode,
                public array &$lines,
                public ?array &$jsonPayload,
                public array &$tableRows,
            ) {}

            public function writeln(string $line): void
            {
                $this->lines[] = $line;
            }

            public function error(string $line): void {}

            /** @param array<array-key, mixed> $payload */
            public function json(array $payload): void
            {
                $this->jsonPayload = $payload;
            }

            /** @param list<string> $headers @param list<list<string>> $rows */
            public function table(array $headers, array $rows): void
            {
                $this->tableRows = $rows;
            }

            public function isJsonMode(): bool
            {
                return $this->jsonMode;
            }
        };
    }

    /**
     * @param list<string> $argv
     *
     * @return array{ExitCode, string, string}
     */
    private function runCli(CliApplication $cli, array $argv): array
    {
        $stdout = fopen('php://memory', 'wb+');
        $stderr = fopen('php://memory', 'wb+');
        self::assertIsResource($stdout);
        self::assertIsResource($stderr);

        try {
            $exitCode = $cli->run($argv, $stdout, $stderr);
            rewind($stdout);
            rewind($stderr);
            $out = stream_get_contents($stdout);
            $err = stream_get_contents($stderr);

            return [$exitCode, $out === false ? '' : $out, $err === false ? '' : $err];
        } finally {
            fclose($stdout);
            fclose($stderr);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeJson(string $raw): array
    {
        $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        $result = [];
        foreach ($decoded as $key => $value) {
            $result[(string) $key] = $value;
        }

        return $result;
    }
}
