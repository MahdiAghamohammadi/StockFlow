# Architecture

StockFlow is an API-first modular monolith on Laravel 13 and PHP 8.5. PostgreSQL is the canonical database for development and integration tests, including future transaction and row-lock behavior. Redis is available but business correctness does not yet depend on it.

## Planned bounded modules

| Module | Owns | Boundary |
| --- | --- | --- |
| Catalog | Products, SKUs and product metadata | Describes what can be stocked; does not own quantities. |
| Inventory | Warehouses, stock balances, movements and reservations | Owns quantity invariants and transactional stock changes. |
| Orders | Order lifecycle and order lines | Requests reservation/release/fulfilment through Inventory behavior. |
| Identity | Users, tokens and access policies | Authenticates through Sanctum and authorizes module operations. |

These are planned boundaries, not implemented directories or services. Start in conventional Laravel folders and introduce module-specific organization when real behavior warrants it. Modules may share one PostgreSQL database; transactions and constraints enforce consistency. Avoid duplicating stock logic in Orders or modifying Inventory tables directly from another module. Design concurrency controls when stock operations are introduced and verify them against PostgreSQL, not SQLite.

## HTTP and application boundaries

Version routes under `/api/v1` and controllers under `App\Http\Controllers\Api\V1`. Health returns `{"data":{"status":"ok"}}` as a public liveness contract without querying dependencies. It is not a readiness guarantee. Future model responses should use API Resources, input validation should use Form Requests, and access rules should use policies. Keep controllers thin; introduce concrete actions/services only for meaningful business operations. No generic repositories, base services or speculative interfaces.

Sanctum configuration and its token schema are installed only. Authentication flows are deferred to PR 02. Keep strict validation, authorization and feature tests with each subsequent behavior. Use PostgreSQL integration tests and disposable test databases; use Redis only when an explicit cache or queue requirement arises. No frontend, tenancy, microservices or payment integration is planned here.
