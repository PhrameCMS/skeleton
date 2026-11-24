# AGENTS.md — `PhrameCMS/skeleton`

## Repository Role
`phramecms/skeleton` is the runnable PHP 8.5 **project template** (`"type": "project"`) installed via `composer create-project phramecms/skeleton`.

It requires `phramecms/cms` (the pure metapackage bundling `core` + all 8 official modules) and provides thin, production-safe application entrypoints:
- `src/AppBootstrap.php` — environment-driven `Kernel` factory (no hard-coded secrets or superglobals)
- `src/AppModule.php` — project-level module registering project CLI commands (such as `site:install`)
- `public/index.php` — PSR-7 HTTP SAPI entrypoint (`nyholm/psr7-server` -> `HttpKernel` -> `ResponseEmitter`)
- `bin/phrame` — CLI executable (`CliApplication`)
- `bin/phrame-mcp` — Authenticated Stdio MCP server (`TokenAuthenticatorInterface` -> `StdioTransport`)
- `bin/dev` & `docker-dev/` — Optional local-development-only Docker Compose helper (`nginx` + `php-fpm` + SQLite default, with Postgres/MariaDB overlays; safe to remove)
- `config/sync/` — canonical Git-tracked configuration sync directory

## Strict Boundaries (Non-Goals)
- Keep this repository **thin**: domain logic, entity storage, RBAC, REST controllers, and MCP protocol handling belong in the official `phramecms/*` library packages, NOT duplicated here.
- Never commit `.env`, SQLite database files (`var/*.sqlite`), real tokens, or machine-specific paths.
- Never bypass RBAC or `TokenAuthenticatorInterface` in `bin/phrame-mcp` or `public/index.php`.

## Dependencies (Early `0.x` Forgejo VCS)
- `phramecms/cms: dev-main` (with Forgejo HTTPS VCS repository entries for `cms` and the 9 official modules during `0.x`)
- `nyholm/psr7-server: ^1.1` (SAPI PSR-7 `ServerRequestInterface` creator for `public/index.php`)

## Coding Standards
- PHP `^8.5`, `declare(strict_types=1);` in every PHP file.
- PSR-4 namespace: `App\` -> `src/`, tests: `App\Tests\` -> `tests/`.
- All quality gates MUST pass via `composer check` (PHP lint, PHPStan level max with `spaze/phpstan-disallowed-calls`, PHP-CS-Fixer `@PER-CS` + strict rules, PHPUnit).
- All tests MUST be self-contained using temporary directories / `InMemoryConnection` or SQLite (when `pdo_sqlite` is loaded) with zero external DB server required.

## Workflow & Verification
1. Pick issues with `status/ready` + zero open Forgejo dependencies.
2. Flip to `status/in-progress`, branch `feat/issue-<id>-<slug>` (or `chore/...` / `docs/...`), implement + tests.
3. Run `composer check` before pushing.
4. Open PR with `Closes #<id>`, flip issue to `status/in-review`. Human merge by default unless `agent/auto-merge` is set and CI is green.
