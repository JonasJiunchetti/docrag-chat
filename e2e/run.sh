#!/bin/sh
# Runs the Playwright journeys (specs/features/011). From the repo root: sh e2e/run.sh [playwright args]
#
# It puts the stack on the e2e overlay (throwaway database, fake AI driver, built SPA behind prod.conf),
# resets only the docrag_e2e database, runs the tests, and always leaves the stack as it found it:
# a running stack goes back to the dev configuration, a stopped one is stopped again (volumes kept).
# It honours COMPOSE_PROJECT_NAME, so a worktree can run it next to another stack, and COMPOSE_FILE
# for the dev configuration it restores (the overlay run itself always uses the two files below).
set -eu

cd "$(dirname "$0")/.."

E2E_DB=docrag_e2e

e2e() { docker compose -f docker-compose.yml -f docker-compose.e2e.yml "$@"; }
dev() { docker compose "$@"; }

if [ -n "$(dev ps --status running --quiet app)" ]; then
  was_running=1
else
  was_running=0
fi

restore() {
  status=$?
  trap - EXIT INT TERM
  echo "e2e: leaving the stack as it was found"
  if [ "$was_running" = 1 ]; then
    dev up -d --wait || { echo "e2e: could not restore the dev stack" >&2; [ "$status" -ne 0 ] || status=1; }
  else
    e2e down || { echo "e2e: could not stop the stack" >&2; [ "$status" -ne 0 ] || status=1; }
  fi
  exit "$status"
}
trap restore EXIT
trap 'exit 130' INT
trap 'exit 143' TERM

echo "e2e: starting the database"
e2e up -d --wait db

echo "e2e: making sure the $E2E_DB database exists"
e2e exec -T db sh -c 'psql -v ON_ERROR_STOP=1 -U "$POSTGRES_USER" -d "$POSTGRES_DB"' <<SQL
SELECT 'CREATE DATABASE $E2E_DB' WHERE NOT EXISTS (SELECT FROM pg_database WHERE datname = '$E2E_DB')
\gexec
SQL

echo "e2e: starting the app and web with the e2e overlay"
# The web container mounts this folder; created here so Docker does not create it as root.
mkdir -p frontend/dist
e2e up -d --wait app web

echo "e2e: building the SPA"
e2e exec -T -w /var/www/frontend app sh -c 'npm ci && npm run build'

echo "e2e: checking which database the app points at"
target=$(e2e exec -T -w /var/www/backend app php <<'PHP'
<?php
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
echo config('database.connections.'.config('database.default').'.database');
PHP
)
if [ "$target" != "$E2E_DB" ]; then
  echo "e2e: refusing to reset \"$target\": the app must point at $E2E_DB (is docker-compose.e2e.yml in use?)" >&2
  exit 1
fi

echo "e2e: resetting $E2E_DB and seeding the e2e accounts"
e2e exec -T -w /var/www/backend app php artisan migrate:fresh --seed --seeder=E2eSeeder --force

# Last, so the worker starts on a migrated docrag_e2e (it exits when the jobs table is missing).
echo "e2e: starting the queue worker on $E2E_DB"
e2e up -d --wait queue

echo "e2e: running Playwright"
e2e run --rm -T e2e sh -c 'npm ci && npx playwright test "$@"' sh "$@"
