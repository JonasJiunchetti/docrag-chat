# docrag-chat

Laravel 12 API + React SPA, run entirely through Docker. See `docs/foundations.md` for the engineering decisions.

## Setup

```bash
cp .env.example .env                    # set HOST_UID/HOST_GID from `id -u` / `id -g`
cp backend/.env.example backend/.env    # then set DB_PASSWORD to match POSTGRES_PASSWORD
cp frontend/.env.example frontend/.env
docker compose up -d --build
docker compose exec app bash -c 'cd backend && composer install && php artisan key:generate'
docker compose exec app bash -c 'cd frontend && npm install'
```

## Daily commands

```bash
docker compose up -d / docker compose down
docker compose exec app bash
docker compose exec app bash -c 'cd backend && php artisan <cmd>'
docker compose exec app bash -c 'cd frontend && npm run dev'     # SPA at http://localhost:8080
docker compose restart queue                                     # after backend changes: the worker keeps the old code in memory
docker compose logs -f queue                                     # document processing logs (extract, chunk, embed)
```

Uploaded documents are processed by the `queue` worker and need `GEMINI_API_KEY` in `backend/.env` (embeddings). Their text is sent to the Gemini free tier, so upload only non-confidential documents.

`docker compose down -v` deletes the database volume; use it only on purpose.

### AI driver and provider smoke check

`AI_DRIVER` in `backend/.env` is `real` (default: Gemini and Groq) or `fake` (deterministic stand-ins that need no provider, for the e2e journeys). `fake` stops the app at boot when `APP_ENV=production`.

`php artisan ai:smoke` checks that Gemini and Groq still answer the way the app expects (vector size, streaming, citation format). It sends one fixed, non-confidential sentence (3 requests) and needs `GEMINI_API_KEY` and `GROQ_API_KEY` and `AI_DRIVER=real`. It is not part of the tests; the weekly `smoke` workflow runs it. By hand:

```bash
docker compose exec -T -w /var/www/backend app php artisan ai:smoke
```

## Checks (inside the `app` container)

```bash
# backend/
vendor/bin/pint --test && vendor/bin/phpstan analyse && vendor/bin/pest
# frontend/
npx eslint . && npx prettier --check . && npx tsc -b && npx vitest run
```

### Mutation tests (inside the `app` container)

Pest mutates the classes listed in `covers()` and fails below the minimum score (CI job `mutation`). pcov is installed in the `dev` image but switched off, so turn it on for the run (about 30 s in parallel, about 2 min without `--parallel`):

```bash
docker compose exec -T app sh -c 'mkdir -p /tmp/pcov-on && echo pcov.enabled=1 > /tmp/pcov-on/pcov.ini'
docker compose exec -T -w /var/www/backend -e PHP_INI_SCAN_DIR=/usr/local/etc/php/conf.d:/tmp/pcov-on app vendor/bin/pest --mutate --parallel --min=91
# without --parallel, `php -d pcov.enabled=1` is enough:
docker compose exec -T -w /var/www/backend app php -d pcov.enabled=1 vendor/bin/pest --mutate --min=91
```

Do not use `--parallel` with `php -d pcov.enabled=1` or `--passthru-php`: the workers lose pcov, or the flag leaks into the mutant runs and every mutant looks killed.

### End-to-end journeys (Playwright)

Four journeys (login, upload, cited answer, not found) run in a real browser against the full stack with `AI_DRIVER=fake`, so they need no provider key. From the repo root:

```bash
sh e2e/run.sh
```

The script puts the stack on `docker-compose.e2e.yml` (nginx on `prod.conf` serving the built SPA, `app` and `queue` on the throwaway `docrag_e2e` database), rebuilds that database with `migrate:fresh` and the e2e seeder, runs Playwright in the `e2e` container and then restores the stack: a running dev stack returns to its dev configuration, a stopped one is stopped again (volumes kept). It never touches the `docrag` or `docrag_test` databases. Extra arguments go to Playwright (`sh e2e/run.sh -g "J1"`). Reports and traces of a failed run are in `e2e/playwright-report/` and `e2e/test-results/` (`npx playwright show-trace <trace.zip>`). The `e2e` CI job runs the same script. The e2e accounts are listed in `backend/database/seeders/E2eSeeder.php`.
