# StockFlow API v1

Development base URL: `http://localhost:8080/api/v1`. Send `Accept: application/json`, `Content-Type: application/json` for bodies, and `Authorization: Bearer <token>` for protected endpoints. Bearer clients need no cookies or CSRF handshake. All protected endpoints require an active user and the listed permission. Resource IDs are numeric database IDs.

## Authentication, users and access

| Method and path | Input | Authorization | Success |
| --- | --- | --- | --- |
| POST /auth/register | name, email, password, password_confirmation | Public; 5/minute/IP | 201 user and token |
| POST /auth/login | email, password | Public; 5/minute/email+IP and 30/minute/IP | 200 user and token |
| POST /auth/logout | None | Active user and actual bearer token | 200 message |
| GET /auth/me | None | Active user | 200 user |
| GET /users | page, per_page | users.view | 200 paginated users |
| GET /users/{user} | None | users.view | 200 user |
| PATCH /users/{user} | Optional name, email, is_active | users.update | 200 user |
| PUT /users/{user}/roles | role_ids: integer list, explicitly present | roles.assign | 200 user_id and role_ids |
| GET /roles | page, per_page | roles.view | 200 paginated roles |
| POST /roles | name, permissions: string list, explicitly present | roles.create | 201 role |
| PUT or PATCH /roles/{role} | name and permissions, both supplied | roles.update | 200 role |
| DELETE /roles/{role} | None | roles.delete | 204 empty body |
| GET /permissions | page, per_page | permissions.view | 200 paginated permissions |

Email is trimmed and lowercased on registration, login and updates. Duplicate normalized emails return 422. New passwords require 12 or more characters, uppercase, lowercase, a number and a symbol, matching confirmation, and at most 72 bytes for bcrypt. Login permits existing passwords within the same byte limit. Unknown fields are rejected, including client-supplied roles, permissions, verification state and guard names.

Register/login return `{"data":{"user":{...},"token":"<issued-once>","token_type":"Bearer"}}` with `Cache-Control: no-store`. Store the token securely; only issuance responses contain it. Login issues independent tokens. Me does not issue tokens. Tokens currently have no expiry by default. Logout returns `{"data":{"message":"Logged out."}}` and revokes only the current bearer token. Session-authenticated logout returns 422 without deleting a session token. Deactivating a user revokes all their tokens and prevents authentication. Changing email clears its verification timestamp.

User resources expose id, name, email, is_active, sorted role names and sorted effective permissions. Roles expose id, name, guard_name and permission names; permission resources expose id, name and guard_name. Passwords, remember tokens and token hashes are never included.

The server owns `config/access.php`; all grants use guard `web`. The additive idempotent seeder gives admin all configured permissions and staff only users.view by default, preserving existing custom grants and roles. Public registration grants no role. Permission families are:

- users.view, users.update; roles.view, roles.create, roles.update, roles.delete, roles.assign; permissions.view.
- categories.view/create/update/delete, products.view/create/update/delete, warehouses.view/create/update/delete (each slash denotes separate dotted permission names).
- inventory.view, inventory.stock_in, inventory.stock_out, inventory.transfer.
- orders.view, orders.create, orders.confirm, orders.fulfill, orders.cancel.

Admin and staff are protected system roles: APIs cannot rename them, change their permissions, or delete them. Custom role names are lowercased, unique within web, at most 100 characters and match `[a-z][a-z0-9_-]*`. Delegated role managers may only grant permissions they hold; updating/deleting a role also requires its current permissions. Assigning admin additionally requires the caller to carry admin. Role assignment replaces the full set; an authorized explicit empty list clears it. Self role changes are forbidden. The last active admin cannot be deactivated or lose admin (409). Permissions apply across records; there is no tenancy or per-owner order scope.

Permission revocation is visible in new request contexts through the existing array permission cache. Already-authorized in-flight work is not retroactively cancelled. Long-running worker/Octane authorization needs a separate lifecycle review. There are no public permission-management writes, user deletion, password reset, or direct user-permission mutation endpoints.

## Categories, products and warehouses

All three resources provide:

| Method and path | Input | Required permission | Success |
| --- | --- | --- | --- |
| GET /categories, /products or /warehouses | Filters below, page, per_page | corresponding .view | 200 paginated list |
| POST /categories, /products or /warehouses | Creation fields below | corresponding .create | 201 resource |
| GET /categories/{category}, /products/{product} or /warehouses/{warehouse} | None | corresponding .view | 200 resource |
| PATCH /categories/{category}, /products/{product} or /warehouses/{warehouse} | Optional mutable fields below | corresponding .update | 200 resource |
| DELETE /categories/{category}, /products/{product} or /warehouses/{warehouse} | None | corresponding .delete | 204 empty body |

- Category creation requires name; slug is generated from it unless explicitly supplied. Slugs are unique lowercase words separated by hyphens. Names and slugs are at most 255 characters. Name updates preserve the existing slug; an explicit valid unique slug may replace it. A category containing products cannot be deleted (409).
- Products require category_id, name, sku and price. Price must be a nonnegative decimal **string** with up to 13 integral digits and two fractional digits, for example `"19.99"`; numeric floats are rejected. Responses keep two decimal digits. SKU is trimmed and uppercased, unique, at most 64 characters, and matches `[A-Z0-9][A-Z0-9_-]*`. It cannot be submitted on updates, even unchanged. Mutable fields are category_id, name, price and is_active. is_active defaults to true.
- Warehouses require name and code. Code follows the same normalization, uniqueness, pattern and immutability rules as SKU. Mutable fields are name and is_active; is_active defaults to true.

Names are at most 255 characters. Products include their category. All three indexes accept `search` for case-insensitive name matching. Products and warehouses accept `is_active=0` or `is_active=1`; products also accept category_id. Products/warehouses referenced by stock or order history cannot be hard-deleted (409), including zero balance rows and cancelled order history. Deactivation retains historical records. There are no images, variants, nested categories or stock fields on products.

## Inventory and stock quantities

| Method and path | Input | Required permission | Success |
| --- | --- | --- | --- |
| POST /inventory/stock-in | product_id, warehouse_id, quantity | inventory.stock_in | 201 movement |
| POST /inventory/stock-out | product_id, warehouse_id, quantity | inventory.stock_out | 201 movement |
| POST /inventory/transfers | product_id, from_warehouse_id, to_warehouse_id, quantity | inventory.transfer | 201 two movements |
| GET /inventory/balances | Optional product_id, warehouse_id, page, per_page | inventory.view | 200 paginated balances |
| GET /inventory/movements | Optional product_id, warehouse_id, type, page, per_page | inventory.view | 200 paginated movements |

Write quantities are positive whole JSON integers, up to 9223372036854775807. Numeric strings, floats (including 1.0), zero, negative and overflowing quantities return 422. Fractional units require a separate design decision.

A balance exposes physical `quantity`, `reserved_quantity` and computed `available_quantity = quantity - reserved_quantity`. PostgreSQL enforces `0 <= reserved_quantity <= quantity`. Missing balances mean zero stock; lists contain existing rows only. Stock-in changes physical quantity only. Manual stock-out and transfers can consume **available** stock only; shortage or balance overflow returns 409 with no partial changes. For example, physical 10 and reserved 7 allow an outgoing quantity of 3, leaving both physical and reserved at 7. Products and warehouses must be active for new movements. Transfers require different warehouses (422).

Movement quantities are positive absolute amounts. Types are in, out, transfer_in and transfer_out. Each transfer creates transfer_out and transfer_in atomically with the same UUID reference_id. Fulfillment creates out movements with order_id; manual adjustments retain null order_id. Responses include movement ID, product/warehouse IDs and resources, quantity, type, reference_id, order_id, created_by and created_at. History has no update/delete endpoints. Reservation and cancellation create no physical movements.

## Orders and lifecycle

| Method and path | Input | Required permission | Success |
| --- | --- | --- | --- |
| POST /orders | warehouse_id, items: [{product_id, quantity}] | orders.create | 201 pending order |
| GET /orders | Optional status, warehouse_id, page, per_page | orders.view | 200 paginated orders |
| GET /orders/{order} | None | orders.view | 200 order |
| POST /orders/{order}/confirm | Empty body | orders.confirm | 200 confirmed order |
| POST /orders/{order}/fulfill | Empty body | orders.fulfill | 200 fulfilled order |
| POST /orders/{order}/cancel | Empty body | orders.cancel | 200 cancelled order |

An order belongs to one warehouse and has 1–50 distinct product lines, each with a positive whole JSON integer quantity. Creation requires active products/warehouse and reserves every line immediately without reducing physical quantity. Insufficient available stock returns 409 and rolls back the entire order. Clients cannot submit prices, totals, snapshots, status or creator. Product name, SKU and price are captured from the database. Exact decimal line/grand totals are returned as strings, with DECIMAL(15,2) unit prices and DECIMAL(18,2) line/grand totals; monetary overflow returns 422. Item snapshots remain stable after catalog changes. Resources include items, warehouse and safe creator identity. There are no order edit/delete endpoints.

| Transition | Stock effect |
| --- | --- |
| pending → confirmed | Status only; reservations retained |
| pending or confirmed → cancelled | Release reservations; physical quantity unchanged |
| confirmed → fulfilled | Consume physical and reserved quantities; append order-linked out movements |

Cancelled and fulfilled are terminal. Pending cannot be fulfilled directly. Invalid or repeated transitions return 409 without changing stock. Cancellation remains possible after product/warehouse deactivation; fulfillment requires them active. PostgreSQL locks serialize competing reservations and transitions. Payments, shipping, discounts, taxes, returns and reservation expiry are outside scope.

## Idempotency and retries

The optional `Idempotency-Key` header protects only POST /inventory/stock-in, /inventory/stock-out, /inventory/transfers and /orders. Use a new unpredictable key (for example a UUID) for each logical operation; reuse it for that operation's retries. Keys are case-sensitive, 8–128 safe ASCII characters: letters, digits, `.`, `_`, `:`, `-`. Malformed or repeated headers return 422. Omitting the header permits duplicate writes.

Same user + operation + key + canonical validated payload returns the original successful status and JSON data, including movement/order IDs and snapshots, without repeating effects or reservations. Different validated payload returns 409. Other users or operations are independent. Object key order does not matter; integer ID strings normalize to integers; list order remains significant. Responses may differ in whitespace/object key ordering because storage uses JSONB. Each HTTP attempt gets a new X-Request-ID header; it is not cached in successful JSON.

Claims, business writes and fully serialized success responses commit in one transaction. Concurrent duplicates wait for commit and replay, or execute after rollback. Validation, authorization and business failures are not cached; corrected later retries may reuse failed keys. Every attempt still validates/authenticates/authorizes; revoked or inactive users cannot retrieve replay data. Raw keys are stored only as SHA-256 digests. Records have indefinite retention for now; future cleanup must define a retry window because deleting a record allows its key to execute again. Order transitions ignore this header and retain their existing repeated-transition 409 behavior.

## Response and error formats

Successful resources use `{"data": ...}`. Indexes use page >= 1 and per_page 1..100 (default 15), stable ascending ID ordering, plus Laravel `links` and `meta`. Transfer creation returns a data array; deletes return 204 with no JSON body. Unknown input fields return 422.

API responses carry a server-generated UUID in `X-Request-ID`, ignoring client-supplied values. Errors include the same value as request_id:

```json
{"message":"Insufficient stock.","request_id":"<server-generated-uuid>"}
```

Validation additionally includes an errors object mapping field paths to message arrays:

```json
{"message":"The quantity field must be at least 1.","errors":{"quantity":["The quantity field must be at least 1."]},"request_id":"<server-generated-uuid>"}
```

| Status | Meaning |
| --- | --- |
| 401 | Missing/invalid/revoked token, inactive user, or invalid login credentials |
| 403 | Missing permission or forbidden access-management operation |
| 404 | Missing/malformed resource or unknown route; message is Not Found. |
| 409 | Insufficient stock, invalid transition, referenced-record deletion, protected role/admin rule, or idempotency conflict |
| 422 | Invalid fields, immutable identifiers, malformed key, inactive movement participants or monetary overflow |
| 429 | Rate limit exceeded; Retry-After and rate-limit headers are retained |
| 500 | Unexpected error; generic Server Error. without internal details |
| 503 | Dependency readiness failure or maintenance; generic Service Unavailable. |

Unknown email, incorrect password and inactive login preserve the same 401 message: `The provided credentials are incorrect.` Meaningful business and validation messages remain intact. API errors omit traces, SQL and internal exception details even with debug enabled; production must still set APP_DEBUG=false for the rest of Laravel. Unexpected API reports include request ID, method, named route, route path template and exception class, never exception messages, full bodies, query values, raw keys or authorization headers. Give the request ID when investigating a failure. Expected 4xx exceptions are not logged as application errors.

## Liveness and readiness

GET /health is public liveness: `200 {"data":{"status":"ok"}}`, without database or Redis queries. GET /ready is public readiness: PostgreSQL `SELECT 1` succeeds with `200 {"data":{"status":"ready"}}`, or returns a generic correlated 503 without connection diagnostics. Redis is not currently required for business correctness and is not probed. A reachable database does not prove schema currency, migration completion or every dependency. Infrastructure failures before Laravel boots cannot carry application-generated request IDs.

## Curl workflows

These examples use curl and jq with the development base URL. Use placeholders for your own credentials and never paste real tokens into committed files. The local bootstrap command only works once, with APP_ENV=local and an existing active user; it is not production administrator provisioning.

```sh
BASE=http://localhost:8080/api/v1
EMAIL=your-email@example.com
PASSWORD='<your-strong-password>'

REGISTER=$(jq -n --arg email "$EMAIL" --arg password "$PASSWORD" \
  '{name:"Local User",email:$email,password:$password,password_confirmation:$password}' | \
  curl --fail-with-body -sS "$BASE/auth/register" -H 'Accept: application/json' \
  -H 'Content-Type: application/json' --data-binary @-)
TOKEN=$(printf '%s' "$REGISTER" | jq -r '.data.token')
docker compose exec app php artisan stockflow:bootstrap-admin "$EMAIL" --no-interaction

# Subsequent login (also issues an independent token).
LOGIN=$(jq -n --arg email "$EMAIL" --arg password "$PASSWORD" '{email:$email,password:$password}' | \
  curl --fail-with-body -sS "$BASE/auth/login" -H 'Accept: application/json' \
  -H 'Content-Type: application/json' --data-binary @-)
TOKEN=$(printf '%s' "$LOGIN" | jq -r '.data.token')

CATEGORY_ID=$(curl --fail-with-body -sS "$BASE/categories" \
  -H "Authorization: Bearer $TOKEN" -H 'Accept: application/json' -H 'Content-Type: application/json' \
  --data '{"name":"Tools"}' | jq -r '.data.id')
PRODUCT_ID=$(jq -n --argjson category "$CATEGORY_ID" \
  '{category_id:$category,name:"Hammer",sku:"HAMMER-001",price:"19.99"}' | \
  curl --fail-with-body -sS "$BASE/products" -H "Authorization: Bearer $TOKEN" \
  -H 'Accept: application/json' -H 'Content-Type: application/json' --data-binary @- | jq -r '.data.id')
WAREHOUSE_ID=$(curl --fail-with-body -sS "$BASE/warehouses" -H "Authorization: Bearer $TOKEN" \
  -H 'Accept: application/json' -H 'Content-Type: application/json' \
  --data '{"name":"Main","code":"MAIN"}' | jq -r '.data.id')
DESTINATION_ID=$(curl --fail-with-body -sS "$BASE/warehouses" -H "Authorization: Bearer $TOKEN" \
  -H 'Accept: application/json' -H 'Content-Type: application/json' \
  --data '{"name":"Secondary","code":"SECONDARY"}' | jq -r '.data.id')

# New key for this stock-in. Reuse the same key and body for a safe retry.
STOCK_KEY=$(cat /proc/sys/kernel/random/uuid)
STOCK_BODY=$(jq -n --argjson product "$PRODUCT_ID" --argjson warehouse "$WAREHOUSE_ID" \
  '{product_id:$product,warehouse_id:$warehouse,quantity:10}')
curl --fail-with-body -sS "$BASE/inventory/stock-in" -H "Authorization: Bearer $TOKEN" \
  -H 'Accept: application/json' -H 'Content-Type: application/json' -H "Idempotency-Key: $STOCK_KEY" --data "$STOCK_BODY"

ORDER_KEY=$(cat /proc/sys/kernel/random/uuid)
ORDER_BODY=$(jq -n --argjson product "$PRODUCT_ID" --argjson warehouse "$WAREHOUSE_ID" \
  '{warehouse_id:$warehouse,items:[{product_id:$product,quantity:3}]}')
ORDER=$(curl --fail-with-body -sS "$BASE/orders" -H "Authorization: Bearer $TOKEN" \
  -H 'Accept: application/json' -H 'Content-Type: application/json' -H "Idempotency-Key: $ORDER_KEY" --data "$ORDER_BODY")
ORDER_ID=$(printf '%s' "$ORDER" | jq -r '.data.id')
# Balance is now physical 10, reserved 3, available 7.
curl --fail-with-body -sS "$BASE/inventory/balances?product_id=$PRODUCT_ID&warehouse_id=$WAREHOUSE_ID" \
  -H "Authorization: Bearer $TOKEN" -H 'Accept: application/json'
for ACTION in confirm fulfill; do
  curl --fail-with-body -sS -X POST "$BASE/orders/$ORDER_ID/$ACTION" \
    -H "Authorization: Bearer $TOKEN" -H 'Accept: application/json'
done
# Physical is now 7, reserved 0. Transfer two available units atomically.
TRANSFER_KEY=$(cat /proc/sys/kernel/random/uuid)
jq -n --argjson product "$PRODUCT_ID" --argjson from "$WAREHOUSE_ID" --argjson to "$DESTINATION_ID" \
  '{product_id:$product,from_warehouse_id:$from,to_warehouse_id:$to,quantity:2}' | \
  curl --fail-with-body -sS "$BASE/inventory/transfers" -H "Authorization: Bearer $TOKEN" \
  -H 'Accept: application/json' -H 'Content-Type: application/json' -H "Idempotency-Key: $TRANSFER_KEY" --data-binary @-

# Custom role example. Assign roles only after listing /roles for IDs;
# PUT /users/{other-user}/roles replaces the full set and cannot target yourself.
curl --fail-with-body -sS "$BASE/roles" -H "Authorization: Bearer $TOKEN" \
  -H 'Accept: application/json' -H 'Content-Type: application/json' \
  --data '{"name":"inventory-reader","permissions":["inventory.view"]}'
curl --fail-with-body -sS -X POST "$BASE/auth/logout" \
  -H "Authorization: Bearer $TOKEN" -H 'Accept: application/json'
curl -sS -i "$BASE/health"
curl -sS -i "$BASE/ready"
```

The UUID commands above use Linux /proc; on other systems use `uuidgen`. Re-running creation examples with the same SKU/code/slug returns 422; re-running a protected operation with a new key creates new work. For an order you want to abandon, POST /orders/{order}/cancel while pending or confirmed instead of fulfilling it.
