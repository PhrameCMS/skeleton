<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\FixtureMod;

use PhrameCms\Admin\AdminModule;
use PhrameCms\Admin\Contract\AdminMenuProviderInterface;
use PhrameCms\Admin\Contract\AdminTemplateNamespaceProviderInterface;
use PhrameCms\Config\ConfigModule;
use PhrameCms\Config\Contract\ConfigSchemaProviderInterface;
use PhrameCms\Core\Contract\ContainerBuilderInterface;
use PhrameCms\Core\Contract\EventSubscriberInterface;
use PhrameCms\Core\Contract\ModuleInterface;
use PhrameCms\Core\Contract\TaggedContainerInterface;
use PhrameCms\Core\Operation\OperationRegistry;
use PhrameCms\Database\Contract\SchemaInstallerInterface;
use PhrameCms\Database\DatabaseModule;
use PhrameCms\Entity\Contract\FieldTypeInterface;
use PhrameCms\Entity\EntityModule;
use PhrameCms\Form\Contract\FieldFormWidgetInterface;
use PhrameCms\Form\FormModule;
use PhrameCms\Mcp\Contract\McpResourceProviderInterface;
use PhrameCms\Mcp\McpModule;
use PhrameCms\Routing\Contract\RouteProviderInterface;
use PhrameCms\Routing\RoutingModule;
use Psr\Container\ContainerInterface;

final readonly class FixtureModModule implements ModuleInterface
{
    public const string NAME = 'fixture.mod';

    public function name(): string
    {
        return self::NAME;
    }

    /**
     * @return list<string>
     */
    public function dependencies(): array
    {
        return [
            DatabaseModule::NAME,
            ConfigModule::NAME,
            RoutingModule::NAME,
            EntityModule::NAME,
            FormModule::NAME,
            McpModule::NAME,
            AdminModule::NAME,
        ];
    }

    public function register(ContainerBuilderInterface $builder): void
    {
        $builder->autowire(FixtureBootProbe::class);
        $builder->autowire(FixtureNoteRepository::class);
        $builder->autowire(FixtureController::class);

        $builder->autowire(FixtureSchemaInstaller::class, [SchemaInstallerInterface::SERVICE_TAG]);
        $builder->autowire(MoneyFieldType::class, [FieldTypeInterface::SERVICE_TAG]);
        $builder->autowire(MoneyFieldWidget::class, [FieldFormWidgetInterface::SERVICE_TAG]);
        $builder->autowire(FixtureConfigSchemaProvider::class, [ConfigSchemaProviderInterface::SERVICE_TAG]);
        $builder->autowire(FixtureNoteCreateOperation::class, [OperationRegistry::OPERATION_TAG]);
        $builder->autowire(FixtureEntitySubscriber::class, [EventSubscriberInterface::SERVICE_TAG]);
        $builder->autowire(FixtureRouteProvider::class, [RouteProviderInterface::SERVICE_TAG]);
        $builder->autowire(FixtureAdminMenuProvider::class, [AdminMenuProviderInterface::SERVICE_TAG]);
        $builder->autowire(FixtureTemplateNamespaceProvider::class, [AdminTemplateNamespaceProviderInterface::SERVICE_TAG]);
        $builder->autowire(FixtureMcpResourceProvider::class, [McpResourceProviderInterface::SERVICE_TAG]);
    }

    public function boot(ContainerInterface $container): void
    {
        if (!$container instanceof TaggedContainerInterface) {
            return;
        }

        $probe = $container->getTyped(FixtureBootProbe::class, FixtureBootProbe::class);
        $probe->resolvedRepository = $container->getTyped(FixtureNoteRepository::class, FixtureNoteRepository::class);

        $installerNames = [];
        foreach ($container->taggedAs(SchemaInstallerInterface::SERVICE_TAG, SchemaInstallerInterface::class) as $installer) {
            $installerNames[] = $installer->name();
        }

        $probe->discoveredInstallers = $installerNames;
        $probe->booted = true;
    }
}
