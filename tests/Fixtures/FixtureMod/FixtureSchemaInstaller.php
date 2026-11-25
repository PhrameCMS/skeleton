<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\FixtureMod;

use PhrameCms\Database\Contract\ConnectionInterface;
use PhrameCms\Database\Contract\SchemaInstallerInterface;
use PhrameCms\Database\Schema\ColumnType;
use PhrameCms\Database\Schema\TableBlueprint;

final readonly class FixtureSchemaInstaller implements SchemaInstallerInterface
{
    public function __construct(
        private ConnectionInterface $connection,
    ) {}

    public function name(): string
    {
        return FixtureModModule::NAME;
    }

    /**
     * @return list<string>
     */
    public function tables(): array
    {
        return [FixtureNoteRepository::TABLE];
    }

    public function isInstalled(): bool
    {
        return $this->connection->schema()->hasTable(FixtureNoteRepository::TABLE);
    }

    public function install(): void
    {
        if ($this->isInstalled()) {
            return;
        }

        $this->connection->schema()->createTable(
            FixtureNoteRepository::TABLE,
            static function (TableBlueprint $table): void {
                $table->column('slug', ColumnType::String, length: 128);
                $table->column('body', ColumnType::Text);
                $table->column('source', ColumnType::String, length: 64);
                $table->column('created_by', ColumnType::String, length: 128);
                $table->primaryKey('slug');
            },
        );
    }
}
