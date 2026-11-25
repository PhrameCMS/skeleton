<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\FixtureMod;

use PhrameCms\Core\Contract\EventSubscriberInterface;
use PhrameCms\Core\Event\EventSubscription;
use PhrameCms\Entity\Event\BundleSchemaAlterEvent;
use PhrameCms\Entity\Event\EntityPostSaveEvent;
use PhrameCms\Entity\Event\EntityPreSaveEvent;

final class FixtureEntitySubscriber implements EventSubscriberInterface
{
    /** @var list<string> */
    public array $postSaveEvents = [];

    public function __construct(
        private readonly FixtureNoteRepository $notes,
    ) {}

    /**
     * @return list<EventSubscription>
     */
    public function subscriptions(): array
    {
        return [
            new EventSubscription(EntityPreSaveEvent::class, 'onPreSave'),
            new EventSubscription(EntityPostSaveEvent::class, 'onPostSave'),
            new EventSubscription(BundleSchemaAlterEvent::class, 'onBundleSchemaAlter'),
        ];
    }

    public function onPreSave(EntityPreSaveEvent $event): void
    {
        if ($event->entityType !== 'catalog' || $event->bundle !== 'product') {
            return;
        }

        $existingSummary = $event->fields['summary'] ?? null;
        if (!is_string($existingSummary) || trim($existingSummary) === '') {
            $title = is_string($event->fields['title'] ?? null) ? $event->fields['title'] : $event->entityId;
            $event->setField('summary', sprintf('Enriched summary for %s', $title));
        }
    }

    public function onPostSave(EntityPostSaveEvent $event): void
    {
        if ($event->record->entityType !== 'catalog' || $event->record->bundle !== 'product') {
            return;
        }

        $action = $event->isNew ? 'created' : 'updated';
        $this->postSaveEvents[] = sprintf('%s:%s', $action, $event->record->id);

        $slug = sprintf('post-save-%s-%s', $action, strtolower($event->record->id));
        if ($this->notes->findBySlug($slug) === null) {
            $title = is_string($event->record->fields['title'] ?? null)
                ? $event->record->fields['title']
                : $event->record->id;
            $this->notes->insert(
                slug: $slug,
                body: sprintf('Entity %s (%s) was %s', $title, $event->record->id, $action),
                source: 'entity_post_save',
                createdBy: $event->actorId,
            );
        }
    }

    public function onBundleSchemaAlter(BundleSchemaAlterEvent $event): void
    {
        if ($event->bundle->entityType !== 'catalog' || $event->bundle->id !== 'product') {
            return;
        }

        $event->schema['x-fixture-mod-altered'] = true;
        $event->schema['x-fixture-mod-source'] = FixtureModModule::NAME;
    }
}
