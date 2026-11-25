<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\FixtureMod;

use PhrameCms\Database\Contract\ConnectionInterface;

final readonly class FixtureNoteRepository
{
    public const string TABLE = 'fixture_mod_notes';

    public function __construct(
        private ConnectionInterface $connection,
    ) {}

    /**
     * @return array{slug: string, body: string, source: string, created_by: string}|null
     */
    public function findBySlug(string $slug): ?array
    {
        $row = $this->connection->query()
            ->table(self::TABLE)
            ->select('slug', 'body', 'source', 'created_by')
            ->where('slug', '=', $slug)
            ->first();

        if ($row === null) {
            return null;
        }

        return self::hydrateRow($row);
    }

    public function insert(string $slug, string $body, string $source, string $createdBy): void
    {
        $this->connection->query()
            ->table(self::TABLE)
            ->insert([
                'slug' => $slug,
                'body' => $body,
                'source' => $source,
                'created_by' => $createdBy,
            ]);
    }

    /**
     * @return list<array{slug: string, body: string, source: string, created_by: string}>
     */
    public function listAll(): array
    {
        $rows = $this->connection->query()
            ->table(self::TABLE)
            ->select('slug', 'body', 'source', 'created_by')
            ->orderBy('slug', 'ASC')
            ->get();

        $notes = [];
        foreach ($rows as $row) {
            $notes[] = self::hydrateRow($row);
        }

        return $notes;
    }

    public function count(): int
    {
        return count($this->listAll());
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array{slug: string, body: string, source: string, created_by: string}
     */
    private static function hydrateRow(array $row): array
    {
        return [
            'slug' => is_string($row['slug'] ?? null) ? $row['slug'] : '',
            'body' => is_string($row['body'] ?? null) ? $row['body'] : '',
            'source' => is_string($row['source'] ?? null) ? $row['source'] : '',
            'created_by' => is_string($row['created_by'] ?? null) ? $row['created_by'] : '',
        ];
    }
}
