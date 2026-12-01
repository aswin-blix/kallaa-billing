# Kallaa Billing — docs (start here)

Multi-store billing, stock and accounts app for Indian retail shops. Laravel 13 + Vue 3 + PostgreSQL 17 with row-level security.

If you are a coding agent picking this project up, read in this order:

1. [PROGRESS.md](PROGRESS.md) — where the project is right now and what is next.
2. [PLAN.md](PLAN.md) — goals, ground rules, stack, all phases and the next phase's scope.
3. [ARCHITECTURE.md](ARCHITECTURE.md) — system diagram, tenancy / RLS, auth, numbering, code map, how to add things, gotchas.
4. [local-dev.md](local-dev.md) — setup, commands, checks, local demo logins.
5. [DECISIONS.md](DECISIONS.md) — why things are the way they are. Don't undo a decision without asking the owner.
6. [WORKLOG.md](WORKLOG.md) — dated history of every session.
7. [SIZING.md](SIZING.md) — PHP-FPM / Postgres / Redis starting values for launch (Phase 11).
8. [AUDIT-2026-11-29.md](AUDIT-2026-11-29.md) — full audit and its fix log.
9. `hsbill-blueprint.html` — the original research: HSBill reference, competitors, stack and hosting rationale.

## The system on one page

[![Kallaa Billing system architecture](diagrams/kallaa-architecture.svg)](ARCHITECTURE.md#system-diagram)

What each box is, and how to rebuild the picture: [ARCHITECTURE.md → System diagram](ARCHITECTURE.md#system-diagram).

## Keeping docs current (required)

At the end of every working session, and whenever a phase changes status:

- **PROGRESS.md** — update "Where we are", the check results, done items, gaps and "Next up". Bump the date.
- **WORKLOG.md** — add a dated entry at the top: what was done, checks run, problems and fixes, what is left.
- **PLAN.md** — update phase status and scope if anything changed.
- **DECISIONS.md** — add a row for any new decision.
- **ARCHITECTURE.md** — add new subsystems, conventions and gotchas.
- **diagrams/kallaa-architecture.json + .svg** — in the same commit as any change to a service, store, boundary or call path.
- **local-dev.md** — new setup steps, commands or demo data.

Never write real passwords, API keys or customer data in these files.
