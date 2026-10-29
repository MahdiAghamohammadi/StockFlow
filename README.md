# StockFlow

An API-first inventory and order management modular monolith. PR 01 provides infrastructure only: Laravel 13, PHP 8.5, PostgreSQL 17, Redis, Sanctum 4, Pest 5 and Pint. No business modules or authentication flows are implemented.

## Development setup

Requirements: Docker Engine and Docker Compose v2.23.1+ (inline configs). No host PHP or Node installation is required.

```sh
cp .env.example .env
# Set DB_PASSWORD to a local password in .env (never commit it).
# If needed, set LOCAL_UID and LOCAL_GID to your host user/group IDs.
docker compose build
docker compose up -d postgres redis
docker compose run --rm app composer install --no-interaction
docker compose run --rm app php artisan key:generate --no-interaction
docker compose run --rm app php artisan migrate --no-interaction
docker compose up -d
curl --fail localhost:8080/api/v1/health
```

The API returns `{"data":{"status":"ok"}}`. This is public application liveness, not database/Redis readiness; it exposes no diagnostics. All services have health checks. Only Nginx is published, bound to loopback. Override APP_PORT if 8080 is occupied. Source is bind-mounted; PHP runs as the configured host UID/GID. This image is for development, not production.

```sh
docker compose ps
docker compose logs -f app nginx
docker compose exec app php artisan migrate --no-interaction
docker compose down
```

PostgreSQL and Redis data persist in named volumes. `docker compose down --volumes` permanently deletes that local data. Redis is installed/configured but application cache, sessions and queues use file/file/sync defaults until needed.

## Tests and formatting

Use a separate disposable PostgreSQL database. Never point tests at development or production data: database tests refresh the schema.

```sh
cp .env.testing.example .env.testing
# Set DB_PASSWORD to match .env.
docker compose exec postgres sh -c 'createdb -U "$POSTGRES_USER" stockflow_testing'
docker compose exec app php artisan key:generate --env=testing --no-interaction
docker compose exec app php artisan test --compact
docker compose exec app vendor/bin/pint
```

PHPUnit forces the PostgreSQL connection and `stockflow_testing` database, overriding Compose development database values. On a host PHP 8.5 installation with pdo_pgsql, use a reachable DB_HOST and run `composer install`, `php artisan test --compact`, and `vendor/bin/pint`. CI validates Composer, checks Pint formatting, runs migrations and the full Pest suite against PostgreSQL. Redis and frontend builds are not required for tests.

## Architecture

Routes are versioned under `/api/v1`; controllers live in `App\Http\Controllers\Api\V1`. Successful health responses use a `data` envelope. API exceptions render as JSON. Sanctum is installed with its configuration and token migration; login, token issuance, authorization and user endpoints belong to PR 02. Existing Laravel scaffold files are retained; no frontend work is introduced and setup does not require Node.

PostgreSQL is the canonical development and integration database, chosen over the initial MySQL stack entry to follow the explicit Compose/CI requirement and support future row-lock testing. See [planned module boundaries](docs/architecture.md). Prefer Laravel conventions, thin controllers and concrete services only when business behavior requires them.
