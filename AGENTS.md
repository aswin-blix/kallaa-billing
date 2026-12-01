# Agent instructions — Kallaa Billing

Read [docs/README.md](docs/README.md) first, then [docs/PROGRESS.md](docs/PROGRESS.md) and [docs/PLAN.md](docs/PLAN.md).

## Rules

- **Local first.** Build and test on this machine. Never deploy until the owner confirms the phase locally.
- **One phase at a time.** Only start a phase when the owner asks for it.
- Commit regularly: small, logical commits on `main` after each working step that passes the checks (owner's standing request, 2026-11-29). No remote yet; push only when the owner asks.
- Use PHP 8.4: `export PATH="/opt/homebrew/opt/php@8.4/bin:/opt/homebrew/opt/postgresql@17/bin:$PATH"`.
- Migrations always run as the schema owner: `php artisan migrate --database=pgsql_owner`.
- Every new tenant table needs RLS (`App\Support\Tenancy\Rls`) and an isolation test. See [docs/ARCHITECTURE.md](docs/ARCHITECTURE.md).
- Before saying work is done, run: `php artisan test`, `vendor/bin/phpstan analyse --memory-limit=1G`, `vendor/bin/pint --test`, `npm run types:check && npm run check`, `npm test`, `npm run build`.
- Don't put real credentials in code, docs or chat.
- Any change to a service, store, boundary or call path updates the system diagram (`docs/diagrams/kallaa-architecture.json` and the exported `.svg`) in the same commit. Rebuild steps: [docs/ARCHITECTURE.md](docs/ARCHITECTURE.md#system-diagram).

## Keep the docs updated (required)

At the end of every session and whenever a phase changes status, update:

- `docs/PROGRESS.md` — current state, check results, next step (bump the date).
- `docs/WORKLOG.md` — new dated entry at the top.
- `docs/PLAN.md`, `docs/DECISIONS.md`, `docs/ARCHITECTURE.md`, `docs/local-dev.md` — when their content changes.
