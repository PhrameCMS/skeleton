<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\FixtureMod;

use PhrameCms\Core\Contract\OperationInterface;
use PhrameCms\Core\Exception\ValidationException;
use PhrameCms\Core\Operation\ExecutionContext;
use PhrameCms\Core\Operation\OperationMetadata;
use PhrameCms\Core\Operation\OperationResult;
use PhrameCms\Core\Schema\ValidationError;
use PhrameCms\Core\Schema\ValidationResult;

final readonly class FixtureNoteCreateOperation implements OperationInterface
{
    public const string NAME = 'fixture_mod.note.create';
    public const string PERMISSION = 'fixture_mod.notes.write';

    public function __construct(
        private FixtureNoteRepository $repository,
    ) {}

    public function metadata(): OperationMetadata
    {
        return new OperationMetadata(
            name: self::NAME,
            description: 'Create a note in the fixture_mod_notes table with dry-run preview support.',
            inputSchema: [
                'type' => 'object',
                'required' => ['slug', 'body'],
                'properties' => [
                    'slug' => [
                        'type' => 'string',
                        'pattern' => '^[a-z0-9-]+$',
                        'minLength' => 1,
                        'maxLength' => 128,
                    ],
                    'body' => [
                        'type' => 'string',
                        'minLength' => 1,
                    ],
                    'source' => [
                        'type' => 'string',
                        'minLength' => 1,
                        'maxLength' => 64,
                    ],
                ],
                'additionalProperties' => false,
            ],
            outputSchema: [
                'type' => 'object',
                'required' => ['note', 'created'],
                'properties' => [
                    'note' => ['type' => 'object'],
                    'created' => ['type' => 'boolean'],
                ],
                'additionalProperties' => false,
            ],
            requiredPermissions: [self::PERMISSION],
            mutatesState: true,
            supportsDryRun: true,
        );
    }

    /**
     * @param array<string, mixed> $input
     */
    public function execute(array $input, ExecutionContext $context): OperationResult
    {
        $slug = is_string($input['slug'] ?? null) ? trim($input['slug']) : '';
        $body = is_string($input['body'] ?? null) ? $input['body'] : '';
        $source = is_string($input['source'] ?? null) && trim($input['source']) !== ''
            ? trim($input['source'])
            : 'operation';

        if ($this->repository->findBySlug($slug) !== null) {
            throw ValidationException::fromResult(ValidationResult::invalid([
                new ValidationError('/slug', sprintf('Note "%s" already exists.', $slug), 'unique'),
            ]));
        }

        $note = [
            'slug' => $slug,
            'body' => $body,
            'source' => $source,
            'created_by' => $context->actor->id(),
        ];

        $diff = [
            'before' => null,
            'after' => $note,
        ];

        if (!$context->dryRun) {
            $this->repository->insert(
                slug: $slug,
                body: $body,
                source: $source,
                createdBy: $context->actor->id(),
            );
        }

        return new OperationResult(
            data: [
                'note' => $note,
                'created' => !$context->dryRun,
            ],
            dryRun: $context->dryRun,
            diff: $diff,
            target: $slug,
            beforeHash: null,
            afterHash: hash('sha256', json_encode($note, JSON_THROW_ON_ERROR)),
        );
    }
}
