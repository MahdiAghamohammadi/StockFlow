# StockFlow

An API-first inventory and order management modular monolith. Laravel 13, PHP 8.5, PostgreSQL 17, Redis, Sanctum 4, Spatie Permission 8, Pest 5 and Pint. The API includes authentication/RBAC, catalog and warehouses, transactional inventory, order reservations/lifecycle, safe keyed retries, request correlation and dependency readiness.

## Features at a glance

| Module | Implemented behavior |
| --- | --- |
| Identity | Sanctum tokens, active-user checks, policy-backed permissions, protected system roles and last-admin rules |
| Catalog | Categories, decimal-priced products, immutable normalized SKUs, warehouses and immutable codes |
| Inventory | Whole-unit stock-in/out, atomic warehouse transfers, balances and append-only API movement history |
| Orders | Price/name/SKU snapshots, immediate reservations, confirm/fulfill/cancel transitions and order-linked movements |
| Safe retries | Optional transactional Idempotency-Key on stock adjustments, transfers and order creation |
| API operations | Pagination/filters, safe correlated errors, server request IDs, liveness and PostgreSQL readiness |

The core engineering choices are PostgreSQL row locks and constraints, atomic balance/history writes, exact decimal arithmetic, and one owner for inventory mutations. OrderService delegates stock changes to InventoryService; IdempotencyService wraps successful business writes and their response in the same database transaction. Product locks serialize competing stock decisions, including first-time balance creation. Multi-product operations lock products in ascending ID order; transitions lock the order first. These choices favor straightforward correctness over high throughput for one busy product.

The project uses conventional Laravel folders and one database rather than a module framework. [API contracts and curl workflows](docs/api.md), [architecture and locking decisions](docs/architecture.md), and [interview notes](docs/interview-notes.md) provide progressively deeper explanations.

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
docker compose exec app php artisan test --compact tests/Feature/StockFlowWorkflowTest.php
docker compose exec app php artisan test --compact
docker compose exec app vendor/bin/pint --test
docker compose exec app composer validate --strict
```

PHPUnit sets both environment and server variables for PostgreSQL and `stockflow_testing`; a test lifecycle guard checks both the resolved connection and actual PostgreSQL database name before database traits run. Run the suite sequentially: never use --parallel or run independent suites simultaneously against this database. Existing concurrency tests deliberately start guarded worker processes with managed fixtures. On a host PHP 8.5 installation with pdo_pgsql, use a reachable DB_HOST and run `composer install`, `php artisan test --compact`, and `vendor/bin/pint`. CI validates Composer, checks Pint formatting, independently verifies the resolved PostgreSQL connection and actual database are stockflow_testing before migration, then runs migrations and the full sequential Pest suite. Redis and frontend builds are not required for tests.

## Architecture

Routes are versioned under `/api/v1`; controllers live in `App\Http\Controllers\Api\V1`. Successful responses use a `data` envelope. API errors use message, request_id, and validation errors where relevant; the matching X-Request-ID is generated server-side. Unexpected API exceptions are logged once with safe structured context, without exception messages, bodies or credentials. Sanctum personal access tokens authenticate API clients. Form Requests reject unexpected fields, resources explicitly select response fields, and policies use Spatie permissions with the `web` guard. Concrete services coordinate access management, product-first inventory locks, order reservations and atomic idempotency response storage. Existing Laravel scaffold files are retained; no frontend work is introduced and setup does not require Node.

PostgreSQL is the canonical development and integration database. Its row locks, foreign keys, unique indexes and CHECK constraints enforce the same stock invariants in application use and integration tests. See [module boundaries](docs/architecture.md). Prefer Laravel conventions, thin controllers and concrete services only when business behavior requires them.

## Authentication and local administrator setup

After installing dependencies, run normal migrations and the additive role/permission seeder on your local database. The seeder creates no user accounts or passwords.

```sh
docker compose exec app composer install --no-interaction
docker compose exec app php artisan migrate --seed --no-interaction
# Register your own account through POST /api/v1/auth/register, then:
docker compose exec app php artisan stockflow:bootstrap-admin your-email@example.com --no-interaction
```

The bootstrap command requires `APP_ENV=local`, an existing active user, and no existing administrator. It refuses production, staging, and repeat bootstraps. There is no default privileged account. For additional administrators, an administrator must explicitly assign the admin role through the authorized API.

See [API endpoints, authorization and curl examples](docs/api.md) and [architecture decisions](docs/architecture.md). Login and registration are rate-limited. Logout requires bearer authentication and revokes only that token. Tokens retain Sanctum's existing no-expiry default; account deactivation revokes all of that user's tokens and prevents authentication.

The email migration normalizes existing addresses. If legacy addresses collide after normalization, migration fails rather than discarding an account; resolve the collision before retrying a normal migration. Never use `migrate:fresh` against development or production.

## A short API workflow

After local registration and administrator bootstrap, use the bearer token for this sequence. All paths below start with /api/v1; the [curl walkthrough](docs/api.md#curl-workflows) supplies complete commands.

1. POST /categories, POST /products with price `"19.99"`, and POST /warehouses twice.
2. POST /inventory/stock-in with quantity 20 and a new Idempotency-Key. Retry with the same key/body: stock stays at 20 and the movement ID is unchanged.
3. POST /orders for 6 units with another key. The pending order totals `"119.94"`; physical=20, reserved=6, available=14. Retrying returns the same order and preserves the reservation.
4. POST /orders/{order}/confirm, then /fulfill. Physical becomes 14, reserved becomes 0, and one order-linked out movement records 6 units.
5. POST /inventory/transfers for 4 units with a fresh key. The source holds 10, the destination 4; two movements share a transfer UUID. A same-key retry changes nothing.
6. GET /inventory/balances, /inventory/movements and /orders/{order} to inspect the result. Responses carry X-Request-ID; failures include the matching request_id.

[StockFlowWorkflowTest.php](tests/Feature/StockFlowWorkflowTest.php) exercises this sequence through Laravel's HTTP kernel using real Sanctum tokens and PostgreSQL. It also checks decimal snapshots, correlated failures and permission denials. It does not bypass controllers by calling business services directly, and it is not a deployed-server/network test. Existing focused suites separately cover rollback, deletion protection, terminal transitions and real PostgreSQL worker contention.

## Honest limitations and next steps

- This is a portfolio backend with a development Docker environment; no production deployment, benchmark or exhaustive concurrency test is claimed.
- Quantities are whole units. Orders use one warehouse and have no edit/delete API, reservation expiration, payments, shipments or returns.
- Product-level locking limits throughput for hot products. Measure contention and realistic workload behavior before considering finer-grained locking or indexes.
- Idempotency is opt-in and records have indefinite retention. A future retry-window/cleanup policy must account for keys becoming reusable after deletion.
- Tokens currently have no automatic expiry. Production use needs a token/revocation policy, verified backup restoration, appropriate proxy/TLS configuration, shared rate-limit storage for multiple instances and a long-running authorization lifecycle review where applicable.
- Readiness checks database connectivity only, not migration currency or every operational dependency. Redis is present but currently optional for business correctness.

## Production configuration and deployment safety

The supplied bind-mounted Docker image is for development. No production deployment is performed by this repository workflow. Serve only public/ over HTTPS; keep .env, storage logs, source and credentials outside the public document root. The runtime must be able to write storage/ and bootstrap/cache/.

- Set APP_ENV=production, APP_DEBUG=false and APP_URL to the public HTTPS URL. The code defaults to production/debug-off when values are absent; .env.example intentionally enables debug for local development. Never copy its local settings into production unchanged.
- Provision a strong APP_KEY once through your secret-management process and retain it across releases. Do not regenerate it on each deployment or commit it. Keep database credentials and any generated tokens out of logs, build artifacts, shell history and Git.
- Use PostgreSQL 17 with protected network access, suitable connection timeouts/TLS and least-privilege runtime credentials. Verify the resolved production database identity before a release migration. Tests must use a separate disposable stockflow_testing database and separate access credentials; never grant CI access to production. DB_URL can override individual DB settings, so inspect configuration precedence.
- Keep existing logging channels. LOG_CHANNEL=stderr is suitable for container log capture; daily files are another available option with rotation. Use LOG_LEVEL=warning or error as appropriate, retain logs under an explicit access/retention policy, and do not add request-body/header dumps. API reports intentionally omit SQL, exception messages and stack traces to avoid embedded secrets; use request ID, route and exception class to investigate. Console/non-API exception reporting retains Laravel defaults.
- If a production load balancer terminates TLS, explicitly configure Laravel trusted proxies for that infrastructure in bootstrap/app.php. Trust only actual proxy addresses/CIDRs and the forwarded headers it controls; the proxy must discard spoofed client forwarding headers. Do not trust every source by default. Configure proxy trust through Laravel middleware configuration.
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
