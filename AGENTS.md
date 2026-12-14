# AGENTS.md — PhrameCMS Site & Custom Module Builder Playbook

This project is built on **PhrameCMS** (`phramecms/cms`: `core` + 13 official modules: `logging`, `database`, `config`, `routing`, `user`, `entity`, `theme`, `form`, `proposal`, `api`, `mcp`, `cli`, `admin`) with thin application entrypoints:

- `public/index.php` — PSR-7/PSR-15 HTTP SAPI entrypoint (Admin UI at `/admin`, REST API at `/api/v1`, OpenAPI 3.1 at `/api/v1/openapi.json`, Streamable HTTP MCP at `/mcp`)
- `bin/phrame` — CLI binary (`site:install`, `schema:install`, `user:login`, `user:password`, `modules:list`, `op:list`, `op:describe`, `op:run`, `--json`)
- `bin/phrame-mcp` — Deny-by-default authenticated Stdio MCP server (`TokenAuthenticatorInterface` -> `StdioTransport`)
- `src/AppBootstrap.php` — Environment-driven `Kernel` factory (do not hard-code secrets, superglobals, or custom modules here)
- `src/AppModule.php` — Built-in project module (`phrame.app`) registering `site:install`, `schema:install`, `user:login`, `user:password`, and the starter `GET /` `WelcomeRouteProvider`
- `modules/` — Dedicated root directory for site-specific custom PHP modules (PSR-4 namespace `Modules\<Feature>\`; official `phramecms/*` and community contrib modules remain in `vendor/`)
- `config/modules.php.example` — Skeleton-tracked starter template copied idempotently to `config/modules.php` by `./bin/phrame site:install` when missing (never overwritten; commit your site's `config/modules.php` in your own project repo so upstream skeleton updates stay conflict-free)
- `config/sync/` — Git-tracked canonical JSON configuration sync directory
- `bin/dev` & `docker-dev/` — Optional local-dev Docker Compose helper (`nginx` + `php-fpm` + SQLite default, with Postgres/MariaDB overlays; safe to remove)

---

## 1. Decision Tree: Config-Driven Modeling vs. Custom PHP Module

Always choose the simplest mechanism that fits the requirement:

### Use Config / Operations / MCP (No PHP Code Needed) when:
- You are defining or evolving **content models** (entity types, bundles, fields, validation constraints, cardinality, label templates):
  - `entity_type.create` — create or update an entity type (e.g. `content`, `catalog`)
  - `bundle.create` — create or update a bundle (e.g. `article`, `product`) with default workflow state and `label_template`
  - `field_storage.create` — define reusable field storage using built-in field types (`string`, `text`, `integer`, `float`, `boolean`, `datetime`, `json`, `slug`, `url`, `email`, `color`, `entity_reference`)
  - `field_instance.attach` — attach a field to a bundle with label, description, `required`, `default_value`, `constraints`, and `api_visible`
- You are managing **content, workflow transitions, roles, users, agent tokens, operational logs, or Admin appearance** (`entity.*`, `config.*`, `role.*`, `user.*`, `agent_token.*`, `proposal.*`, `log.*`).
- Run schema/config changes through CLI (`./bin/phrame op:run ...`), MCP (`tools/call`), or `/admin/schema`, then export to Git via `./bin/phrame op:run config.export --scopes=config.export`.

### Build a Custom PHP Module (`PhrameCms\Core\Contract\ModuleInterface`) when:
- You need custom **business operations** exposed uniformly across CLI, MCP, REST, and Change Proposals (`phrame.operation`).
- You need **event/alter subscribers** reacting to entity saves/deletes/transitions, config changes, bundle JSON Schema compilation, or OpenAPI generation (`phrame.event_subscriber`).
- You need custom **database tables** managed outside entity JSON payloads (`phrame.schema_installer`).
- You need a new **structured field type** (`phrame.field_type`) and/or a custom **form widget** (`phrame.field_widget`).
- You need custom **HTTP endpoints**, **PSR-15 middleware**, **public site themes/pages/forms** (`phrame.site_theme`, `HtmlResponderInterface`, `FormProcessor`), **Admin UI pages**, **Admin sidebar items**, **Admin themes/templates**, **CLI commands**, **config schemas**, **logging handlers/processors** (`phrame.log_handler`, `phrame.log_processor`), or **MCP read-only resources**.

---

## 2. Creating & Registering a Custom Module

### Module Lifecycle & Container DX
Place site-specific custom modules under `modules/<Feature>/` (PSR-4 namespace `Modules\<Feature>\`; keep official `phramecms/*` and third-party/contrib modules in `vendor/` managed by Composer, with `phramecms/cms` as a pure metapackage). Implement `PhrameCms\Core\Contract\ModuleInterface`:

```php
<?php

declare(strict_types=1);

namespace Modules\Catalog;

use PhrameCms\Core\Contract\ContainerBuilderInterface;
use PhrameCms\Core\Contract\ModuleInterface;
use PhrameCms\Core\Contract\TaggedContainerInterface;
use PhrameCms\Core\Operation\OperationRegistry;
use PhrameCms\Database\Contract\SchemaInstallerInterface;
use PhrameCms\Database\DatabaseModule;
use Psr\Container\ContainerInterface;

final readonly class CatalogModule implements ModuleInterface
{
    public const string NAME = 'app.catalog';

    public function name(): string
    {
        return self::NAME;
    }

    /** @return list<string> */
    public function dependencies(): array
    {
        return [DatabaseModule::NAME];
    }

    public function register(ContainerBuilderInterface $builder): void
    {
        // Preferred: zero-boilerplate constructor autowiring + service tags
        $builder->autowire(CatalogRepository::class);
        $builder->autowire(CatalogSchemaInstaller::class, [SchemaInstallerInterface::SERVICE_TAG]);
        $builder->autowire(CatalogSyncOperation::class, [OperationRegistry::OPERATION_TAG]);
    }

    public function boot(ContainerInterface $container): void
    {
        if ($container instanceof TaggedContainerInterface) {
            // Typed resolution helpers avoid manual instanceof boilerplate:
            $repo = $container->getTyped(CatalogRepository::class, CatalogRepository::class);
            $installers = $container->taggedAs(
                SchemaInstallerInterface::SERVICE_TAG,
                SchemaInstallerInterface::class,
            );
        }
    }
}
```

Official module names for `dependencies()`:
- `LoggingModule::NAME` (`phrame.logging`)
- `DatabaseModule::NAME` (`phrame.database`)
- `ConfigModule::NAME` (`phrame.config`)
- `RoutingModule::NAME` (`phrame.routing`)
- `UserModule::NAME` (`phrame.user`)
- `EntityModule::NAME` (`phrame.entity`)
- `ThemeModule::NAME` (`phrame.theme`)
- `FormModule::NAME` (`phrame.form`)
- `ProposalModule::NAME` (`phrame.proposal`)
- `ApiModule::NAME` (`phrame.api`)
- `McpModule::NAME` (`phrame.mcp`)
- `'phrame.cli'` (`PhrameCms\Cli\CliModule`)
- `AdminModule::NAME` (`phrame.admin`)

### Registration Mechanisms (Zero Edits to `public/index.php`, `bin/phrame`, or `bin/phrame-mcp`)
`App\ModuleDiscovery` automatically loads modules in deterministic precedence (`built-in` > `$extraModules` > `config/modules.php` > Composer `extra.phramecms.modules`):

1. **Project-local modules (`config/modules.php`)**: Run `./bin/phrame site:install` to copy `config/modules.php.example` to `config/modules.php` if missing (existing files are never overwritten, keeping upstream `skeleton` updates conflict-free; `ModuleDiscovery` also tolerates a missing `config/modules.php` cleanly). Return a sequential `list<ModuleInterface|class-string<ModuleInterface>>`:
   ```php
   <?php

   declare(strict_types=1);

   return [
       Modules\Catalog\CatalogModule::class,          // zero-arg constructor auto-instantiated
       new Modules\Custom\CustomModule(flag: true),   // explicit instance when args are needed
   ];
   ```
2. **Reusable Composer packages (`extra.phramecms.modules`)**: Declare in the package's `composer.json` (discovered from `vendor/composer/installed.json` unless `PHRAME_DISCOVER_COMPOSER_MODULES=0`):
   ```json
   {
     "extra": {
       "phramecms": {
         "modules": ["Vendor\\Pkg\\MyModule"]
       }
     }
   }
   ```
   To override a Composer-discovered module with custom constructor arguments, instantiate it directly in `config/modules.php`.

---

## 3. Complete Service-Tag Cheat Sheet

Register services via `$builder->autowire(MyService::class, [<TAG_CONSTANT>])` or `$builder->singleton(..., [<TAG_CONSTANT>])` (use `$builder->tag($id, <TAG_CONSTANT>, priority: ...)` when explicit priority ordering is needed; higher priority runs first):

| Tag String | Constant | Interface | Unlocks Across HTTP / Site / Admin / CLI / MCP / Proposals |
| :--- | :--- | :--- | :--- |
| `phrame.operation` | `PhrameCms\Core\Operation\OperationRegistry::OPERATION_TAG` | `PhrameCms\Core\Contract\OperationInterface` | Unified business operation via `OperationBus` (JSON Schema validation, RBAC, audit log, idempotency, dry-run); auto-exposed in CLI (`op:list`, `op:describe`, `op:run`), MCP (`tools/list`, `tools/call`), and Change Proposals (`proposal.create` -> `proposal.approve` when `mutatesState: true` & `supportsDryRun: true`). |
| `phrame.event_subscriber` | `PhrameCms\Core\Contract\EventSubscriberInterface::SERVICE_TAG` | `PhrameCms\Core\Contract\EventSubscriberInterface` | Subscribes (`EventSubscription`) to PSR-14 domain events & `AlterEvent` hooks: `ConfigChangedEvent`, `BundleSchemaAlterEvent`, `OpenApiAlterEvent`, `EntityPreSaveEvent`, `EntityPostSaveEvent`, `EntityPreDeleteEvent`, `EntityPostDeleteEvent`, `EntityTransitionedEvent`. |
| `phrame.log_handler` | `PhrameCms\Logging\Contract\LogHandlerProviderInterface::SERVICE_TAG` | `PhrameCms\Logging\Contract\LogHandlerProviderInterface` | Attaches custom Monolog handlers (e.g., Sentry, Datadog, Loki, Slack) per channel in `MonologChannelFactory` (wrapped in fault-tolerant error isolation). |
| `phrame.log_processor` | `PhrameCms\Logging\Contract\LogProcessorProviderInterface::SERVICE_TAG` | `PhrameCms\Logging\Contract\LogProcessorProviderInterface` | Attaches custom Monolog record processors per channel (wrapped in fault-tolerant isolation and executed before final-stage `SecretRedactionProcessor`). |
| `phrame.schema_installer` | `PhrameCms\Database\Contract\SchemaInstallerInterface::SERVICE_TAG` | `PhrameCms\Database\Contract\SchemaInstallerInterface` | Idempotent DB table creation via `SchemaInstallRunner::installAll()` during `./bin/phrame site:install` and `./bin/phrame schema:install`. |
| `phrame.field_type` | `PhrameCms\Entity\Contract\FieldTypeInterface::SERVICE_TAG` | `PhrameCms\Entity\Contract\FieldTypeInterface` | Custom field type usable in `field_storage.create`, compiled into Bundle JSON Schema, validated & normalized/denormalized across API, MCP, CLI, and Admin. |
| `phrame.route_provider` | `PhrameCms\Routing\Contract\RouteProviderInterface::SERVICE_TAG` | `PhrameCms\Routing\Contract\RouteProviderInterface` | Registers PSR-7 HTTP `Route` definitions in `RouteCollection` dispatched by `HttpKernel`. |
| `phrame.http_middleware` | `PhrameCms\Routing\HttpKernel::MIDDLEWARE_TAG` | `Psr\Http\Server\MiddlewareInterface` | Global PSR-15 HTTP middleware in `HttpKernel` (ordered by descending tag priority). |
| `phrame.config_schema` | `PhrameCms\Config\Contract\ConfigSchemaProviderInterface::SERVICE_TAG` | `PhrameCms\Config\Contract\ConfigSchemaProviderInterface` | Prefix-scoped JSON Schema validation for config keys (e.g. `my_module.`) enforced on `config.set`, `config.import`, REST API, Admin UI, and MCP. |
| `phrame.cli_command` | `PhrameCms\Cli\CliApplication::COMMAND_TAG` | `PhrameCms\Cli\Contract\CommandInterface` | First-class CLI command executed via `./bin/phrame <name>` with structured args/options and `--json` mode. |
| `phrame.mcp_resource_provider` | `PhrameCms\Mcp\Contract\McpResourceProviderInterface::SERVICE_TAG` | `PhrameCms\Mcp\Contract\McpResourceProviderInterface` | Read-only `phrame://...` resources exposed to AI agents via MCP `resources/list` and `resources/read` (Stdio & HTTP). |
| `phrame.site_theme` | `PhrameCms\Theme\Contract\SiteThemeInterface::SERVICE_TAG` | `PhrameCms\Theme\Contract\SiteThemeInterface` | Pluggable public site theme (template layers, allowlisted `/theme/assets/<key>` files, CSS/JS, variables) selectable via `site.settings` and `/admin/appearance`. |
| `phrame.site_template_namespace` | `PhrameCms\Theme\Contract\SiteTemplateNamespaceProviderInterface::SERVICE_TAG` | `PhrameCms\Theme\Contract\SiteTemplateNamespaceProviderInterface` | Registers a module Twig namespace (`@my_module/...`) for the public site renderer (`HtmlResponderInterface`); project overrides in `templates/site/modules/<namespace>/` take precedence automatically. |
| `phrame.site_asset_provider` | `PhrameCms\Theme\Contract\SiteAssetProviderInterface::SERVICE_TAG` | `PhrameCms\Theme\Contract\SiteAssetProviderInterface` | Registers module-owned static CSS/JS served at `/theme/assets/ext/{namespace}/{file}` and optionally enqueued into public site pages by path prefix. |
| `phrame.template_filter_provider` | `PhrameCms\Theme\Contract\TemplateFilterProviderInterface::SERVICE_TAG` | `PhrameCms\Theme\Contract\TemplateFilterProviderInterface` | Registers scope-filtered Twig filters (`scopes: ['site']`, `['admin']`, or `[]` for all renderers) without importing `Twig\*` types. |
| `phrame.field_widget` | `PhrameCms\Form\Contract\FieldFormWidgetInterface::SERVICE_TAG` | `PhrameCms\Form\Contract\FieldFormWidgetInterface` | Custom HTML form control (`inputType()`, optional Twig partial `template()`, `coerce()`, `formatForForm()`) shared across `phramecms/form` (public site forms) and `/admin/content/...` (supports scope filtering via `ContextAwareFieldFormWidgetInterface`). |
| `phrame.admin_menu` | `PhrameCms\Admin\Contract\AdminMenuProviderInterface::SERVICE_TAG` | `PhrameCms\Admin\Contract\AdminMenuProviderInterface` | Adds permission-filtered `AdminMenuItem` links to the `/admin` sidebar navigation. |
| `phrame.admin_dashboard_widget` | `PhrameCms\Admin\Contract\AdminDashboardWidgetInterface::SERVICE_TAG` | `PhrameCms\Admin\Contract\AdminDashboardWidgetInterface` | Adds permission-filtered cards/widgets to the `/admin` Dashboard. |
| `phrame.admin_theme` | `PhrameCms\Admin\Contract\AdminThemeInterface::SERVICE_TAG` | `PhrameCms\Admin\Contract\AdminThemeInterface` | Pluggable Admin UI theme (template layers, allowlisted `/admin/assets/<key>` files, CSS/JS, variables) selectable in `/admin/appearance` or `config/sync/admin.settings.json`. |
| `phrame.admin_template_namespace` | `PhrameCms\Admin\Contract\AdminTemplateNamespaceProviderInterface::SERVICE_TAG` | `PhrameCms\Admin\Contract\AdminTemplateNamespaceProviderInterface` | Registers a module Twig namespace (`@my_module/...`) usable in custom Admin pages (`AdminResponder::renderPage()`) and field widgets; project overrides in `templates/admin/modules/<namespace>/` take precedence automatically. |
| `phrame.admin_asset_provider` | `PhrameCms\Admin\Contract\AdminAssetProviderInterface::SERVICE_TAG` | `PhrameCms\Admin\Contract\AdminAssetProviderInterface` | Registers module- or widget-owned static CSS/JS served at `/admin/assets/ext/{namespace}/{file}` and optionally enqueued into `/admin` pages by path prefix. |

---

## 4. Route Security, Auth `meta`, and CSRF Rules

`PhrameCms\User\Http\BearerAuthMiddleware` runs globally in `HttpKernel` and is **deny-by-default**:

1. **Default (Bearer Token API route — no `meta` required)**:
   - Requires `Authorization: Bearer <token>` validated by `TokenAuthenticatorInterface`.
   - Sets request attribute `BearerAuthMiddleware::ACTOR_ATTRIBUTE` (`phrame.actor`).
   - Returns `401 Unauthorized` RFC 9457 Problem Details when missing or invalid.
   - Always execute domain mutations through `OperationBus` (never bypass RBAC).
2. **Public route (`meta: ['public' => true]`)**:
   - Skips `BearerAuthMiddleware` when no `Authorization` header is sent (still authenticates if a valid Bearer header is present, and rejects malformed/invalid Bearer headers with `401`).
   - Use ONLY for intentionally public endpoints (e.g. health checks, public frontend pages, webhooks with their own signature check).
3. **Admin session route (`meta: ['auth' => 'session']`)**:
   - **MUST** pair `meta: ['auth' => 'session']` with `middlewares: [AdminModule::SESSION_AUTH_MIDDLEWARE_SERVICE]`!
   - `meta: ['auth' => 'session']` tells `BearerAuthMiddleware` to defer to `PhrameCms\User\Http\SessionAuthMiddleware`, which validates the `phrame_session` cookie (redirecting unauthenticated requests `302 -> /admin/login`), sets `BearerAuthMiddleware::ACTOR_ATTRIBUTE` (`phrame.actor`) and `SessionAuthMiddleware::SESSION_ATTRIBUTE` (`phrame.session`), and enforces CSRF validation (`_csrf` form field or `X-CSRF-Token` header) on every `POST`, `PUT`, `PATCH`, and `DELETE` request (`403` on failure).
   - Render Admin pages with `AdminResponder::renderPage($request, '@my_module/page.html.twig', 'Title', $context)` (extends `layout.html.twig`, automatically supplies `nav_groups`, `actor`, `csrf_token`, and `theme`).
   - Always enforce feature permissions in custom Admin controllers via `OperationBus` or `PhrameCms\Core\Contract\PolicyEnforcerInterface::assertAllowed()` (matching any `requiredPermission` set on `AdminMenuItem`).

---

## 5. Database Schemas, Config Sync & Testing Conventions

### Database Schemas
- Implement `SchemaInstallerInterface` using `$connection->schema()->createTable(...)` and `TableBlueprint` (portable across SQLite, PostgreSQL, and MariaDB/MySQL; never concatenate untrusted values into SQL).
- Make `install()` strictly idempotent (`if ($this->isInstalled()) { return; }`).
- After adding a new module with tables to an existing site, run:
  ```bash
  ./bin/phrame schema:install
  # Or JSON output:
  ./bin/phrame schema:install --json
  ```
- Fresh installations run `./bin/phrame site:install --issue-agent-token` (which invokes `SchemaInstallRunner::installAll()` for all official + custom installers).

### Configuration Sync (`config/sync/`)
- Active config lives in the database (`DatabaseConfigStorage`); canonical, deterministically sorted JSON files live in `config/sync/` (`FileConfigStorage`).
- Export active DB changes to Git: `./bin/phrame op:run config.export --scopes=config.export`
- Preview import before applying: `./bin/phrame op:run config.import --dry-run --scopes=config.import`
- Apply atomically (with rollback snapshot): `./bin/phrame op:run config.import --scopes=config.import`

### Self-Contained Testing
- Boot the full stack in-process via `AppBootstrap::boot(new AppConfig(projectRoot: $tempDir, dsn: 'memory://', configSyncDir: $tempDir . '/config/sync', debug: false, discoverComposerModules: false, logging: new LoggingConfig(sinks: [LogSink::Null], registerErrorHandlers: false)))` using `PhrameCms\Logging\Config\LoggingConfig` and `PhrameCms\Logging\Config\LogSink` (zero external database servers required). Always set `registerErrorHandlers: false` (or pass `'PHRAME_LOG_REGISTER_ERROR_HANDLERS' => '0'` and `'PHRAME_LOG_SINKS' => 'null'` when calling `AppConfig::fromEnvironment()`; `phpunit.xml.dist` also sets `PHRAME_LOG_REGISTER_ERROR_HANDLERS=0`) so `LoggingModule` does not register a global PHP error handler that triggers PHPUnit risky-test warnings or emits stray log files.
- For SQLite-specific tests, guard with `if (!extension_loaded('pdo_sqlite')) { self::markTestSkipped(...); }` and write SQLite files strictly inside a per-test `sys_get_temp_dir()` folder cleaned up in `tearDown()`.
- Exercise custom modules end-to-end through `CliApplication`, `HttpKernel`, `OperationBus`, and `McpServerInterface` (see `tests/AppBootstrapTest.php` and `tests/Fixtures/FullStackCustomModule.php` for patterns).

---

## 6. Project Standards & Quality Gates

- **PHP `^8.5`** with `declare(strict_types=1);` in every PHP file.
- **PSR-4 namespaces**: `App\` -> `src/`, `Modules\` -> `modules/`, `App\Tests\` -> `tests/`.
- **Secret hygiene**: Never commit `.env`, SQLite files (`var/*.sqlite`), runtime logs (`var/log/`), real passwords, or API/agent tokens.
- **No direct Twig leaks**: Keep Twig strictly encapsulated inside `phramecms/theme`'s `TwigTemplateRenderer` (use `PhrameCms\Theme\Contract\TemplateRendererInterface`, `HtmlResponderInterface`, `AdminResponderInterface`, `TemplateFilterProviderInterface`, and `@namespace/...` templates; never depend on `Twig\Environment` in module contracts).
- **Mandatory verification before committing**:
  ```bash
  bash -n bin/dev && composer check
  ```
  `composer check` enforces:
  1. `composer lint` — `php -l` across `src/`, `modules/`, `tests/`, `public/`, `config/`, `config/modules.php.example`, `bin/phrame`, `bin/phrame-mcp`
  2. `composer stan` — PHPStan level `max` (`treatPhpDocTypesAsCertain: false`, `spaze/phpstan-disallowed-calls`) across `src/`, `modules/`, `tests/`, `config/`, `public/index.php`, `bin/phrame`, `bin/phrame-mcp`
  3. `composer cs:check` — PHP-CS-Fixer (`@PER-CS` + strict comparison/param/import rules; fix with `composer cs:fix`)
  4. `composer test` — PHPUnit test suite
