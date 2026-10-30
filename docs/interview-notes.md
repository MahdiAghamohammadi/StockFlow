# StockFlow interview notes

StockFlow is a portfolio backend built as one Laravel application and one PostgreSQL database. The explanations below describe implemented behavior, not a production deployment or a measured capacity claim. See [architecture](architecture.md), [API contracts](api.md), and the [connected HTTP workflow test](../tests/Feature/StockFlowWorkflowTest.php).

## 1. Why a modular monolith instead of microservices?

Catalog, Inventory, Orders and Identity have distinct responsibilities but use conventional Laravel folders. OrderService delegates stock changes to InventoryService, so an order and its reservations can share one database transaction. That keeps deployment and failure handling manageable for this project. Separate services would introduce network failures and distributed coordination without a demonstrated need.

## 2. Why PostgreSQL and transactions?

Stock correctness depends on concurrent decisions and writes, not only validation. PostgreSQL supplies row locks, transactions, unique product/warehouse balance pairs, restrictive foreign keys, and CHECK constraints such as physical quantity >= reserved quantity >= 0. Balance changes and audit movements commit together. Tests use PostgreSQL, including independent connections/processes, instead of treating SQLite or sequential tests as locking proof.

## 3. How does product-level SELECT FOR UPDATE prevent overselling?

Every inventory write locks the product before reading stock or creating a missing balance. A competing transaction for that product waits, then makes its availability decision using committed state under PostgreSQL's normal READ COMMITTED isolation. Orders lock all product rows in ascending ID order before warehouses and balances; existing-order transitions lock their order row first. This also serializes first-time balance creation. Correctness depends on writers following InventoryService's locking convention; direct SQL can bypass application rules, though database constraints still apply.

## 4. How are physical, reserved and available stock different?

| State | Physical quantity | Reserved quantity | Available quantity |
| --- | ---: | ---: | ---: |
| Receive stock | 20 | 0 | 20 |
| Create order for six | 20 | 6 | 14 |
| Fulfill that order | 14 | 0 | 14 |

Available is computed as physical minus reserved, not stored in a mutable column. Reservation does not create a physical movement. Manual stock-out and transfers can consume available units only; fulfillment is the path that consumes reserved units. PostgreSQL rejects negative reservations and reservations exceeding physical stock.

## 5. How are orders and transfers atomic?

OrderService owns status transitions and the enclosing order transaction. InventoryService reservation/release/fulfillment methods require that transaction and do not commit each line independently. Creation reserves all lines or none; cancellation releases reservations without changing physical quantity; confirmed fulfillment reduces physical and reserved quantity and appends order-linked out movements. The order lock serializes conflicting transitions, and terminal states reject repeated changes with 409. Transfers update both balances and insert transfer_out/transfer_in movements with a shared UUID in one transaction; a later-line or second-movement failure rolls back the whole operation.

## 6. How does idempotency prevent duplicated retries?

For the four supported POST operations, IdempotencyService scopes a key digest to authenticated user and named operation. Inside the business transaction, INSERT ON CONFLICT DO NOTHING claims a unique record before product locks. A competing duplicate waits: after commit it replays the saved status/JSON, and after rollback it may claim and execute normally. Resources are serialized before the response and business writes commit together. A changed canonical validated payload returns 409; object keys are sorted and IDs normalized, while list order remains significant. Access is checked again after waits, and failed attempts are not cached. Omitting the key still permits duplicated operations; order transitions retain status-based 409 behavior.

## 7. What are the trade-offs and scaling limits?

Product-level locking serializes all warehouses for a busy product, which is simple but can increase wait time. There is no measured throughput or exhaustive schedule coverage. PostgreSQL worker tests demonstrate selected overlapping transactions and actual lock waits, not an internet-facing load test. Idempotency responses consume database space indefinitely, and API responses retain historical snapshots. Multiple application instances would need shared rate-limit storage; Octane/long-running authorization would need an explicit lifecycle review. Measure contention, query plans and workload behavior before changing lock granularity or extracting services.

## 8. How do Sanctum and Spatie work together?

Sanctum authenticates the bearer token and identifies the user; active-user middleware rejects inactive accounts. Laravel policies check Spatie permissions using the User model's fixed web guard. Admin receives the configured permissions through an additive seeder rather than a blanket Gate bypass, and public registration grants no role. System-role, delegation and last-admin rules live in access-management logic. Spatie uses a request-local array cache; keyed retries refresh the actor and permission registrar after waiting so revoked access cannot retrieve protected replay data. Tokens currently have no automatic expiry.

## 9. What makes the testing database safe?

PHPUnit forces pgsql, stockflow_testing and an empty DB_URL through environment/server settings. Before database traits can refresh anything, Tests\TestCase checks the resolved driver/database and independently calls current_database(). Worker processes set their own safe environment and repeat both checks before writing. CI has an isolated PostgreSQL service and the same identity guard before migration. The suite runs sequentially; managed concurrency workers are part of individual tests, not parallel suites sharing fixtures. These safeguards do not authorize manual destructive commands: never run test refreshes against stockflow or production, and keep production access separate from test credentials.

## 10. What would come next for production use?

First establish a real deployment and operational plan: secret handling, TLS/proxy trust, verified backup restoration, token expiry/revocation, and workload-based capacity testing. Define idempotency retention and a retry window before adding cleanup, since deleting a record makes its key reusable. Decide whether reservation expiration is needed and what its business semantics should be; it is not implemented. Review long-running request/permission lifecycles and shared rate limiting before scaling instances. Fractional quantities, additional fulfillment workflows or asynchronous integrations should follow actual requirements, not speculative infrastructure. Request IDs, redacted errors and PostgreSQL readiness provide useful groundwork but are not a monitoring platform or proof of production readiness.
