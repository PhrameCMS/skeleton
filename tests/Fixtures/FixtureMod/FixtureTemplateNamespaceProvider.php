<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\FixtureMod;

use PhrameCms\Admin\Contract\AdminTemplateNamespaceProviderInterface;

final readonly class FixtureTemplateNamespaceProvider implements AdminTemplateNamespaceProviderInterface
{
    /**
     * @return array<string, string>
     */
    public function namespaces(): array
    {
        return [
            'fixture_mod' => __DIR__ . '/templates',
        ];
    }
}
