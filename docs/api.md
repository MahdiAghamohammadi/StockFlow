# StockFlow API v1

Base URL for the supplied development setup: `http://localhost:8080/api/v1`. Send `Accept: application/json` and JSON bodies. Protected endpoints accept `Authorization: Bearer <token>`. No cookies or CSRF handshake are required for bearer clients.

## Endpoints

| Method and path | Input | Authorization | Success |
| --- | --- | --- | --- |
| GET /health | None | Public | 200 liveness |
| POST /auth/register | name, email, password, password_confirmation | Public, 5 requests/minute/IP | 201 user and token |
| POST /auth/login | email, password | Public, 5 requests/minute/normalized email+IP and 30/minute/IP | 200 user and token |
| POST /auth/logout | None | Active authenticated user and actual bearer token | 200 message |
| GET /auth/me | None | Active authenticated user | 200 UserResource |
| GET /users | page, per_page | users.view | 200 paginated users |
| GET /users/{user} | None | users.view | 200 UserResource |
| PATCH /users/{user} | Optional name, email, is_active | users.update | 200 UserResource |
| PUT /users/{user}/roles | role_ids: integer list, explicitly present | roles.assign; cannot target yourself | 200 user_id and role_ids |
| GET /roles | page, per_page | roles.view | 200 paginated roles |
| POST /roles | name, permissions: string list, explicitly present | roles.create | 201 RoleResource |
| PUT /roles/{role} | name and permissions, both supplied | roles.update | 200 RoleResource |
| DELETE /roles/{role} | None | roles.delete | 204 empty body |
| GET /permissions | page, per_page | permissions.view | 200 paginated permissions |

Role resource update also accepts PATCH with the same complete payload as PUT. There is no user deletion, password update/reset, permission creation, or direct user-permission mutation endpoint in this PR.

## Input and response contracts

Registration accepts exactly its four listed fields. Email is trimmed and lowercased consistently for registration, login and updates; duplicates return 422. Passwords require 12 or more characters, upper/lowercase letters, a number and a symbol, with a maximum of 72 bytes for bcrypt. The confirmation must match. Login permits existing passwords within the same byte limit. Unrecognized fields are rejected with 422, including empty roles/permissions fields, password hashes, verification timestamps and guard overrides.

User updates permit only name, email and is_active. Changing email clears its verification timestamp. Deactivating an account revokes all its personal access tokens, and inactive accounts cannot authenticate. A last active administrator cannot be deactivated.

Role names are lowercased, at most 100 characters, and match `[a-z][a-z0-9_-]*`. Names are unique within web. All role/permission IDs and names are validated against existing web records. Permission names must also belong to the server's catalog. No caller chooses guard_name.

All list endpoints use page >= 1 and per_page 1..100 (default 15), with stable ID ordering. A typical success is `{"data": ...}`. Paginated resources also contain Laravel's `links` and `meta`. UserResource includes only id, name, email, is_active, sorted role names and sorted effective permission names. RoleResource includes id, name, guard_name and sorted permission names. Permission resources include id, name and guard_name. Neither passwords, remember tokens nor token hashes are serialized.

Register/login return `{"data":{"user":{...},"token":"<issued-once>","token_type":"Bearer"}}` with `Cache-Control: no-store`. The plain token is available only in that issuance response. Each login issues an independent token. Tokens retain the existing Sanctum no-expiry default; store them securely. Me never reissues or returns a token. Logout returns `{"data":{"message":"Logged out."}}`, deleting only the current token. Session-authenticated logout, even with a bearer header, returns 422 and deletes no token. New PHP-FPM application contexts reload permissions using a request-local array cache, so already-issued tokens use current permissions. In-flight requests may already have authorized an operation; they are not retroactively cancelled. Long-running workers and Octane require a separate lifecycle review; see [architecture](architecture.md).

Errors use Laravel's JSON `message` and, for validation, `errors` fields. Missing/invalid/revoked tokens and inactive users return 401. Unknown email, incorrect password and inactive login all use the same 401 message: `The provided credentials are incorrect.` Permission denials return 403, missing or malformed resource IDs return 404, system-role and last-admin conflicts return 409, invalid input returns 422, and throttling returns 429 with Retry-After. Rate limits count requests, including invalid and successful ones.

## Roles and authorization

Run `php artisan migrate --seed --no-interaction`. Seeding is idempotent and creates no accounts:

- admin: all eight permissions.
- staff: users.view only.
- Publicly registered users: no roles and no permissions.

The server-controlled permissions are users.view, users.update, roles.view, roles.create, roles.update, roles.delete, roles.assign and permissions.view. All use guard_name=web. Actual bearer-token requests exercise that guard through User's explicit guard setting. Policies and Spatie-backed Gates authorize every management action; client-facing permission lists are informational.

Admin and staff are protected system roles: API callers cannot rename them, alter their permissions or delete them. Use custom roles for other permission combinations. Delegated managers can only create/grant permission sets they already hold. Updating/deleting a custom role also requires holding its current permissions. Assigning the admin role additionally requires the caller to carry admin. Self role changes are forbidden even for admin.

Role assignment replaces the complete role set. Omitted/null role_ids is invalid; an explicit empty list clears roles only when authorized and when last-admin protection permits it. Removing the admin role from, or deactivating, the last active admin returns 409. Concurrent supported management writes serialize through a PostgreSQL transaction advisory lock before re-reading membership. Direct database/package writes bypass those service rules.

## Manual curl walkthrough

These examples require curl and jq and use a local account you create. Set a fresh email and a strong password in your shell; no password or privileged account is seeded. Replace the password placeholder before running. Captured token responses are not printed by these commands.

```sh
BASE=http://localhost:8080/api/v1
EMAIL=your-email@example.com
PASSWORD='<your-strong-password>'

# Register: 201, initially no roles.
REGISTER=$(jq -n --arg email "$EMAIL" --arg password "$PASSWORD" \
  '{name:"Local User",email:$email,password:$password,password_confirmation:$password}' | \
  curl --fail-with-body -sS "$BASE/auth/register" \
  -H 'Accept: application/json' -H 'Content-Type: application/json' --data-binary @-)
REGISTER_TOKEN=$(printf '%s' "$REGISTER" | jq -r '.data.token')

# Login: 200, a separate token.
LOGIN=$(jq -n --arg email "$EMAIL" --arg password "$PASSWORD" \
  '{email:$email,password:$password}' | \
  curl --fail-with-body -sS "$BASE/auth/login" \
  -H 'Accept: application/json' -H 'Content-Type: application/json' --data-binary @-)
TOKEN=$(printf '%s' "$LOGIN" | jq -r '.data.token')

# Me: 200 with a safe user resource.
curl --fail-with-body -sS "$BASE/auth/me" \
  -H 'Accept: application/json' -H "Authorization: Bearer $TOKEN"

# Once only, on APP_ENV=local, after seeding and creating this account:
docker compose exec app php artisan stockflow:bootstrap-admin "$EMAIL" --no-interaction

# Authorized role management: 201; before bootstrap this request returns 403.
curl --fail-with-body -sS "$BASE/roles" \
  -H 'Accept: application/json' -H 'Content-Type: application/json' \
  -H "Authorization: Bearer $TOKEN" \
  --data '{"name":"auditor","permissions":["users.view"]}'

# Logout: 200, revoke this login token only.
curl --fail-with-body -sS -X POST "$BASE/auth/logout" \
  -H 'Accept: application/json' -H "Authorization: Bearer $TOKEN"
# This must now return 401.
curl -sS -i "$BASE/auth/me" -H 'Accept: application/json' -H "Authorization: Bearer $TOKEN"
# The independently issued registration token still works.
curl --fail-with-body -sS "$BASE/auth/me" \
  -H 'Accept: application/json' -H "Authorization: Bearer $REGISTER_TOKEN"
```

To assign roles as an authorized administrator, first list `/roles` to obtain IDs, then `PUT /users/{user}/roles` with `{"role_ids":[<role-id>]}`. Use another administrator to change your own account's roles. The local bootstrap command refuses an existing admin, inactive/missing users and every non-local environment; production administrator provisioning is intentionally outside this command.
