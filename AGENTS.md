# StockFlow coding conventions

- Scope work to the requested PR. PR 01 is infrastructure only; authentication starts in PR 02.
- Target PHP 8.5 and Laravel 13. Confirm installed package versions before using APIs.
- Read applicable `.ai/rules/index.md` entries when present and activate relevant `.agents/skills` skills. Consult Boost search-docs for framework APIs.
- Follow Laravel conventions and sibling files. Use Artisan generators with `--no-interaction`.
- Version API routes under `/api/v1`; use descriptive names, explicit PHP types and braces for control structures.
- Keep controllers thin. Use Form Requests, policies and API Resources for future business endpoints. Avoid speculative abstractions and generic repositories.
- Never commit `.env`, keys or credentials. Read environment variables through configuration.
- Write Pest feature tests for behavior and authorization boundaries. Use factories and a disposable PostgreSQL test database; never refresh a shared development database.
- Run the narrowest relevant tests, then required checks. Report exact commands and failures; never claim unexecuted checks passed. Ask the user to run `php artisan test --compact` after feature tests pass.
- Run `vendor/bin/pint --dirty --format agent` after PHP changes. CI uses `vendor/bin/pint --test`.
- Do not add dependencies, unrelated files or documentation unless requested. Preserve existing tests.
