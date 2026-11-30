# Server sizing (for Phase 11, launch)

Starting values for one Hostinger KVM 1 (4 GB RAM, 1 vCPU) running PHP-FPM, PostgreSQL 17 and Redis together.
They come from the 2026-11-29 audit. Measure under real load and adjust before going live; nothing here has been applied yet.

## PHP-FPM (PHP 8.4)

| Setting                                 | Value       | Why                                                                                     |
| --------------------------------------- | ----------- | --------------------------------------------------------------------------------------- |
| `pm`                                    | `dynamic`   |                                                                                         |
| `pm.max_children`                       | 6–8         | ~60–100 MB per worker; leaves room for Postgres and Redis on 4 GB                       |
| `memory_limit`                          | `256M`      | Excel import of 5,000 rows and report exports                                           |
| `upload_max_filesize` / `post_max_size` | `8M` / `8M` | The import accepts 5 MB files. PHP's default 2 MB rejects them before Laravel sees them |
| `opcache.enable`                        | `1`         |                                                                                         |
| `opcache.validate_timestamps`           | `0`         | Reset opcache on every deploy (`php artisan optimize` + FPM reload)                     |

## PostgreSQL 17

| Setting                | Value    |
| ---------------------- | -------- |
| `shared_buffers`       | `512MB`  |
| `effective_cache_size` | `1536MB` |
| `work_mem`             | `8MB`    |
| `maintenance_work_mem` | `128MB`  |
| `max_connections`      | `30`     |

- **Never** put PgBouncer in transaction-pooling mode in front of the app, and never turn on `PDO::ATTR_PERSISTENT`.
  The tenant context (`app.account_id`, `app.store_ids`, `app.bypass`) is set per database session with
  `set_config(..., false)`. A pooled or persistent connection would carry one request's tenant into another's.
- Migrations run as `kallaa_owner`, the app as `kallaa_app` (NOBYPASSRLS). See [ARCHITECTURE.md](ARCHITECTURE.md).

## Redis

| Setting            | Value          | Why                                                                         |
| ------------------ | -------------- | --------------------------------------------------------------------------- |
| `maxmemory`        | `256mb`        |                                                                             |
| `maxmemory-policy` | `volatile-lru` | Sessions, cache and the queue share Redis; only keys with a TTL are evicted |

## Local machine

Homebrew's PHP ships `upload_max_filesize = 2M`. To try a 5 MB import locally, set it to `8M` in
`/opt/homebrew/etc/php/8.4/php.ini` and restart `php artisan serve`.
