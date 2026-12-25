#!/usr/bin/env bash
# Build a throwaway copy of the site with a made-up school in it, then open
# every page as every kind of user (see sweep.py). Your own config, database
# and uploads are not touched.
#
# Needs an empty database whose name ends in _sweep:
#   SWEEP_DB=lg_sweep SWEEP_DB_USER=root SWEEP_DB_PASSWORD=test bash tests/sweep/run.sh
set -euo pipefail

ROOT="$(cd "$(dirname "$0")/../.." && pwd)"
DB="${SWEEP_DB:-lg_sweep}"
DB_USER="${SWEEP_DB_USER:-root}"
export MYSQL_PWD="${SWEEP_DB_PASSWORD:-}"
PORT="${SWEEP_PORT:-8099}"

SITE="$(mktemp -d)"
SERVER=""
trap '[ -z "$SERVER" ] || kill "$SERVER" 2>/dev/null || true; rm -rf "$SITE" "$SITE.log"' EXIT
tar -C "$ROOT" -c --exclude=.git --exclude=includes/config.php --exclude='uploads/*/*.*' . | tar -C "$SITE" -x

cat > "$SITE/includes/config.php" <<PHP
<?php
return [
    'db' => ['host' => '127.0.0.1', 'name' => '$DB', 'user' => '$DB_USER', 'password' => getenv('MYSQL_PWD'), 'charset' => 'utf8mb4'],
    'app' => ['name' => 'Little Graduates', 'short_name' => 'LG', 'session_name' => 'LG_SWEEP', 'timezone' => 'Asia/Kolkata'],
];
PHP

for file in schema seeds; do
  mysql -h 127.0.0.1 -u "$DB_USER" "$DB" < "$SITE/sql/$file.sql"
done
(cd "$SITE" && php migrate.php) > "$SITE.log" 2>&1 || { cat "$SITE.log"; exit 1; }
# Every deployment runs this against the live site before copying anything.
PREFLIGHT="$(mktemp -d)"
php "$ROOT/.github/scripts/prepare-fee-plans.php" "$SITE" "$PREFLIGHT" | grep -qx 'Fee plans ready' ||
  { rm -rf "$PREFLIGHT"; echo 'The deployment preflight failed, so a deployment would stop.'; exit 1; }
rm -rf "$PREFLIGHT"
PEOPLE="$(php "$SITE/tests/sweep/seed.php")"
php "$SITE/tests/parent_page_test.php"
php "$SITE/tests/sweep/maintenance.php"

cd "$SITE"
PHP_CLI_SERVER_WORKERS=4 php -d error_reporting=-1 -d log_errors=1 -S "127.0.0.1:$PORT" > "$SITE.log" 2>&1 &
SERVER=$!
for _ in $(seq 50); do curl -sf -o /dev/null "http://127.0.0.1:$PORT/login.php" && break; sleep 0.1; done
python3 tests/sweep/sweep.py "http://127.0.0.1:$PORT" "$PEOPLE" "$SITE.log"
