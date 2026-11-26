<?php

declare(strict_types=1);

namespace App;

use App\Command\SchemaInstallCommand;
use App\Command\SiteInstallCommand;
use App\Command\UserLoginCommand;
use App\Command\UserPasswordCommand;
use PhrameCms\Cli\CliApplication;
use PhrameCms\Core\Contract\ContainerBuilderInterface;
use PhrameCms\Core\Contract\ModuleInterface;
use PhrameCms\Core\Operation\OperationBus;
use PhrameCms\Database\DatabaseModule;
use PhrameCms\Database\Schema\SchemaInstallRunner;
use PhrameCms\User\Contract\OneTimeLoginManagerInterface;
use PhrameCms\User\Contract\RoleRepositoryInterface;
use PhrameCms\User\Contract\UserRepositoryInterface;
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

    public function __construct(
        private string $defaultBaseUrl = 'http://127.0.0.1:8080',
    ) {}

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
            UserModule::NAME,
            'phrame.cli',
        ];
    }

    public function register(ContainerBuilderInterface $builder): void
    {
        $builder->singleton(
            SiteInstallCommand::class,
            static fn(ContainerInterface $container): SiteInstallCommand => new SiteInstallCommand(
                schemaInstallRunner: self::resolveTyped($container, SchemaInstallRunner::class),
                roles: self::resolveTyped($container, RoleRepositoryInterface::class),
                users: self::resolveTyped($container, UserRepositoryInterface::class),
                agentTokenManager: self::resolveTyped($container, AgentTokenManager::class),
                clock: self::resolveTyped($container, ClockInterface::class),
            ),
            [CliApplication::COMMAND_TAG],
        );

        $builder->singleton(
            SchemaInstallCommand::class,
            static fn(ContainerInterface $container): SchemaInstallCommand => new SchemaInstallCommand(
                schemaInstallRunner: self::resolveTyped($container, SchemaInstallRunner::class),
            ),
            [CliApplication::COMMAND_TAG],
        );

        $builder->singleton(
            UserPasswordCommand::class,
            static fn(ContainerInterface $container): UserPasswordCommand => new UserPasswordCommand(
                operationBus: self::resolveTyped($container, OperationBus::class),
                users: self::resolveTyped($container, UserRepositoryInterface::class),
            ),
            [CliApplication::COMMAND_TAG],
        );

        $defaultBaseUrl = $this->defaultBaseUrl;
        $builder->singleton(
            UserLoginCommand::class,
            static fn(ContainerInterface $container): UserLoginCommand => new UserLoginCommand(
                users: self::resolveTyped($container, UserRepositoryInterface::class),
                oneTimeLoginManager: self::resolveTyped($container, OneTimeLoginManagerInterface::class),
                defaultBaseUrl: $defaultBaseUrl,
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
