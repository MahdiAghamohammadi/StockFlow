# StockFlow

An API-first inventory and order management modular monolith. Laravel 13, PHP 8.5, PostgreSQL 17, Redis, Sanctum 4, Spatie Permission 8, Pest 5 and Pint. The API includes authentication/RBAC, catalog and warehouses, transactional inventory, order reservations/lifecycle, safe keyed retries, request correlation and dependency readiness.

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

The API returns `{"data":{"status":"ok"}}`. This is public application liveness with no dependency queries. GET `/api/v1/ready` performs PostgreSQL `SELECT 1`, returning 200 when reachable or a generic 503; Redis is not a required readiness dependency. Both API endpoints include a server-generated `X-Request-ID`. All services have health checks. Only Nginx is published, bound to loopback. Override APP_PORT if 8080 is occupied. Source is bind-mounted; PHP runs as the configured host UID/GID. This image is for development, not production.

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

PHPUnit sets both environment and server variables for PostgreSQL and `stockflow_testing`; a test lifecycle guard checks both the resolved connection and actual PostgreSQL database name before database traits run. Do not run multiple test processes against this same database. On a host PHP 8.5 installation with pdo_pgsql, use a reachable DB_HOST and run `composer install`, `php artisan test --compact`, and `vendor/bin/pint`. CI validates Composer, checks Pint formatting, independently verifies the resolved PostgreSQL connection and actual database are stockflow_testing before migration, then runs migrations and the full sequential Pest suite. Redis and frontend builds are not required for tests.

## Architecture

Routes are versioned under `/api/v1`; controllers live in `App\Http\Controllers\Api\V1`. Successful responses use a `data` envelope. API errors use message, request_id, and validation errors where relevant; the matching X-Request-ID is generated server-side. Unexpected API exceptions are logged once with safe structured context, without exception messages, bodies or credentials. Sanctum personal access tokens authenticate API clients. Form Requests reject unexpected fields, resources explicitly select response fields, and policies use Spatie permissions with the `web` guard. Concrete services coordinate access management, product-first inventory locks, order reservations and atomic idempotency response storage. Existing Laravel scaffold files are retained; no frontend work is introduced and setup does not require Node.

PostgreSQL is the canonical development and integration database, chosen over the initial MySQL stack entry to follow the explicit Compose/CI requirement and support future row-lock testing. See [module boundaries](docs/architecture.md). Prefer Laravel conventions, thin controllers and concrete services only when business behavior requires them.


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

## Production configuration and deployment safety

The supplied bind-mounted Docker image is for development. No production deployment is performed by this repository workflow. Serve only public/ over HTTPS; keep .env, storage logs, source and credentials outside the public document root. The runtime must be able to write storage/ and bootstrap/cache/.

- Set APP_ENV=production, APP_DEBUG=false and APP_URL to the public HTTPS URL. The code defaults to production/debug-off when values are absent; .env.example intentionally enables debug for local development. Never copy its local settings into production unchanged.
- Provision a strong APP_KEY once through your secret-management process and retain it across releases. Do not regenerate it on each deployment or commit it. Keep database credentials and any generated tokens out of logs, build artifacts, shell history and Git.
- Use PostgreSQL 17 with protected network access, suitable connection timeouts/TLS and least-privilege runtime credentials. Verify the resolved production database identity before a release migration. Tests must use a separate disposable stockflow_testing database and separate access credentials; never grant CI access to production. DB_URL can override individual DB settings, so inspect configuration precedence.
- Keep existing logging channels. LOG_CHANNEL=stderr is suitable for container log capture; daily files are another available option with rotation. Use LOG_LEVEL=warning or error as appropriate, retain logs under an explicit access/retention policy, and do not add request-body/header dumps. API reports intentionally omit SQL, exception messages and stack traces to avoid embedded secrets; use request ID, route and exception class to investigate. Console/non-API exception reporting retains Laravel defaults.
- If a production load balancer terminates TLS, explicitly configure Laravel trusted proxies for that infrastructure in bootstrap/app.php. Trust only actual proxy addresses/CIDRs and the forwarded headers it controls; the proxy must discard spoofed client forwarding headers. Do not trust every source by default. There is no invented TRUSTED_PROXIES environment setting in this project.
- Redis is currently optional for business correctness. Existing file cache supports one-instance rate limits; use an appropriately shared cache if deploying multiple API instances. The Spatie permission cache remains explicitly array, independent of CACHE_STORE. Long-running containers/Octane require a separate authorization lifecycle review. Tokens currently have no automatic expiry; define an operational token/revocation policy before public use.

A release operator should back up the database and verify restore procedures first. Use a controlled maintenance window or an atomic release process so new endpoints cannot receive traffic before schema and permission grants are ready. Install production dependencies with `composer install --no-dev --prefer-dist --no-interaction --optimize-autoloader`, supply the correct environment, and never reuse configuration caches built for another environment.

Run these commands only from the intended production release with its database identity independently checked:

```sh
php artisan config:cache
php artisan migrate --force --no-interaction
php artisan db:seed --class=RolesAndPermissionsSeeder --force --no-interaction
```

Migrations must precede permission seeding. The additive seeder creates no users, gives admin the configured permissions, preserves staff/custom grants and resets its local permission registrar. Provision the first production administrator through a controlled, audited operator procedure; the local bootstrap-admin command deliberately refuses production. Do not temporarily label production as local to bypass it.

After schema and seeding succeed, switch traffic to the release and reload PHP-FPM/OPcache as appropriate. If maintenance mode was used, bring the app back up. Check `/api/v1/health`, `/api/v1/ready`, and an authenticated read request; readiness alone does not verify schema currency. Plan rollback/forward-fix behavior before migrating: some down migrations drop business data. Never use migrate:fresh, test refresh commands, automatic permission sync that removes grants, or blind destructive rollback on development/production.

Idempotency records currently have indefinite retention; there is no cleanup scheduler. Reuse a key for the same protected operation's retries. Omitting it allows duplicate writes. See [API contracts and workflows](docs/api.md) for complete endpoint, stock/reservation and order-transition examples.
