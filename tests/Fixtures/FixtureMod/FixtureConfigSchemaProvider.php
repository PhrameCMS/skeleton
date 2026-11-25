<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\FixtureMod;

use PhrameCms\Config\Contract\ConfigSchemaProviderInterface;

final readonly class FixtureConfigSchemaProvider implements ConfigSchemaProviderInterface
{
    public const string PREFIX = 'fixture_mod.';

    public function prefix(): string
    {
        return self::PREFIX;
    }

    /**
     * @return array<string, mixed>
     */
    public function schema(): array
    {
        return [
            'type' => 'object',
            'required' => ['enabled', 'default_currency'],
            'properties' => [
                'enabled' => ['type' => 'boolean'],
                'default_currency' => [
                    'type' => 'string',
                    'pattern' => '^[A-Z]{3}$',
                ],
            ],
            'additionalProperties' => false,
        ];
    }
}
