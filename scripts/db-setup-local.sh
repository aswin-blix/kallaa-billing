#!/usr/bin/env bash
# Creates the local PostgreSQL roles and databases for Kallaa Billing.
#
#   kallaa_owner  owns the schema and runs migrations (php artisan migrate uses the "pgsql_owner" connection)
#   kallaa_app    used by the running app; NOT the table owner, so row-level security applies to it
#
# Safe to re-run: existing roles keep their passwords unless --reset-passwords is given.
# Writes DB_* values into .env (creating it from .env.example if needed).
set -euo pipefail

cd "$(dirname "$0")/.."
PSQL="${PSQL:-psql}"
SUPERUSER_DB="${SUPERUSER_DB:-postgres}"
RESET="${1:-}"

[ -f .env ] || cp .env.example .env

get_env() { grep -E "^$1=" .env | head -1 | cut -d= -f2- | tr -d '"' || true; }
set_env() {
  if grep -qE "^$1=" .env; then
    sed -i '' -E "s|^$1=.*|$1=$2|" .env
  else
    printf '%s=%s\n' "$1" "$2" >> .env
  fi
}

OWNER_PW="$(get_env DB_OWNER_PASSWORD)"
APP_PW="$(get_env DB_PASSWORD)"
if [ -z "$OWNER_PW" ] || [ "$OWNER_PW" = "null" ] || [ "$RESET" = "--reset-passwords" ]; then OWNER_PW="$(openssl rand -hex 16)"; fi
if [ -z "$APP_PW" ] || [ "$APP_PW" = "null" ] || [ "$RESET" = "--reset-passwords" ]; then APP_PW="$(openssl rand -hex 16)"; fi

$PSQL -v ON_ERROR_STOP=1 -d "$SUPERUSER_DB" -q <<SQL
DO \$\$
BEGIN
  IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'kallaa_owner') THEN
    CREATE ROLE kallaa_owner LOGIN;
  END IF;
  IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'kallaa_app') THEN
    CREATE ROLE kallaa_app LOGIN NOBYPASSRLS;
  END IF;
END
\$\$;
ALTER ROLE kallaa_owner WITH PASSWORD '$OWNER_PW';
ALTER ROLE kallaa_app   WITH PASSWORD '$APP_PW' NOBYPASSRLS NOSUPERUSER;
SQL

for DB in kallaa kallaa_test; do
  if ! $PSQL -d "$SUPERUSER_DB" -tAc "SELECT 1 FROM pg_database WHERE datname = '$DB'" | grep -q 1; then
    $PSQL -v ON_ERROR_STOP=1 -d "$SUPERUSER_DB" -q -c "CREATE DATABASE $DB OWNER kallaa_owner ENCODING 'UTF8' TEMPLATE template0"
  fi
  $PSQL -v ON_ERROR_STOP=1 -d "$DB" -q <<SQL
REVOKE ALL ON SCHEMA public FROM PUBLIC;
ALTER SCHEMA public OWNER TO kallaa_owner;
GRANT USAGE ON SCHEMA public TO kallaa_app;
GRANT CONNECT ON DATABASE $DB TO kallaa_app;
-- Tables and sequences created later by kallaa_owner are usable (not owned) by kallaa_app.
ALTER DEFAULT PRIVILEGES FOR ROLE kallaa_owner IN SCHEMA public
  GRANT SELECT, INSERT, UPDATE, DELETE ON TABLES TO kallaa_app;
ALTER DEFAULT PRIVILEGES FOR ROLE kallaa_owner IN SCHEMA public
  GRANT USAGE, SELECT, UPDATE ON SEQUENCES TO kallaa_app;
ALTER DEFAULT PRIVILEGES FOR ROLE kallaa_owner IN SCHEMA public
  GRANT EXECUTE ON FUNCTIONS TO kallaa_app;
SQL
done

set_env DB_CONNECTION pgsql
set_env DB_HOST 127.0.0.1
set_env DB_PORT 5432
set_env DB_DATABASE kallaa
set_env DB_USERNAME kallaa_app
set_env DB_PASSWORD "$APP_PW"
set_env DB_OWNER_USERNAME kallaa_owner
set_env DB_OWNER_PASSWORD "$OWNER_PW"

echo "Local databases ready: kallaa, kallaa_test (roles kallaa_owner, kallaa_app). Credentials written to .env."
