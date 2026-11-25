<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\FixtureMod;

final class FixtureBootProbe
{
    public bool $booted = false;

    /** @var list<string> */
    public array $discoveredInstallers = [];

    public ?FixtureNoteRepository $resolvedRepository = null;
}
