<?php

declare(strict_types=1);

namespace App\Tests;

use App\AppBootstrap;
use App\AppConfig;
use App\Tests\Fixtures\FixtureMod\FixtureBootProbe;
use App\Tests\Fixtures\FixtureMod\FixtureEntitySubscriber;
use App\Tests\Fixtures\FixtureMod\FixtureMcpResourceProvider;
use App\Tests\Fixtures\FixtureMod\FixtureModModule;
use App\Tests\Fixtures\FixtureMod\FixtureNoteCreateOperation;
use App\Tests\Fixtures\FixtureMod\FixtureNoteRepository;
use App\Tests\Fixtures\FixtureMod\FixtureRouteProvider;
use App\Tests\Fixtures\FixtureMod\MoneyFieldType;
use Nyholm\Psr7\ServerRequest;
use PhrameCms\Admin\Http\AdminResponder;
use PhrameCms\Cli\CliApplication;
use PhrameCms\Cli\ExitCode;
use PhrameCms\Config\Exception\ConfigValidationException;
use PhrameCms\Core\Contract\ActorInterface;
use PhrameCms\Core\Contract\TaggedContainerInterface;
use PhrameCms\Core\Kernel;
use PhrameCms\Core\Operation\ExecutionContext;
use PhrameCms\Core\Operation\OperationBus;
use PhrameCms\Core\Operation\OperationRequest;
use PhrameCms\Database\Contract\ConnectionInterface;
use PhrameCms\Logging\Config\LoggingConfig;
use PhrameCms\Logging\Config\LogSink;
use PhrameCms\Mcp\Contract\McpServerInterface;
use PhrameCms\Mcp\Protocol\JsonRpcRequest;
use PhrameCms\Routing\HttpKernel;
use PhrameCms\Routing\Middleware\CsrfMiddleware;
use PhrameCms\User\Contract\TokenAuthenticatorInterface;
use PhrameCms\User\Http\SessionCookie;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * End-to-end in-process integration test proving a realistic custom module
 * registered declaratively via `config/modules.php` works across every PhrameCMS
 * extension point: DB schema installation, custom FieldType + Admin widget,
 * Operations (CLI/MCP/Proposals), Events & Alters, custom Routes & Admin UI,
 * custom Config Schema, custom MCP Resource, and Container DX helpers.
 */
final class CustomModuleIntegrationTest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/phrame-skeleton-custom-mod-' . bin2hex(random_bytes(8));
        mkdir($this->tempDir . '/config', 0o775, true);

        $modulesConfig = sprintf(
            "<?php\n\ndeclare(strict_types=1);\n\nreturn [\n    %s::class,\n];\n",
            FixtureModModule::class,
        );
        file_put_contents($this->tempDir . '/config/modules.php', $modulesConfig);
    }

    protected function tearDown(): void
    {
        if (!is_dir($this->tempDir)) {
            return;
        }

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->tempDir, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($iterator as $item) {
            if ($item instanceof SplFileInfo) {
                if ($item->isDir()) {
                    rmdir($item->getPathname());
                } else {
                    unlink($item->getPathname());
                }
            }
        }

        rmdir($this->tempDir);
    }

    public function testCustomModuleExercisesAllExtensionPointsEndToEndInMemory(): void
    {
        $this->runFullIntegrationScenario('memory://');
    }

    public function testCustomModuleExercisesAllExtensionPointsEndToEndOnSqlite(): void
    {
        if (!extension_loaded('pdo_sqlite')) {
            self::markTestSkipped('ext-pdo_sqlite is not loaded in this PHP environment.');
        }

        $this->runFullIntegrationScenario('sqlite:' . $this->tempDir . '/var/custom-mod.sqlite');
    }

    private function runFullIntegrationScenario(string $dsn): void
    {
        $kernel = $this->bootProject($dsn);
        $container = $kernel->container();
        self::assertInstanceOf(TaggedContainerInterface::class, $container);

        // 1. Container DX (autowire + getTyped + taggedAs) and declarative config/modules.php discovery
        $probe = $container->getTyped(FixtureBootProbe::class, FixtureBootProbe::class);
        self::assertTrue($probe->booted);
        self::assertInstanceOf(FixtureNoteRepository::class, $probe->resolvedRepository);
        self::assertContains(FixtureModModule::NAME, $probe->discoveredInstallers);

        $cli = $container->getTyped(CliApplication::class, CliApplication::class);
        $connection = $container->getTyped(ConnectionInterface::class, ConnectionInterface::class);
        $operationBus = $container->getTyped(OperationBus::class, OperationBus::class);
        $httpKernel = $container->getTyped(HttpKernel::class, HttpKernel::class);
        $mcpServer = $container->getTyped(McpServerInterface::class, McpServerInterface::class);
        $tokenAuthenticator = $container->getTyped(TokenAuthenticatorInterface::class, TokenAuthenticatorInterface::class);
        $notes = $container->getTyped(FixtureNoteRepository::class, FixtureNoteRepository::class);
        $subscriber = $container->getTyped(FixtureEntitySubscriber::class, FixtureEntitySubscriber::class);

        // 2. Database schema installation via both `schema:install` and `site:install`
        self::assertFalse($connection->schema()->hasTable(FixtureNoteRepository::TABLE));

        [$schemaExit, $schemaStdout, $schemaStderr] = $this->runCli($cli, ['bin/phrame', 'schema:install', '--json']);
        self::assertSame(ExitCode::Ok, $schemaExit, $schemaStderr);
        self::assertSame('', $schemaStderr);
        $schemaPayload = $this->decodeJsonObject($schemaStdout);
        self::assertTrue($schemaPayload['ok']);
        self::assertIsArray($schemaPayload['installers']);
        self::assertContains(FixtureModModule::NAME, $schemaPayload['installers']);
        self::assertIsArray($schemaPayload['tables']);
        self::assertContains(FixtureNoteRepository::TABLE, $schemaPayload['tables']);
        self::assertTrue($connection->schema()->hasTable(FixtureNoteRepository::TABLE));

        [$installExit, $installStdout, $installStderr] = $this->runCli($cli, [
            'bin/phrame',
            'site:install',
            '--admin-user=admin',
            '--admin-password=super-secret-pass',
            '--issue-agent-token',
            '--agent-scopes=*',
            '--json',
        ]);
        self::assertSame(ExitCode::Ok, $installExit, $installStderr);
        self::assertSame('', $installStderr);
        $installPayload = $this->decodeJsonObject($installStdout);
        self::assertTrue($installPayload['ok']);
        self::assertIsArray($installPayload['schema_installers']);
        self::assertContains(FixtureModModule::NAME, $installPayload['schema_installers']);
        self::assertIsArray($installPayload['schemas_installed']);
        self::assertContains(FixtureNoteRepository::TABLE, $installPayload['schemas_installed']);

        self::assertIsArray($installPayload['agent_token']);
        $agentToken = $installPayload['agent_token']['plaintext_token'];
        self::assertIsString($agentToken);
        self::assertNotSame('', $agentToken);
        $actor = $tokenAuthenticator->authenticate($agentToken);

        // 3. Custom ConfigSchemaProviderInterface (`fixture_mod.`) validation
        $validConfig = $operationBus->execute(new OperationRequest(
            operation: 'config.set',
            input: [
                'name' => 'fixture_mod.settings',
                'data' => [
                    'enabled' => true,
                    'default_currency' => 'USD',
                ],
            ],
            context: $this->contextFor($actor),
        ));
        self::assertSame('fixture_mod.settings', $validConfig->data['name']);

        try {
            $operationBus->execute(new OperationRequest(
                operation: 'config.set',
                input: [
                    'name' => 'fixture_mod.settings',
                    'data' => [
                        'enabled' => 'yes',
                        'default_currency' => 'invalid',
                    ],
                ],
                context: $this->contextFor($actor),
            ));
            self::fail('Expected ConfigValidationException for invalid fixture_mod.settings config.');
        } catch (ConfigValidationException $e) {
            self::assertStringContainsString('/enabled', $e->getMessage());
            self::assertStringContainsString('/default_currency', $e->getMessage());
        }

        // 4. Create content model using custom `money` FieldTypeInterface & verify BundleSchemaAlterEvent
        $this->provisionCatalogProductSchema($operationBus, $actor);

        $schemaResponse = $httpKernel->handle(
            (new ServerRequest('GET', '/api/v1/schema/entities/catalog/product'))
                ->withHeader('Authorization', 'Bearer ' . $agentToken),
        );
        self::assertSame(200, $schemaResponse->getStatusCode(), (string) $schemaResponse->getBody());
        $schemaDoc = $this->decodeJsonObject((string) $schemaResponse->getBody());
        $compiledSchema = $schemaDoc;
        if (isset($schemaDoc['data']) && is_array($schemaDoc['data']) && isset($schemaDoc['data']['attributes']) && is_array($schemaDoc['data']['attributes']) && is_array($schemaDoc['data']['attributes']['schema'] ?? null)) {
            $compiledSchema = $schemaDoc['data']['attributes']['schema'];
        } elseif (is_array($schemaDoc['schema'] ?? null)) {
            $compiledSchema = $schemaDoc['schema'];
        }
        self::assertTrue($compiledSchema['x-fixture-mod-altered'] ?? false);
        self::assertSame(FixtureModModule::NAME, $compiledSchema['x-fixture-mod-source'] ?? null);
        self::assertIsArray($compiledSchema['properties'] ?? null);
        self::assertIsArray($compiledSchema['properties']['price'] ?? null);
        self::assertSame('object', $compiledSchema['properties']['price']['type'] ?? null);

        // 5. Admin UI session login + Custom FieldFormWidgetInterface (`@fixture_mod/widgets/money.html.twig`)
        //    + EntityPreSaveEvent (enrichment) & EntityPostSaveEvent (post-commit side effect)
        $sessionCookie = $this->loginAdmin($httpKernel, 'admin', 'super-secret-pass');

        $createFormResponse = $httpKernel->handle(
            (new ServerRequest('GET', '/admin/content/catalog/product/create'))
                ->withCookieParams([SessionCookie::DEFAULT_NAME => $sessionCookie]),
        );
        self::assertSame(200, $createFormResponse->getStatusCode());
        $createFormHtml = (string) $createFormResponse->getBody();
        self::assertStringContainsString('data-fixture-money-widget="1"', $createFormHtml);
        self::assertStringContainsString('data-widget-field="price"', $createFormHtml);
        $csrfToken = $this->extractCsrfToken($createFormHtml);
        self::assertNotSame('', $csrfToken);

        // Invalid custom widget input returns 422 HTML with validation error
        $invalidSubmitResponse = $httpKernel->handle(
            (new ServerRequest('POST', '/admin/content/catalog/product/create'))
                ->withCookieParams([SessionCookie::DEFAULT_NAME => $sessionCookie])
                ->withHeader('Content-Type', 'application/x-www-form-urlencoded')
                ->withParsedBody([
                    '_csrf' => $csrfToken,
                    'fields' => [
                        'title' => 'Widget Hat',
                        'summary' => '',
                        'price' => 'not-a-price',
                    ],
                ]),
        );
        self::assertSame(422, $invalidSubmitResponse->getStatusCode());
        self::assertStringContainsString('Money input must be formatted like', (string) $invalidSubmitResponse->getBody());

        // Valid create via Admin HTML form (empty summary -> enriched by EntityPreSaveEvent)
        $createSubmitResponse = $httpKernel->handle(
            (new ServerRequest('POST', '/admin/content/catalog/product/create'))
                ->withCookieParams([SessionCookie::DEFAULT_NAME => $sessionCookie])
                ->withHeader('Content-Type', 'application/x-www-form-urlencoded')
                ->withParsedBody([
                    '_csrf' => $csrfToken,
                    'fields' => [
                        'title' => 'Widget Hat',
                        'summary' => '',
                        'price' => '19.99 USD',
                    ],
                ]),
        );
        self::assertSame(302, $createSubmitResponse->getStatusCode());
        $createdLocation = $createSubmitResponse->getHeaderLine('Location');
        self::assertMatchesRegularExpression('#^/admin/content/catalog/product/([^/]+)/edit\?status=created$#', $createdLocation);
        preg_match('#^/admin/content/catalog/product/([^/]+)/edit#', $createdLocation, $idMatch);
        $adminEntityId = rawurldecode($idMatch[1] ?? '');
        self::assertNotSame('', $adminEntityId);

        // Edit form renders custom widget pre-populated with formatted value from MoneyFieldWidget::formatForForm()
        $editFormResponse = $httpKernel->handle(
            (new ServerRequest('GET', sprintf('/admin/content/catalog/product/%s/edit', rawurlencode($adminEntityId))))
                ->withCookieParams([SessionCookie::DEFAULT_NAME => $sessionCookie]),
        );
        self::assertSame(200, $editFormResponse->getStatusCode());
        $editFormHtml = (string) $editFormResponse->getBody();
        self::assertStringContainsString('data-fixture-money-widget="1"', $editFormHtml);
        self::assertStringContainsString('value="19.99 USD"', $editFormHtml);
        self::assertStringContainsString('Enriched summary for Widget Hat', $editFormHtml);

        // Submit edit via Admin HTML form changing price to EUR
        $editSubmitResponse = $httpKernel->handle(
            (new ServerRequest('POST', sprintf('/admin/content/catalog/product/%s/edit', rawurlencode($adminEntityId))))
                ->withCookieParams([SessionCookie::DEFAULT_NAME => $sessionCookie])
                ->withHeader('Content-Type', 'application/x-www-form-urlencoded')
                ->withParsedBody([
                    '_csrf' => $csrfToken,
                    'fields' => [
                        'title' => 'Widget Hat Pro',
                        'summary' => '',
                        'price' => '24.50 EUR',
                    ],
                ]),
        );
        self::assertSame(302, $editSubmitResponse->getStatusCode());

        // Verify EntityPostSaveEvent recorded both create & update post-commit side effects in custom DB table
        self::assertContains('created:' . $adminEntityId, $subscriber->postSaveEvents);
        self::assertContains('updated:' . $adminEntityId, $subscriber->postSaveEvents);
        self::assertNotNull($notes->findBySlug('post-save-created-' . strtolower($adminEntityId)));
        self::assertNotNull($notes->findBySlug('post-save-updated-' . strtolower($adminEntityId)));

        // 6. Read & write custom field via `/api/v1/content/catalog/product` REST API
        $apiGetResponse = $httpKernel->handle(
            (new ServerRequest('GET', sprintf('/api/v1/content/catalog/product/%s', rawurlencode($adminEntityId))))
                ->withHeader('Authorization', 'Bearer ' . $agentToken),
        );
        self::assertSame(200, $apiGetResponse->getStatusCode(), (string) $apiGetResponse->getBody());
        $apiGetDoc = $this->decodeJsonObject((string) $apiGetResponse->getBody());
        self::assertIsArray($apiGetDoc['data']);
        self::assertIsArray($apiGetDoc['data']['attributes']);
        self::assertSame(
            ['amount_cents' => 2450, 'currency' => 'EUR'],
            $apiGetDoc['data']['attributes']['price'] ?? null,
        );
        self::assertSame(
            'Enriched summary for Widget Hat Pro',
            $apiGetDoc['data']['attributes']['summary'] ?? null,
        );
        self::assertIsString($apiGetDoc['data']['attributes']['created_at'] ?? null);
        self::assertIsString($apiGetDoc['data']['attributes']['updated_at'] ?? null);
        self::assertArrayNotHasKey('createdAt', $apiGetDoc['data']['attributes']);
        self::assertArrayNotHasKey('updatedAt', $apiGetDoc['data']['attributes']);
        self::assertIsArray($apiGetDoc['data']['meta'] ?? null);
        self::assertIsString($apiGetDoc['data']['meta']['revision_id'] ?? null);
        self::assertArrayNotHasKey('revisionId', $apiGetDoc['data']['meta']);

        $apiCreateResponse = $httpKernel->handle(
            (new ServerRequest(
                'POST',
                '/api/v1/content/catalog/product',
                [
                    'Authorization' => 'Bearer ' . $agentToken,
                    'Content-Type' => 'application/json',
                ],
                json_encode([
                    'fields' => [
                        'title' => 'API Mug',
                        'price' => [
                            'amount_cents' => 1200,
                            'currency' => 'DKK',
                        ],
                    ],
                ], JSON_THROW_ON_ERROR),
            )),
        );
        self::assertSame(201, $apiCreateResponse->getStatusCode(), (string) $apiCreateResponse->getBody());
        $apiCreatedDoc = $this->decodeJsonObject((string) $apiCreateResponse->getBody());
        self::assertIsArray($apiCreatedDoc['data']);
        $apiEntityId = $apiCreatedDoc['data']['id'];
        self::assertIsString($apiEntityId);
        self::assertIsArray($apiCreatedDoc['data']['attributes']);
        self::assertSame(
            ['amount_cents' => 1200, 'currency' => 'DKK'],
            $apiCreatedDoc['data']['attributes']['price'] ?? null,
        );
        self::assertSame(
            'Enriched summary for API Mug',
            $apiCreatedDoc['data']['attributes']['summary'] ?? null,
        );

        $apiPatchResponse = $httpKernel->handle(
            (new ServerRequest(
                'PATCH',
                sprintf('/api/v1/content/catalog/product/%s', rawurlencode($apiEntityId)),
                [
                    'Authorization' => 'Bearer ' . $agentToken,
                    'Content-Type' => 'application/json',
                ],
                json_encode([
                    'fields' => [
                        'price' => [
                            'amount_cents' => 1550,
                            'currency' => 'DKK',
                        ],
                    ],
                ], JSON_THROW_ON_ERROR),
            )),
        );
        self::assertSame(200, $apiPatchResponse->getStatusCode(), (string) $apiPatchResponse->getBody());
        $apiPatchedDoc = $this->decodeJsonObject((string) $apiPatchResponse->getBody());
        self::assertIsArray($apiPatchedDoc['data']);
        self::assertIsArray($apiPatchedDoc['data']['attributes']);
        self::assertSame(
            ['amount_cents' => 1550, 'currency' => 'DKK'],
            $apiPatchedDoc['data']['attributes']['price'] ?? null,
        );

        // 7. Custom Operation (`fixture_mod.note.create`) via CLI `op:run`, MCP `tools/call` (dry_run + live),
        //    and Proposals (`proposal.create` -> `proposal.approve`)
        [$opCliExit, $opCliStdout, $opCliStderr] = $this->runCli($cli, [
            'bin/phrame',
            'op:run',
            FixtureNoteCreateOperation::NAME,
            '--input=' . json_encode(['slug' => 'cli-note', 'body' => 'Created via CLI op:run', 'source' => 'cli'], JSON_THROW_ON_ERROR),
            '--scopes=' . FixtureNoteCreateOperation::PERMISSION,
            '--json',
        ]);
        self::assertSame(ExitCode::Ok, $opCliExit, $opCliStderr);
        self::assertSame('', $opCliStderr);
        $opCliPayload = $this->decodeJsonObject($opCliStdout);
        self::assertTrue($opCliPayload['ok']);
        self::assertFalse($opCliPayload['dry_run']);
        self::assertArrayNotHasKey('dryRun', $opCliPayload);
        self::assertNotNull($notes->findBySlug('cli-note'));

        // MCP `tools/call` dry_run: true (no persistence)
        $mcpDryRunResponse = $mcpServer->handle(
            new JsonRpcRequest(
                jsonrpc: '2.0',
                id: 101,
                method: 'tools/call',
                params: [
                    'name' => FixtureNoteCreateOperation::NAME,
                    'arguments' => [
                        'slug' => 'mcp-note',
                        'body' => 'Created via MCP tools/call',
                        'source' => 'mcp',
                        'dry_run' => true,
                    ],
                ],
            ),
            $actor,
        );
        self::assertNotNull($mcpDryRunResponse);
        $mcpDryRunPayload = $this->decodeMcpToolPayload($mcpDryRunResponse->result);
        self::assertTrue($mcpDryRunPayload['dry_run']);
        self::assertIsArray($mcpDryRunPayload['data']);
        self::assertFalse($mcpDryRunPayload['data']['created']);
        $mcpNoteBeforeLive = $notes->findBySlug('mcp-note');
        self::assertNull($mcpNoteBeforeLive);

        // MCP `tools/call` live (persists to custom DB table)
        $mcpLiveResponse = $mcpServer->handle(
            new JsonRpcRequest(
                jsonrpc: '2.0',
                id: 102,
                method: 'tools/call',
                params: [
                    'name' => FixtureNoteCreateOperation::NAME,
                    'arguments' => [
                        'slug' => 'mcp-note',
                        'body' => 'Created via MCP tools/call',
                        'source' => 'mcp',
                    ],
                ],
            ),
            $actor,
        );
        self::assertNotNull($mcpLiveResponse);
        $mcpLivePayload = $this->decodeMcpToolPayload($mcpLiveResponse->result);
        self::assertFalse($mcpLivePayload['dry_run']);
        self::assertIsArray($mcpLivePayload['data']);
        self::assertTrue($mcpLivePayload['data']['created']);
        $mcpNoteAfterLive = $notes->findBySlug('mcp-note');
        self::assertNotNull($mcpNoteAfterLive);

        // Proposals: stage via `proposal.create` (no DB write yet) -> approve via `proposal.approve` (writes row)
        $stagedProposal = $operationBus->execute(new OperationRequest(
            operation: 'proposal.create',
            input: [
                'operation' => FixtureNoteCreateOperation::NAME,
                'input' => [
                    'slug' => 'proposal-note',
                    'body' => 'Approved through proposal workflow',
                    'source' => 'proposal',
                ],
                'reason' => 'Stage custom module operation for human review',
            ],
            context: $this->contextFor($actor),
        ));
        self::assertTrue($stagedProposal->data['created']);
        self::assertIsArray($stagedProposal->data['proposal']);
        $proposalId = $stagedProposal->data['proposal']['id'];
        self::assertIsString($proposalId);
        self::assertSame('pending', $stagedProposal->data['proposal']['status']);
        $proposalNoteBeforeApprove = $notes->findBySlug('proposal-note');
        self::assertNull($proposalNoteBeforeApprove);

        $approvedProposal = $operationBus->execute(new OperationRequest(
            operation: 'proposal.approve',
            input: [
                'id' => $proposalId,
                'review_note' => 'Looks good to apply.',
            ],
            context: $this->contextFor($actor),
        ));
        self::assertIsArray($approvedProposal->data['proposal']);
        self::assertSame('approved', $approvedProposal->data['proposal']['status']);
        self::assertFalse($approvedProposal->data['stale']);
        $approvedNote = $notes->findBySlug('proposal-note');
        self::assertNotNull($approvedNote);
        self::assertSame('Approved through proposal workflow', $approvedNote['body']);

        // 8. Custom Routes (public route + session-authenticated Admin page via AdminResponder::renderPage)
        //    and AdminMenuProviderInterface sidebar link
        $publicResponse = $httpKernel->handle(new ServerRequest('GET', FixtureRouteProvider::PUBLIC_PATH));
        self::assertSame(200, $publicResponse->getStatusCode());
        $publicPayload = $this->decodeJsonObject((string) $publicResponse->getBody());
        self::assertSame(FixtureModModule::NAME, $publicPayload['module']);
        self::assertTrue($publicPayload['public']);
        self::assertSame($notes->count(), $publicPayload['note_count']);

        $unauthAdminPage = $httpKernel->handle(new ServerRequest('GET', FixtureRouteProvider::ADMIN_PATH));
        self::assertSame(302, $unauthAdminPage->getStatusCode());
        self::assertSame('/admin/login', $unauthAdminPage->getHeaderLine('Location'));

        $adminPageResponse = $httpKernel->handle(
            (new ServerRequest('GET', FixtureRouteProvider::ADMIN_PATH))
                ->withCookieParams([SessionCookie::DEFAULT_NAME => $sessionCookie]),
        );
        self::assertSame(200, $adminPageResponse->getStatusCode());
        self::assertSame(AdminResponder::HTML_CONTENT_TYPE, $adminPageResponse->getHeaderLine('Content-Type'));
        $adminPageHtml = (string) $adminPageResponse->getBody();
        self::assertStringContainsString('data-fixture-mod-page="1"', $adminPageHtml);
        self::assertStringContainsString('Extensions', $adminPageHtml);
        self::assertStringContainsString('href="' . FixtureRouteProvider::ADMIN_PATH . '"', $adminPageHtml);
        self::assertStringContainsString('Fixture Notes', $adminPageHtml);
        self::assertStringContainsString('data-note-slug="cli-note"', $adminPageHtml);
        self::assertStringContainsString('data-note-slug="mcp-note"', $adminPageHtml);
        self::assertStringContainsString('data-note-slug="proposal-note"', $adminPageHtml);

        // 9. Custom MCP Resource (`McpResourceProviderInterface`: `phrame://fixture_mod/notes`)
        $resourcesListResponse = $mcpServer->handle(
            new JsonRpcRequest(jsonrpc: '2.0', id: 201, method: 'resources/list', params: []),
            $actor,
        );
        self::assertNotNull($resourcesListResponse);
        self::assertIsArray($resourcesListResponse->result);
        self::assertIsArray($resourcesListResponse->result['resources'] ?? null);
        $resourceUris = array_column($resourcesListResponse->result['resources'], 'uri');
        self::assertContains(FixtureMcpResourceProvider::RESOURCE_URI, $resourceUris);

        $resourceReadResponse = $mcpServer->handle(
            new JsonRpcRequest(
                jsonrpc: '2.0',
                id: 202,
                method: 'resources/read',
                params: ['uri' => FixtureMcpResourceProvider::RESOURCE_URI],
            ),
            $actor,
        );
        self::assertNotNull($resourceReadResponse);
        self::assertIsArray($resourceReadResponse->result);
        self::assertIsArray($resourceReadResponse->result['contents'] ?? null);
        $firstContent = $resourceReadResponse->result['contents'][0] ?? null;
        self::assertIsArray($firstContent);
        self::assertSame(FixtureMcpResourceProvider::RESOURCE_URI, $firstContent['uri'] ?? null);
        self::assertSame('application/json', $firstContent['mimeType'] ?? null);
        $resourceText = $firstContent['text'] ?? '';
        self::assertIsString($resourceText);
        $resourceData = $this->decodeJsonObject($resourceText);
        self::assertSame(FixtureModModule::NAME, $resourceData['module']);
        self::assertIsArray($resourceData['notes']);
        $slugs = array_column($resourceData['notes'], 'slug');
        self::assertContains('cli-note', $slugs);
        self::assertContains('mcp-note', $slugs);
        self::assertContains('proposal-note', $slugs);
    }

    private function bootProject(string $dsn): Kernel
    {
        return AppBootstrap::boot(new AppConfig(
            projectRoot: $this->tempDir,
            dsn: $dsn,
            configSyncDir: $this->tempDir . '/config/sync',
            debug: false,
            discoverComposerModules: false,
            logging: new LoggingConfig(sinks: [LogSink::Null], registerErrorHandlers: false),
        ));
    }

    private function provisionCatalogProductSchema(OperationBus $operationBus, ActorInterface $actor): void
    {
        $operationBus->execute(new OperationRequest(
            operation: 'entity_type.create',
            input: [
                'id' => 'catalog',
                'label' => 'Catalog',
            ],
            context: $this->contextFor($actor),
        ));

        $operationBus->execute(new OperationRequest(
            operation: 'bundle.create',
            input: [
                'entity_type' => 'catalog',
                'id' => 'product',
                'label' => 'Product',
            ],
            context: $this->contextFor($actor),
        ));

        foreach ([
            ['name' => 'title', 'type' => 'string'],
            ['name' => 'summary', 'type' => 'string'],
            ['name' => 'price', 'type' => MoneyFieldType::TYPE],
        ] as $field) {
            $operationBus->execute(new OperationRequest(
                operation: 'field_storage.create',
                input: [
                    'entity_type' => 'catalog',
                    'name' => $field['name'],
                    'type' => $field['type'],
                ],
                context: $this->contextFor($actor),
            ));
        }

        $operationBus->execute(new OperationRequest(
            operation: 'field_instance.attach',
            input: [
                'entity_type' => 'catalog',
                'bundle' => 'product',
                'field_name' => 'title',
                'label' => 'Title',
                'required' => true,
            ],
            context: $this->contextFor($actor),
        ));

        $operationBus->execute(new OperationRequest(
            operation: 'field_instance.attach',
            input: [
                'entity_type' => 'catalog',
                'bundle' => 'product',
                'field_name' => 'summary',
                'label' => 'Summary',
                'required' => false,
            ],
            context: $this->contextFor($actor),
        ));

        $operationBus->execute(new OperationRequest(
            operation: 'field_instance.attach',
            input: [
                'entity_type' => 'catalog',
                'bundle' => 'product',
                'field_name' => 'price',
                'label' => 'Price',
                'required' => true,
            ],
            context: $this->contextFor($actor),
        ));
    }

    private function loginAdmin(HttpKernel $httpKernel, string $username, string $password): string
    {
        $formResponse = $httpKernel->handle(new ServerRequest('GET', '/admin/login'));
        self::assertSame(200, $formResponse->getStatusCode());

        $csrfCookie = self::extractCookie($formResponse, CsrfMiddleware::DEFAULT_COOKIE_NAME);
        $csrfToken = $this->extractCsrfToken((string) $formResponse->getBody());
        self::assertNotSame('', $csrfCookie);
        self::assertSame($csrfCookie, $csrfToken);

        $response = $httpKernel->handle(
            (new ServerRequest('POST', '/admin/login'))
                ->withHeader('Content-Type', 'application/x-www-form-urlencoded')
                ->withCookieParams([CsrfMiddleware::DEFAULT_COOKIE_NAME => $csrfCookie])
                ->withParsedBody([
                    'username' => $username,
                    'password' => $password,
                    CsrfMiddleware::CSRF_FIELD => $csrfToken,
                ]),
        );

        self::assertSame(302, $response->getStatusCode());
        self::assertSame('/admin', $response->getHeaderLine('Location'));

        $sessionCookie = self::extractSessionCookie($response);
        self::assertNotSame('', $sessionCookie);

        return $sessionCookie;
    }

    private function extractCsrfToken(string $html): string
    {
        if (preg_match('/name="_csrf"\s+value="([^"]+)"/', $html, $matches) === 1) {
            return html_entity_decode($matches[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }

        return '';
    }

    private static function extractSessionCookie(ResponseInterface $response): string
    {
        return self::extractCookie($response, SessionCookie::DEFAULT_NAME);
    }

    private static function extractCookie(ResponseInterface $response, string $cookieName): string
    {
        $pattern = sprintf('/(?:^|;\s*)%s=([^;]+)/', preg_quote($cookieName, '/'));

        foreach ($response->getHeader('Set-Cookie') as $header) {
            if (preg_match($pattern, $header, $matches) === 1) {
                return $matches[1];
            }
        }

        return '';
    }

    private function contextFor(ActorInterface $actor): ExecutionContext
    {
        return new ExecutionContext(
            actor: $actor,
            correlationId: 'test-' . bin2hex(random_bytes(8)),
        );
    }

    /**
     * @param list<string> $argv
     *
     * @return array{ExitCode, string, string}
     */
    private function runCli(CliApplication $cli, array $argv): array
    {
        $stdout = fopen('php://memory', 'wb+');
        $stderr = fopen('php://memory', 'wb+');
        self::assertIsResource($stdout);
        self::assertIsResource($stderr);

        try {
            $exitCode = $cli->run($argv, $stdout, $stderr);
            rewind($stdout);
            rewind($stderr);
            $out = stream_get_contents($stdout);
            $err = stream_get_contents($stderr);

            return [$exitCode, $out === false ? '' : $out, $err === false ? '' : $err];
        } finally {
            fclose($stdout);
            fclose($stderr);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeMcpToolPayload(mixed $result): array
    {
        self::assertIsArray($result);
        self::assertFalse($result['isError'] ?? true);
        self::assertIsArray($result['content'] ?? null);
        $first = $result['content'][0] ?? null;
        self::assertIsArray($first);
        $text = $first['text'] ?? '';
        self::assertIsString($text);

        return $this->decodeJsonObject($text);
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeJsonObject(string $raw): array
    {
        $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        $normalized = [];
        foreach ($decoded as $key => $value) {
            $normalized[(string) $key] = $value;
        }

        return $normalized;
    }
}
