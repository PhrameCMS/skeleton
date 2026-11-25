<?php

declare(strict_types=1);

namespace App\Tests\Fixtures;

use PhrameCms\Core\Contract\ContainerBuilderInterface;
use PhrameCms\Core\Contract\ModuleInterface;
use Psr\Container\ContainerInterface;

final readonly class ConfigurableNameModule implements ModuleInterface
{
    public function __construct(
        private string $moduleName,
    ) {}

    public function name(): string
    {
        return $this->moduleName;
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
