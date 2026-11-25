<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\FixtureMod;

use PhrameCms\Core\Contract\ActorInterface;
use PhrameCms\Core\Contract\PolicyEnforcerInterface;
use PhrameCms\Core\Exception\AuthorizationException;
use PhrameCms\Mcp\Contract\McpResourceProviderInterface;
use PhrameCms\Mcp\Exception\ResourceNotFoundException;
use PhrameCms\Mcp\Protocol\ResourceContent;
use PhrameCms\Mcp\Protocol\ResourceDefinition;

final readonly class FixtureMcpResourceProvider implements McpResourceProviderInterface
{
    public const string RESOURCE_URI = 'phrame://fixture_mod/notes';
    public const string READ_PERMISSION = 'fixture_mod.notes.read';

    public function __construct(
        private FixtureNoteRepository $notes,
        private PolicyEnforcerInterface $policyEnforcer,
    ) {}

    /**
     * @return list<ResourceDefinition>
     */
    public function listResources(ActorInterface $actor): array
    {
        try {
            $this->policyEnforcer->assertAllowed($actor, 'mcp.resource.read', [self::READ_PERMISSION]);
        } catch (AuthorizationException) {
            return [];
        }

        return [
            new ResourceDefinition(
                uri: self::RESOURCE_URI,
                name: 'Fixture Module Notes',
                description: 'All notes persisted by the custom fixture module.',
                mimeType: 'application/json',
            ),
        ];
    }

    public function supports(string $uri): bool
    {
        return $uri === self::RESOURCE_URI;
    }

    public function read(string $uri, ActorInterface $actor): ResourceContent
    {
        if (!$this->supports($uri)) {
            throw ResourceNotFoundException::forUri($uri);
        }

        $this->policyEnforcer->assertAllowed($actor, 'mcp.resource.read', [self::READ_PERMISSION]);

        $payload = json_encode(
            [
                'module' => FixtureModModule::NAME,
                'notes' => $this->notes->listAll(),
            ],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES,
        );

        return new ResourceContent(
            uri: self::RESOURCE_URI,
            mimeType: 'application/json',
            text: $payload,
        );
    }
}
