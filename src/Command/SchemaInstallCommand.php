<?php

declare(strict_types=1);

namespace App\Command;

use PhrameCms\Cli\Contract\CommandInterface;
use PhrameCms\Cli\ExitCode;
use PhrameCms\Cli\Input\ArgumentDefinition;
use PhrameCms\Cli\Input\CliInput;
use PhrameCms\Cli\Input\OptionDefinition;
use PhrameCms\Cli\Output\CliOutputInterface;
use PhrameCms\Database\Schema\SchemaInstallRunner;

/**
 * Idempotently installs database schemas for all registered `phrame.schema_installer`
 * services without creating or modifying admin users, roles, or agent tokens.
 */
final readonly class SchemaInstallCommand implements CommandInterface
{
    public const string COMMAND_NAME = 'schema:install';

    public function __construct(
        private SchemaInstallRunner $schemaInstallRunner,
    ) {}

    public function name(): string
    {
        return self::COMMAND_NAME;
    }

    public function description(): string
    {
        return 'Idempotently install database schemas for all registered modules without modifying users or tokens';
    }

    /**
     * @return list<ArgumentDefinition>
     */
    public function arguments(): array
    {
        return [];
    }

    /**
     * @return list<OptionDefinition>
     */
    public function options(): array
    {
        return [];
    }

    public function execute(CliInput $input, CliOutputInterface $output): ExitCode
    {
        $report = $this->schemaInstallRunner->installAll();

        if ($output->isJsonMode()) {
            $output->json([
                'ok' => true,
                'installers' => $report->installers,
                'tables' => $report->tables,
                'tables_by_installer' => $report->tablesByInstaller,
            ]);

            return ExitCode::Ok;
        }

        if ($report->installers === []) {
            $output->writeln('No schema installers registered.');

            return ExitCode::Ok;
        }

        $output->writeln('Database schema installation complete.');

        $rows = [];
        foreach ($report->installers as $installerName) {
            $tables = $report->tablesByInstaller[$installerName] ?? [];
            $rows[] = [
                $installerName,
                $tables === [] ? '-' : implode(', ', $tables),
            ];
        }

        $output->table(['Installer', 'Tables'], $rows);

        return ExitCode::Ok;
    }
}
