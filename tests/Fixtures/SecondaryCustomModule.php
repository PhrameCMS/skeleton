<?php

declare(strict_types=1);

namespace App\Tests\Fixtures;

use PhrameCms\Core\Contract\ContainerBuilderInterface;
use PhrameCms\Core\Contract\ModuleInterface;
use Psr\Container\ContainerInterface;

final readonly class SecondaryCustomModule implements ModuleInterface
{
    public const string NAME = 'acme.secondary';

    public function name(): string
    {
        return self::NAME;
    }

    /**
     * @return list<string>
     */
    public function dependencies(): array
    {
        return [];
    }

    public function register(ContainerBuilderInterface $builder): void
    {
        $builder->singleton('acme.secondary.marker', static fn(): string => 'secondary-ok');
    }

    public function boot(ContainerInterface $container): void {}
}
