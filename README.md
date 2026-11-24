# PhrameCMS Skeleton

Runnable PHP 8.5 starter project template for **PhrameCMS** (`composer create-project phramecms/skeleton`).

Requires the [`phramecms/cms`](https://git.itsup.dk/PhrameCMS/cms) metapackage (bundling `core` and all 8 official modules) and adds the minimal project entrypoints needed to run a live PhrameCMS instance:

- `public/index.php` — PSR-7/PSR-15 HTTP SAPI entrypoint (Headless REST API, OpenAPI 3.1, Streamable HTTP MCP)
- `bin/phrame` — Structured CLI binary (`site:install`, `modules:list`, `op:list`, `op:describe`, `op:run`, `--json`)
- `bin/phrame-mcp` — Authenticated Stdio MCP server for local AI agents
- `config/sync/` — Git-tracked canonical JSON configuration sync directory

## Requirements

- PHP `^8.5` (with `pdo_sqlite`, `pdo_pgsql`, or `pdo_mysql`)
- Composer `^2.8`

## License

MIT
