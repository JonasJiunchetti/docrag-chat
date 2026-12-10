# F011: End-to-end journeys

## Status
done

## Source
- Small feature: "tighten checks before more product work", owner decisions of 2026-12-07 recorded in [foundations §10.1](../../docs/foundations.md) ("E2E") and §0 rows 37 and 39.

## Objective
Catch the bugs no single-process test can see: the browser to nginx to php-fpm to Postgres to queue path, Sanctum cookies and CSRF, SSE streaming through nginx, the built SPA, and the JSON shapes the frontend expects. It does this by running the few journeys the product exists for in a real browser.

## Scope
- Included:
  - the `e2e/` Playwright project
  - the dev-only `e2e` service and the `docker-compose.e2e.yml` overlay
  - the `docrag_e2e` database
  - the e2e seeder
  - one entry script for local and CI
  - the `e2e` job in `ci.yml`
  - README lines
- Excluded:
  - visual regression
  - cross-browser runs (Chromium only)
  - load tests
  - real AI providers (F009 covers those)
  - user-management journeys, which Pest and Vitest cover

## Requirements
- FR-1: **`e2e/` project.**
  - `package.json` pins `@playwright/test` to an exact version equal to the image tag in the overlay (1.61.x).
  - `playwright.config.ts` sets base URL `http://web`, Chromium only, `retries: 0` locally and `1` in CI, and traces and screenshots on failure.
  - Tests use role and label locators only (the SPA already has accessible labels). No CSS or test-id selectors unless an element has no accessible name.
- FR-2: **`docker-compose.e2e.yml` overlay.**
  - `web` mounts `docker/nginx/prod.conf`.
  - `web` and `db` publish no host ports (`ports: !reset []`). The journeys reach `http://web` inside the compose network, so an e2e run never fights another stack for 8080 or 5432.
  - `app` and `queue` get `environment`:
    - `DB_DATABASE=docrag_e2e`
    - `AI_DRIVER=fake`
    - `SANCTUM_STATEFUL_DOMAINS=web`
    - `SESSION_SECURE_COOKIE=false`
  - The `e2e` service uses image `mcr.microsoft.com/playwright:v<same version>-noble`, mounts `./e2e:/e2e` with `working_dir: /e2e`, publishes no ports, and depends on `web` being healthy.
- FR-3: **`docrag_e2e` database.** Created by `docker/db/init/02-create-e2e-db.sql` on fresh volumes. The entry script also creates it if missing, for dev machines whose volume predates it.
- FR-4: **E2E seeder** (`Database\Seeders\E2eSeeder`).
  - Creates an active admin and an active employee with fixed, documented e2e credentials. Neither is forced to change their password.
  - It refuses to run, with a thrown error, unless the connection's database is `docrag_e2e`.
- FR-5: **Entry script** `e2e/run.sh` (POSIX sh, run from the repo root). In order:
  1. bring the stack up with the overlay and wait for health
  2. install dependencies and build the SPA inside `app` (`npm ci && npm run build` in `frontend/`)
  3. create `docrag_e2e` if missing
  4. `migrate:fresh --seed --seeder=E2eSeeder --force`, only after checking that the target database is `docrag_e2e`
  5. `docker compose ... run --rm e2e` to install packages and run Playwright
  6. **always**, on success or failure, leave the stack as it found it:
     - if `app` was running before step 1, restore the dev configuration with a plain `docker compose up -d`
     - otherwise run `docker compose -f docker-compose.yml -f docker-compose.e2e.yml down`, without `-v`
  - The script honours `COMPOSE_PROJECT_NAME`, so a worktree can run it next to another stack.
  7. exit with Playwright's exit code
- FR-6: **Journeys** (one spec file each):
  - J1 login:
    - a wrong password shows the error
    - the right one lands in the app
    - reloading the page keeps the session (cookie + `/api/me`)
    - logging out returns to the login page
  - J2 upload:
    - the admin uploads `e2e/fixtures/refund-policy.txt` (one short paragraph, "The refund window is 30 days.") and sees it reach **ready**, which proves the queue worker ran with the fake embedder
    - uploading the same file again shows the duplicate error
  - J3 cited answer:
    - the employee asks "What is the refund window?"
    - the answer appears while streaming and ends with a source citing `refund-policy.txt`
    - the conversation shows in the sidebar, and reopening it after a reload shows the same answer and source
  - J4 not found: a question sharing no words with the library shows the "not found" answer with no sources.
- FR-7: **CI job `e2e`** in `ci.yml`:
  - triggers: same as `php`
  - creates the root `.env` and `backend/.env` from their examples, with `key:generate` inside `app`, and `HOST_UID` / `HOST_GID` set to the runner's ids
  - runs `e2e/run.sh`
  - uploads the Playwright report and traces as an artifact when it fails

## Business Rules and Constraints
- E2E never touches the dev database (`docrag`) or the Pest database (`docrag_test`). The script and the seeder both check this.
- No real provider is called (FR-2 sets `AI_DRIVER=fake`, F009).
- Keep the suite to these journeys. A new journey needs a reason that Pest or Vitest can't cover it.
- Tests are independent. J3 and J4 seed their own document through the API in `beforeAll` (or use J2's fixture through a shared setup project), never through run order.

## Acceptance Criteria
- Given a running dev stack, when `sh e2e/run.sh` runs, then all journeys pass, and afterwards `docker compose ps` shows the dev configuration again (`web` on `dev.conf`, `app` on `docrag`).
- Given no stack running, when `sh e2e/run.sh` runs, then all journeys pass and the stack is down afterwards, with its database volume kept.
- Given a journey fails, then the script exits non-zero, the dev configuration is still restored, and the trace is in `e2e/test-results/`.
- Given the seeder is run against `docrag` or `docrag_test`, then it throws and creates nothing.
- Given the script finds the app pointing at a database other than `docrag_e2e`, then it stops before `migrate:fresh`.
- Given a PR that breaks the SSE stream through nginx (for example by buffering the response), when CI runs, then J3 fails.
- Given a PR, when CI runs, then the `e2e` job runs J1 to J4 and fails the PR if any fail.
- Given `e2e/package.json` and the overlay, then the Playwright npm version and the image tag are the same.

## Dependencies
- F009 (AI fake driver: J2 to J4 need it).
- F001 (login), F003/F004 (upload and processing), F006/F007 (chat and history).
- Foundations §10.1 "E2E", §6.2 (dev-only service rules), §7.1 (prod.conf).

## Technical Approach
- The overlay pattern (`docker compose -f docker-compose.yml -f docker-compose.e2e.yml ...`) is fixed by foundations. The script wraps it so nobody types the long command by hand.
- Compose `environment` values win over `backend/.env` because Laravel's dotenv does not overwrite variables that already exist.
- The fixture text is short on purpose. With the bag-of-words fake embedder (F009 FR-3), similarity drops with chunk length, so a one-paragraph chunk keeps J3 above `chat.retrieval_min_similarity` and J4 far below it.
- `e2e/node_modules/`, `e2e/test-results/` and `e2e/playwright-report/` go in `.gitignore`.

## Data and API Impact
- A new database, `docrag_e2e` (init SQL plus on-demand creation). It is reset on every run, by design and only for that database.
- No API change.

## Testing and Verification
- `sh e2e/run.sh` locally, with its output shown, plus `docker compose ps` afterwards showing the dev configuration restored.
- Prove the gate works: temporarily break something J3 depends on (for example, remove `X-Accel-Buffering: no` or rename a JSON field) and show J3 failing. Do not commit that change.
- Pest covers the seeder guard (FR-4).
- Checks: Pint, PHPStan, Pest (CLAUDE.md). Plus the `e2e` CI job green on the PR.

## Risks and Open Questions
- **Pest during e2e:** while the overlay is up, the `app` container has `DB_DATABASE=docrag_e2e`, and `phpunit.xml`'s `<env>` does not override an existing variable. Running Pest then would refresh `docrag_e2e`, not `docrag_test`. That's harmless but confusing. FR-5 step 6 restores the dev configuration to keep this window short.
- **CI time:** building the image and running the stack adds several minutes per PR. Cache the image layers with the GitHub Actions cache if it grows past ~10 minutes.
- **Flakiness:** polling for "ready" must wait on the visible status with Playwright's auto-waiting, never on fixed sleeps.

## Implementation notes

- **Versions.** `@playwright/test` `1.61.1` (exact, `e2e/package.json` and `e2e/package-lock.json`) and `mcr.microsoft.com/playwright:v1.61.1-noble` (`docker-compose.e2e.yml`); 1.61.1 is the latest 1.61.x on npm and the tag exists on MCR. Update both together.
- **Run it.** `sh e2e/run.sh [playwright args]` from the repo root. It honours `COMPOSE_PROJECT_NAME`, and an existing `COMPOSE_FILE` for the dev configuration it restores (the overlay run itself always uses `-f docker-compose.yml -f docker-compose.e2e.yml`). Without `COMPOSE_FILE` the restore uses `docker-compose.yml`.
- **Order in `run.sh`** differs slightly from the FR-5 list, for two reasons found while running it:
  - The database is started and `docrag_e2e` created first, then `app` and `web`, the SPA is built, the target database is checked, `migrate:fresh` runs, and the `queue` worker starts last. The worker exits at startup when `docrag_e2e` or its `jobs` table is missing, which made `up --wait` fail when everything started at once.
  - The restore uses `docker compose up -d --wait` instead of a plain `up -d`, so the script only returns once the dev stack is healthy again.
- **`web` also mounts `./frontend/dist`** (read-only) in the overlay. `prod.conf` serves `/var/www/frontend/dist`, and the stock `web` service has no source mount. `run.sh` creates the folder first so Docker does not create it as root.
- **`e2e` service** runs as `HOST_UID:HOST_GID` with `HOME=/tmp`, so `e2e/node_modules`, `test-results` and `playwright-report` stay deletable on the host. `CI` is passed through (it turns `retries` to 1 and `forbidOnly` on).
- **Seeder guard** reads `database.connections.<default>.database` from config rather than asking the connection, so the Pest tests can change the name without reconnecting and no query leaves a repository. The seeder is `Database\Seeders\E2eSeeder`; its accounts are `e2e-admin@example.test` / `e2e-admin-password` and `e2e-employee@example.test` / `e2e-employee-password` (mirrored in `e2e/support/accounts.ts`).
- **Tests** run with one worker, one after another. J2 empties the library in `beforeAll`; J3 and J4 each put `refund-policy.txt` in the library through the API in their own `beforeAll` (a duplicate is accepted) and wait for it to be `ready` by polling `/api/documents`.
- **Gate proof, what it can and cannot see.** With the fake generator the whole answer is produced in milliseconds, and the UI's final state comes from the `done` event, which carries the full answer. So the UI alone looks the same whether the `delta` events are right or not, and nginx buffering only delays a complete, correct response. J3 therefore also reads the `POST /api/conversations/{id}/messages` response that came through nginx: content type `text/event-stream`, more than one `delta` event carrying `text`, and a `done` event. Renaming the `text` field of the `delta` event (`'text'` to `'txt'` in `MessageController::events`) fails J3 and the run exits 1 with the trace in `e2e/test-results/`. Buffering as such (a delay, not a change of content) is not detectable with the instant fake; that part of the acceptance criterion is met for broken framing, content type and fields, not for pure buffering latency.
- **`npm ci` in `frontend/`** (FR-5 step 2) reinstalls `frontend/node_modules` in the dev `app` container every run.
