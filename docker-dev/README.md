# Local Development Docker Stack (`docker-dev/`)

> **Local development only.** This directory provides an optional `nginx` + `php:8.5-fpm` Docker Compose stack to get contributors up and running quickly without dictating a production stack.

You can safely remove this directory (`rm -rf docker-dev`) and `bin/dev` at any time if you prefer native PHP, DDEV, Herd, FrankenPHP, Kubernetes, or your own infrastructure — PhrameCMS has zero runtime dependency on Docker.

## Usage

From the project root:

```bash
# Default: nginx + php-fpm with SQLite (2 containers only)
./bin/dev up -d

# Optional PostgreSQL 17 overlay
./bin/dev up --db-backend=postgres -d

# Optional MariaDB 11.8 overlay
./bin/dev up --db-backend=mariadb -d

# Stop containers
./bin/dev down
```

Equivalent raw Docker Compose commands:

```bash
docker compose -f docker-dev/compose.yaml up -d
docker compose -f docker-dev/compose.yaml -f docker-dev/compose.postgres.yaml up -d
docker compose -f docker-dev/compose.yaml -f docker-dev/compose.mariadb.yaml up -d
```

## File Ownership (Host `UID:GID`)

`./bin/dev` automatically exports your host `UID:GID` via `PHRAME_UID` and `PHRAME_GID` (falling back to `1000:1000` when running raw `docker compose`) and runs the `php` container as that non-root user. This ensures CLI commands, Composer, and `php-fpm` share the same ownership as your host workspace so `var/` (including `var/phrame.sqlite`) and `config/sync/` stay cleanly writable by both CLI and HTTP.
