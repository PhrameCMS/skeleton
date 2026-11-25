<?php

declare(strict_types=1);

namespace App\Tests\Fixtures;

use Nyholm\Psr7\Response;
use PhrameCms\Cli\CliApplication;
use PhrameCms\Cli\Contract\CommandInterface;
use PhrameCms\Cli\ExitCode;
use PhrameCms\Cli\Input\ArgumentDefinition;
use PhrameCms\Cli\Input\CliInput;
use PhrameCms\Cli\Input\OptionDefinition;
use PhrameCms\Cli\Output\CliOutputInterface;
use PhrameCms\Core\Contract\ContainerBuilderInterface;
use PhrameCms\Core\Contract\ModuleInterface;
use PhrameCms\Core\Contract\OperationInterface;
use PhrameCms\Core\Operation\ExecutionContext;
use PhrameCms\Core\Operation\OperationMetadata;
use PhrameCms\Core\Operation\OperationRegistry;
use PhrameCms\Core\Operation\OperationResult;
use PhrameCms\Database\Contract\ConnectionInterface;
use PhrameCms\Database\Contract\SchemaInstallerInterface;
use PhrameCms\Database\DatabaseModule;
use PhrameCms\Database\Schema\ColumnType;
use PhrameCms\Database\Schema\TableBlueprint;
use PhrameCms\Routing\Contract\RouteProviderInterface;
use PhrameCms\Routing\Route;
use PhrameCms\Routing\RouteCollection;
use PhrameCms\Routing\RoutingModule;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;

final readonly class FullStackCustomModule implements ModuleInterface
{
    public const string NAME = 'acme.widgets';
    public const string TABLE_NAME = 'acme_widgets';
    public const string ROUTE_PATH = '/custom/widgets/ping';
    public const string CLI_COMMAND = 'widgets:ping';
    public const string OPERATION_NAME = 'widgets.ping';

    public function __construct(
        public string $greeting = 'hello',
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
            RoutingModule::NAME,
            'phrame.cli',
        ];
    }

    public function register(ContainerBuilderInterface $builder): void
    {
        $greeting = $this->greeting;

        $builder->singleton('acme.widgets.greeting', static fn(): string => $greeting);

        $builder->singleton(
            'acme.widgets.schema_installer',
            static function (ContainerInterface $container): SchemaInstallerInterface {
                $connection = $container->get(ConnectionInterface::class);
                if (!$connection instanceof ConnectionInterface) {
                    throw new RuntimeException('Expected ConnectionInterface.');
                }

                return new class ($connection) implements SchemaInstallerInterface {
                    public function __construct(private readonly ConnectionInterface $connection) {}

                    public function name(): string
                    {
                        return FullStackCustomModule::NAME;
                    }

                    /** @return list<string> */
                    public function tables(): array
                    {
                        return [FullStackCustomModule::TABLE_NAME];
                    }

                    public function isInstalled(): bool
                    {
                        return $this->connection->schema()->hasTable(FullStackCustomModule::TABLE_NAME);
                    }

                    public function install(): void
                    {
                        if (!$this->connection->schema()->hasTable(FullStackCustomModule::TABLE_NAME)) {
                            $this->connection->schema()->createTable(
                                FullStackCustomModule::TABLE_NAME,
                                static function (TableBlueprint $table): void {
                                    $table->column('id', ColumnType::String, length: 64);
                                    $table->column('title', ColumnType::String, length: 255);
                                    $table->primaryKey('id');
                                },
                            );
                        }
                    }
                };
            },
            [SchemaInstallerInterface::SERVICE_TAG],
        );

        $builder->singleton(
            'acme.widgets.route_provider',
            static fn(): RouteProviderInterface => new class ($greeting) implements RouteProviderInterface {
                public function __construct(private readonly string $greeting) {}

                public function registerRoutes(RouteCollection $routes): void
                {
                    $greeting = $this->greeting;
                    $routes->add(new Route(
                        name: 'acme.widgets.ping',
                        methods: ['GET'],
                        path: FullStackCustomModule::ROUTE_PATH,
                        handler: static fn(): ResponseInterface => new Response(
                            200,
                            ['Content-Type' => 'application/json'],
                            json_encode([
                                'module' => FullStackCustomModule::NAME,
                                'greeting' => $greeting,
                            ], JSON_THROW_ON_ERROR),
                        ),
                    ));
                }
            },
            [RouteProviderInterface::SERVICE_TAG],
        );

        $builder->singleton(
            'acme.widgets.cli_command',
            static fn(): CommandInterface => new class ($greeting) implements CommandInterface {
                public function __construct(private readonly string $greeting) {}

                public function name(): string
                {
                    return FullStackCustomModule::CLI_COMMAND;
                }

                public function description(): string
                {
                    return 'Custom module ping command';
                }

                /** @return list<ArgumentDefinition> */
                public function arguments(): array
                {
                    return [];
                }

                /** @return list<OptionDefinition> */
                public function options(): array
                {
                    return [];
                }

                public function execute(CliInput $input, CliOutputInterface $output): ExitCode
                {
                    if ($output->isJsonMode()) {
                        $output->json([
                            'module' => FullStackCustomModule::NAME,
                            'greeting' => $this->greeting,
                        ]);

                        return ExitCode::Ok;
                    }

                    $output->writeln($this->greeting);

                    return ExitCode::Ok;
                }
            },
            [CliApplication::COMMAND_TAG],
        );

        $builder->singleton(
            'acme.widgets.operation',
            static fn(): OperationInterface => new class ($greeting) implements OperationInterface {
                public function __construct(private readonly string $greeting) {}

                public function metadata(): OperationMetadata
                {
                    return new OperationMetadata(
                        name: FullStackCustomModule::OPERATION_NAME,
                        description: 'Custom widgets ping operation',
                        inputSchema: [
                            'type' => 'object',
                            'properties' => [],
                            'additionalProperties' => false,
                        ],
                        outputSchema: [
                            'type' => 'object',
                            'properties' => [
                                'greeting' => ['type' => 'string'],
                            ],
                        ],
                        requiredPermissions: ['widgets.read'],
                    );
                }

                /** @param array<string, mixed> $input */
                public function execute(array $input, ExecutionContext $context): OperationResult
                {
                    return new OperationResult(data: [
                        'module' => FullStackCustomModule::NAME,
                        'greeting' => $this->greeting,
                    ]);
                }
            },
            [OperationRegistry::OPERATION_TAG],
        );
    }

    public function boot(ContainerInterface $container): void {}
}
