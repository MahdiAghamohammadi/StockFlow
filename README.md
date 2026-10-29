# StockFlow

An API-first inventory and order management modular monolith. Laravel 13, PHP 8.5, PostgreSQL 17, Redis, Sanctum 4, Spatie Permission 8, Pest 5 and Pint. PR 02 implements authentication, user management and permission-backed authorization. Catalog, Inventory and Orders remain unimplemented.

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
docker compose run --rm app php artisan migrate --seed --no-interaction
docker compose up -d
curl --fail localhost:8080/api/v1/health
```

The API returns `{"data":{"status":"ok"}}`. This is public application liveness, not database/Redis readiness; it exposes no diagnostics. All services have health checks. Only Nginx is published, bound to loopback. Override APP_PORT if 8080 is occupied. Source is bind-mounted; PHP runs as the configured host UID/GID. This image is for development, not production.

```sh
docker compose ps
docker compose logs -f app nginx
docker compose exec app php artisan migrate --seed --no-interaction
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

PHPUnit sets both environment and server variables for PostgreSQL and `stockflow_testing`; a test lifecycle guard checks both the resolved connection and actual PostgreSQL database name before database traits run. Do not run multiple test processes against this same database. On a host PHP 8.5 installation with pdo_pgsql, use a reachable DB_HOST and run `composer install`, `php artisan test --compact`, and `vendor/bin/pint`. CI validates Composer, checks Pint formatting, runs migrations and the full Pest suite against PostgreSQL. Redis and frontend builds are not required for tests.

## Architecture

Routes are versioned under `/api/v1`; controllers live in `App\Http\Controllers\Api\V1`. Successful health responses use a `data` envelope. API exceptions render as JSON. Sanctum personal access tokens authenticate API clients. Form Requests reject unexpected fields, resources explicitly select response fields, and policies use Spatie permissions with the `web` guard. Concrete services coordinate authentication and transactional access-management rules. Existing Laravel scaffold files are retained; no frontend work is introduced and setup does not require Node.

PostgreSQL is the canonical development and integration database, chosen over the initial MySQL stack entry to follow the explicit Compose/CI requirement and support future row-lock testing. See [planned module boundaries](docs/architecture.md). Prefer Laravel conventions, thin controllers and concrete services only when business behavior requires them.


## Authentication and local administrator setup

After pulling PR 02, install dependencies and run normal migrations and the idempotent role/permission seeder. The seeder creates no user accounts or passwords.

```sh
docker compose exec app composer install --no-interaction
docker compose exec app php artisan migrate --seed --no-interaction
# Register your own account through POST /api/v1/auth/register, then:
docker compose exec app php artisan stockflow:bootstrap-admin your-email@example.com --no-interaction
```

The bootstrap command requires `APP_ENV=local`, an existing active user, and no existing administrator. It refuses production, staging, and repeat bootstraps. There is no default privileged account. For additional administrators, an administrator must explicitly assign the admin role through the authorized API.

See [API endpoints, authorization and curl examples](docs/api.md) and [architecture decisions](docs/architecture.md). Login and registration are rate-limited. Logout requires bearer authentication and revokes only that token. Tokens retain Sanctum's existing no-expiry default; account deactivation revokes all of that user's tokens and prevents authentication.

The email migration normalizes existing addresses. If legacy addresses collide after normalization, migration fails rather than discarding an account; resolve the collision before retrying a normal migration. Never use `migrate:fresh` against development or production.
