<?php

declare(strict_types=1);

namespace App\Tests\Fixtures;

use PhrameCms\Core\Contract\ContainerBuilderInterface;
use PhrameCms\Core\Contract\ModuleInterface;
use Psr\Container\ContainerInterface;

abstract class AbstractInvalidModule implements ModuleInterface
{
    public function name(): string
    {
        return 'acme.abstract';
    }

    /**
     * @return list<string>
     */
    public function dependencies(): array
    {
        return [];
    }

    public function register(ContainerBuilderInterface $builder): void {}

    public function boot(ContainerInterface $container): void {}
}
