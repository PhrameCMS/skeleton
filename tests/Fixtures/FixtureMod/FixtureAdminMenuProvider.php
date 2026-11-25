<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\FixtureMod;

use PhrameCms\Admin\Contract\AdminMenuProviderInterface;
use PhrameCms\Admin\Navigation\AdminMenuItem;

final readonly class FixtureAdminMenuProvider implements AdminMenuProviderInterface
{
    /**
     * @return list<AdminMenuItem>
     */
    public function items(): array
    {
        return [
            new AdminMenuItem(
                id: 'fixture_mod.notes',
                label: 'Fixture Notes',
                path: FixtureRouteProvider::ADMIN_PATH,
                group: 'Extensions',
                weight: 50,
                requiredPermission: 'fixture_mod.notes.read',
            ),
        ];
    }
}
