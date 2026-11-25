<?php

declare(strict_types=1);

namespace App;

use App\Command\SiteInstallCommand;
use PhrameCms\Cli\CliApplication;
use PhrameCms\Config\ConfigModule;
use PhrameCms\Config\Contract\ConfigStorageInterface;
use PhrameCms\Config\Contract\SnapshotStoreInterface;
use PhrameCms\Core\Contract\ContainerBuilderInterface;
use PhrameCms\Core\Contract\ModuleInterface;
use PhrameCms\Database\DatabaseModule;
use PhrameCms\Entity\EntityModule;
use PhrameCms\Entity\Storage\EntitySchemaInstaller;
use PhrameCms\Proposal\ProposalModule;
use PhrameCms\Proposal\Storage\ProposalSchemaInstaller;
use PhrameCms\User\Contract\RoleRepositoryInterface;
use PhrameCms\User\Contract\UserRepositoryInterface;
use PhrameCms\User\Schema\UserSchemaInstaller;
use PhrameCms\User\Security\AgentTokenManager;
use PhrameCms\User\UserModule;
use Psr\Clock\ClockInterface;
use Psr\Container\ContainerInterface;
use RuntimeException;

/**
 * Project-level module registering skeleton application services and CLI commands.
 */
final readonly class AppModule implements ModuleInterface
{
    public const string NAME = 'phrame.app';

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
            UserModule::NAME,
            EntityModule::NAME,
            ProposalModule::NAME,
            'phrame.cli',
        ];
    }

    public function register(ContainerBuilderInterface $builder): void
    {
        $builder->singleton(
            SiteInstallCommand::class,
            static fn(ContainerInterface $container): SiteInstallCommand => new SiteInstallCommand(
                configStorage: self::resolveTyped($container, ConfigStorageInterface::class),
                snapshotStore: self::resolveTyped($container, SnapshotStoreInterface::class),
                userSchemaInstaller: self::resolveTyped($container, UserSchemaInstaller::class),
                entitySchemaInstaller: self::resolveTyped($container, EntitySchemaInstaller::class),
                proposalSchemaInstaller: self::resolveTyped($container, ProposalSchemaInstaller::class),
                roles: self::resolveTyped($container, RoleRepositoryInterface::class),
                users: self::resolveTyped($container, UserRepositoryInterface::class),
                agentTokenManager: self::resolveTyped($container, AgentTokenManager::class),
                clock: self::resolveTyped($container, ClockInterface::class),
            ),
            [CliApplication::COMMAND_TAG],
        );
    }

    public function boot(ContainerInterface $container): void {}

    /**
     * @template T of object
     *
     * @param class-string<T> $type
     *
     * @return T
     */
    private static function resolveTyped(ContainerInterface $container, string $type): object
    {
        $service = $container->get($type);

        if (!$service instanceof $type) {
            throw new RuntimeException(sprintf(
                'Service "%s" must implement %s, got %s.',
                $type,
                $type,
                get_debug_type($service),
            ));
        }

        return $service;
    }
}
