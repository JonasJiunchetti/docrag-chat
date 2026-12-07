---
status: approved            # draft | approved   (refers to the core: Part A + Part C)
mode: greenfield           # greenfield | adopted
last_updated: 2026-12-07
---

# Foundations: docrag-chat

> The project's engineering principles.
> - **Core** (Part A + Part C) is decided **before the PRD**: language, framework, repo tree, Docker, network and conventions. It does not depend on the product.
> - **Capabilities** (Part B) are decided **after the PRD, one milestone at a time**, with `/plan-foundations --capabilities <milestone>`.
>
> `/plan-prd`, `/plan-dev` and `/implement` read this file and must not contradict it. Only `/plan-foundations` writes it.
>
> Status tags used below:
> - **[LOCKED]**: decided or approved by the owner. Immutable. Changing it requires the owner to say so explicitly.
> - **[PROPOSED]**: suggested by Claude, not yet approved.
> - **[OPEN]**: unresolved. Commands must ask, never assume.
> - **[OBSERVED]**: found in an existing codebase (adopt mode). It becomes [LOCKED] once the owner confirms it.

## 0. Locked decisions (summary)

One line per locked decision. This is the first thing every command reads.

| # | Decision | Value | Part |
|---|----------|-------|------|
| 1 | Context | Personal project | A |
| 2 | System type | React SPA + JSON API, same origin | A |
| 3 | Language (backend) | PHP 8.4 | A |
| 4 | Framework (backend) | Laravel 12 (owner kept it knowing security support ends 2027-02-24; see §12 #1) | A |
| 5 | Frontend | React 19.2 + TypeScript + Vite 8.x | A |
| 6 | Frontend runtime | Node 24 LTS, inside the container only | A |
| 7 | Repo layout | Side by side: `backend/` + `frontend/`, infra in `docker/` | A |
| 8 | Dockerfile | **One** multi-stage Dockerfile (PHP + Node) at `docker/app/Dockerfile`, base `php:8.4-fpm-trixie` | A |
| 9 | App service | **One** compose service `app` serves both PHP and Node tooling | A |
| 10 | Dev processes | Compose does not run `npm run dev` or `artisan serve`. php-fpm is the only process the container starts; the engineer runs `npm run dev` by hand in dev; prod uses `npm run build` | A |
| 11 | Entry point | Nginx; dev: `/` → Vite dev server (with HMR), `/api` + `/up` → php-fpm; prod: `/` → built `frontend/dist` | A |
| 12 | Database | PostgreSQL 18 | A |
| 13 | Volumes | The db data volume is the only named volume; everything else is a bind mount; no cache volumes | A |
| 14 | Wrapper | None. Commands go through `docker compose exec app …` | A |
| 15 | Host ports | `127.0.0.1:8080` → nginx, `127.0.0.1:5432` → db | A |
| 16 | Origin / CORS | Same origin, no CORS | A |
| 17 | Local URL / TLS | `http://localhost:8080`, no local TLS | A |
| 18 | PHP tooling | Pint, Larastan 3 (PHPStan level 6), Pest 4; mutation testing with `pest --mutate` (pcov) on the core domain classes | C |
| 19 | JS tooling | ESLint 10 (flat config, typescript-eslint, react-hooks), Prettier 3, `tsc --noEmit`, Vitest + React Testing Library | C |
| 20 | Commits / branches | No enforced convention; owner's choice per moment | C |
| 21 | CI | GitHub Actions. `ci.yml` on every PR: required jobs `php`, `mutation` and `e2e` on `main` (branch protection). `smoke.yml` weekly + by hand, never on PRs | C |
| 22 | Non-goal | No Kubernetes | C |
| 23 | Backend skeleton | Plain `laravel/laravel` 12, API routing enabled by hand (no `install:api` / Sanctum) | A |
| 24 | Dockerfile stages | `base` → `dev` / `frontend-build` → `prod` | A |
| 25 | Nginx configs | `docker/nginx/dev.conf` + `prod.conf`; new routes go in both | A |
| 26 | Env files | Root `.env` (compose), `backend/.env`, `frontend/.env` (`VITE_*` only); `.env.example` for each is committed | C |
| 27 | Test database | `docrag_test`, created by `docker/db/init/` | C |
| 28 | Auth (M1) | `laravel/sanctum ^4`, stateful SPA cookie mode, no API tokens; CSRF cookie at `/api/sanctum/csrf-cookie` | B |
| 29 | Roles (M1) | Built-in gates/policies + `users.role` (`admin` \| `employee`); admin-created accounts, no mail in M1 | B |
| 30 | File storage (M2) | Laravel `local` disk (`backend/storage/app/private`), files served only through authenticated `/api` routes; 20 MB upload limit (app), 35M server limits (php ini, nginx) | B |
| 31 | Text extraction (M2) | PDF with a text layer via `pdftotext` (poppler-utils) + `spatie/pdf-to-text`; DOCX; TXT/Markdown. No OCR: scanned PDFs end as `failed` | B |
| 32 | Queue (M2) | `database` driver; new compose service `queue` running `php artisan queue:work` | B |
| 33 | Vector store (M2) | pgvector inside the existing Postgres; db image becomes `pgvector/pgvector:0.8.2-pg18-trixie` (core change, §13) | A/B |
| 34 | Embeddings (M2) | Google `gemini-embedding-001` (Gemini API, free tier) | B |
| 35 | Answer generation (M3) | Groq `openai/gpt-oss-120b` via `laravel/ai` (free tier; tokens/min is the binding limit) | B |
| 36 | Streaming (M3) | SSE with Laravel `eventStream()`; `X-Accel-Buffering: no`, no nginx change | B |
| 37 | E2E tests | Playwright (`@playwright/test`), in a dev-only compose service `e2e` from the official `mcr.microsoft.com/playwright` image, pinned to the same version as the npm package; tests in root `e2e/`; runs against the built SPA through nginx | C |
| 38 | AI fake driver | `AI_DRIVER=fake` binds deterministic fakes (in `backend/app/`) for `Embedder` and `AnswerGenerator`; the app refuses to boot with it when `APP_ENV=production` | C |
| 39 | E2E database | `docrag_e2e`, created by `docker/db/init/`; the e2e run resets only this database | C |
| 40 | Real-provider smoke | `php artisan ai:smoke`, not a Pest test; by hand and weekly in `.github/workflows/smoke.yml` with repo secrets `GEMINI_API_KEY` / `GROQ_API_KEY` | C |

---

# PART A: Core (mandatory, decided before the PRD)

## 1. Overview and system shape

- **Project:** docrag-chat
- **Context:** personal [LOCKED]
- **System type:** SPA + API. A React SPA in the browser talks to a Laravel JSON API on the same origin [LOCKED]
- **Clients that talk to the system:** browser (the SPA) [LOCKED]
- **Environments:** local, production [LOCKED]. No staging until a deploy target exists.
- **Target deploy:** undecided [OPEN] (§12 #2). Kubernetes is excluded (§11).

## 2. Language and runtime

| Item | Value | Status |
|------|-------|--------|
| Language | PHP (backend), TypeScript (frontend) | [LOCKED] |
| Language version | PHP 8.4; TypeScript strict mode, version pinned at F000 to current stable | [LOCKED] |
| Required extensions / system libs | PHP: `pdo_pgsql`, `intl`, `zip`, `bcmath`, `opcache`; dev only: `pcov`. System: `libpq-dev`, `libicu-dev`, `libzip-dev`, `git`, `unzip`, `libfcgi-bin` (fpm healthcheck) | [LOCKED] |
| Package manager(s) | Composer 2 (binary copied from `composer:2`), npm (bundled with Node) | [LOCKED] |
| Runtime for frontend build (if any) | Node 24 LTS (binaries copied from `node:24-trixie-slim`), inside the `app` image only | [LOCKED] |

## 3. Framework

| Item | Value | Status |
|------|-------|--------|
| Framework | Laravel (backend), React (frontend) | [LOCKED] |
| Version | Laravel `^12`; React `^19.2`; Vite `^8` | [LOCKED] |
| Starter kit / skeleton | Backend: plain `laravel/laravel` 12 skeleton with API routing turned on by hand in `bootstrap/app.php` (not `install:api`, because that installs Sanctum, and auth is a capability). Frontend: Vite `react-ts` template | [LOCKED] |
| Architecture style | Framework default (Laravel conventions; feature folders under `frontend/src/`) | [LOCKED] |
| Frontend approach | React SPA, client-rendered, built by Vite and served by nginx | [LOCKED] |

## 4. Repository structure

**Layout type:** backend + frontend side by side [LOCKED]

```text
docrag-chat/
├── backend/                 # Laravel 12 app (composer.json)
│   ├── app/
│   ├── bootstrap/
│   ├── config/
│   ├── database/
│   ├── public/              # php-fpm document root (index.php)
│   ├── routes/
│   │   ├── api.php
│   │   └── web.php          # /up health route (framework default)
│   ├── tests/               # Pest: Feature/, Unit/
│   ├── phpstan.neon
│   ├── pint.json
│   └── .env.example
├── frontend/                # React 19.2 + TS + Vite (package.json)
│   ├── src/
│   ├── tests/               # Vitest + RTL (co-located *.test.tsx also allowed)
│   ├── public/
│   ├── index.html
│   ├── vite.config.ts
│   ├── eslint.config.js
│   ├── tsconfig.json
│   └── .env.example
├── docker/
│   ├── app/Dockerfile       # the single PHP + Node Dockerfile
│   ├── app/php/             # php.ini / fpm pool overrides
│   ├── nginx/
│   │   ├── dev.conf         # / → Vite dev server, /api → fpm
│   │   └── prod.conf        # / → frontend/dist, /api → fpm
│   └── db/init/             # Postgres init SQL (creates the test and e2e dbs)
├── e2e/                     # Playwright tests (own package.json, run in the `e2e` service)
├── .github/workflows/       # ci.yml (every PR), smoke.yml (weekly + manual)
├── docs/                    # foundations.md (this file)
├── specs/                   # product.md, roadmap, briefs, feature specs
├── docker-compose.yml
├── docker-compose.e2e.yml   # overlay for e2e runs (dev only)
├── .env.example             # compose-level vars (HOST_UID/GID, POSTGRES_*)
├── .gitignore
├── CLAUDE.md
└── README.md
```

**Rules**
- Where application code lives: backend code in `backend/`, SPA code in `frontend/src/`. Neither app imports files from the other; they talk only over HTTP under `/api`. [LOCKED]
- Where infra files live (Dockerfile, compose, nginx): `docker/<service>/`. `docker-compose.yml` is at the repo root. [LOCKED]
- Where docs live: `docs/` for foundations, `specs/` for product and feature specs. [LOCKED]
- Where tests live: `backend/tests/` (Pest), `frontend/tests/` or co-located `*.test.ts(x)` (Vitest), and `e2e/` (Playwright). [LOCKED]
- Naming conventions: PHP follows PSR-4 and Laravel defaults. TS uses PascalCase for component files (`ChatPanel.tsx`) and camelCase for hooks and utilities (`useChat.ts`). [LOCKED]
- Files that must never be committed: `.env`, `backend/.env`, `frontend/.env*` (except `.env.example`), `backend/vendor/`, `frontend/node_modules/`, `frontend/dist/`, `backend/storage/*` runtime files, IDE folders. [LOCKED]

## 5. Dockerfile

### 5.1 Skeleton

| Item | Value | Status |
|------|-------|--------|
| Number of Dockerfiles / location | One: `docker/app/Dockerfile`. It holds both PHP and Node. Nginx and Postgres use official images with no custom Dockerfile. | [LOCKED] |
| Base image (with tag) | `php:8.4-fpm-trixie`. Node 24 copied from `node:24-trixie-slim`, Composer from `composer:2`. F000 pins exact patch tags. | [LOCKED] |
| Multi-stage? Stages | `base` (PHP extensions, Node, Composer, non-root user) → `dev` (pcov, dev ini) / `frontend-build` (`npm ci && npm run build`) → `prod` (`composer install --no-dev`, opcache prod ini, backend code copied in) | [LOCKED] |
| Targets | `dev` (used by compose locally), `prod` | [LOCKED] |
| System packages / extensions installed | See §2 | [LOCKED] |
| Dependency install strategy | dev: `composer install` / `npm install` run by the engineer via `docker compose exec app`, landing in the bind mount. prod: `composer install --no-dev --optimize-autoloader` and `npm ci && npm run build` at build time | [LOCKED] |
| Process manager / entrypoint | `php-fpm` in the foreground is the only process the container starts. No supervisor; no `npm run dev` or `artisan serve` in the CMD. | [LOCKED] |
| Healthcheck | fpm ping through `cgi-fcgi` (`ping.path = /ping` in the pool config) | [LOCKED] |

### 5.2 Rules

- Run as a non-root user built from the `HOST_UID` / `HOST_GID` build args (`id -u` / `id -g`), so files created in bind mounts belong to the host user. [LOCKED]
- Pin package-manager versions where practical. Prefer official or well-maintained base images. [LOCKED]
- No cache volumes. Composer and npm caches stay in the container user's home directory (they don't survive a container rebuild) and never inside the repository. [LOCKED]
- Set `git safe.directory` narrowly, to `/var/www` only, when needed. [LOCKED]
- Never bake secrets into images. Use build secrets or runtime env. [LOCKED]
- There is only one application Dockerfile. A capability that needs extra extensions or packages adds them to the stage of `docker/app/Dockerfile` that needs them and records this in its Part B "Impacts: Dockerfile" row. A capability that needs a different runtime (not PHP or Node) is a change request to the core. [LOCKED]

## 6. docker-compose

**Files:** `docker-compose.yml` (local dev) and `docker-compose.e2e.yml` (dev-only overlay for e2e runs, §10.1). A production compose file depends on the deploy target [OPEN] (§12 #3).

### 6.1 Skeleton (only what F000 needs to boot)

| Service | Image / build | Purpose | Ports (host:container) | Depends on | Volumes | Status |
|---------|---------------|---------|------------------------|------------|---------|--------|
| app | build `docker/app/Dockerfile`, target `dev`, args `HOST_UID`/`HOST_GID` | php-fpm (`:9000`); the engineer also runs Composer, Artisan, npm and the Vite dev server (`:5173`, not published) here | none | db (healthy) | bind `.:/var/www` | [LOCKED] |
| web | `nginx:1.30-alpine` (current stable line; F000 confirms the exact tag) | Entry point, routing per §7.1 | `127.0.0.1:8080:80` | app (healthy) | bind `./docker/nginx/dev.conf:/etc/nginx/conf.d/default.conf:ro` | [LOCKED] |
| db | `pgvector/pgvector:0.8.2-pg18-trixie` (official Postgres 18 + pgvector; was `postgres:18`, changed for M2, §13) | Primary database and vector store | `127.0.0.1:5432:5432` | none | named `db-data:/var/lib/postgresql`; bind `./docker/db/init:/docker-entrypoint-initdb.d:ro` | [LOCKED] |

### 6.2 Rules for adding a service

Capabilities add services by following these rules. They record the service in their Part B block and do **not** edit the skeleton table.

- Service naming: short lowercase role name (`queue`, `cache`, `search`), never a product name. [LOCKED]
- Which network(s) a new service joins: the compose default network. [LOCKED]
- Development ports are published on `127.0.0.1` only, never `0.0.0.0`. Only publish a port when a host tool needs it; HTTP traffic goes through `web`. [LOCKED]
- Every service that others depend on has a healthcheck; `depends_on` uses `condition: service_healthy`. [LOCKED]
- Named volumes are only for database or persistent-store data. Source code and config use bind mounts. No cache volumes. [LOCKED]
- Env var strategy: compose reads the root `.env` for interpolation (`HOST_UID`, `HOST_GID`, `POSTGRES_*`). Laravel reads `backend/.env`; Vite reads `frontend/.env` (`VITE_*` only, never secrets). Each one has a committed `.env.example` with placeholders; the real `.env` files are gitignored. [LOCKED]
- Dev-only vs prod-only services: dev-only services are allowed only in `docker-compose.yml` and must be marked in their Part B block. Prod services wait for §12 #3. [LOCKED]

### 6.3 Single entry point

- Wrapper: **none** [LOCKED]. The engineer works directly with compose:
  - `docker compose up -d` / `docker compose down`
  - `docker compose exec app bash`
  - `docker compose exec app composer …` / `… php artisan …` (from `backend/`)
  - `docker compose exec app npm …` (from `frontend/`), including `npm run dev`
- Documentation (README) lists these commands. Destructive actions (`down -v`, `migrate:fresh`) are never chained into another documented command.

## 7. Network architecture

### 7.1 Skeleton

- **Compose networks:** the single default network. [LOCKED]
- **Entry point:** Nginx (`web`). [LOCKED]
- **Public routes:** [LOCKED]
  - `/api/*` → php-fpm `app:9000`, `SCRIPT_FILENAME=/var/www/backend/public/index.php`
  - `/up` → php-fpm (Laravel's default health route)
  - `/` and everything else:
    - **dev** (`docker/nginx/dev.conf`): proxied to the Vite dev server at `app:5173`, with the WebSocket upgrade headers needed for HMR. Returns 502 until `npm run dev` is running; `/api` and `/up` keep working.
    - **prod** (`docker/nginx/prod.conf`): static files from `frontend/dist` with `try_files $uri /index.html` (SPA fallback).
- **Ports exposed to host:** `127.0.0.1:8080` (web) and `127.0.0.1:5432` (db). Vite's `5173` and fpm's `9000` are not published. [LOCKED]
- **Service-to-service communication:** web → `app:9000` (FastCGI), web → `app:5173` (HTTP + WS, dev only), app → `db:5432` (Postgres). [LOCKED]
- **TLS / domains (local and prod):** local `http://localhost:8080`, no TLS [LOCKED]. Production domain and TLS [OPEN] (§12 #4).
- **CORS / cookie / session domain rules:** the SPA and API share one origin, so there is **no CORS configuration**. Cookies are first-party (`SameSite=Lax`, host-only, no `Domain` attribute). Which auth library to use is a Part B capability. [LOCKED]
- **Vite behind nginx (dev):** `server.host: '0.0.0.0'`, `server.port: 5173`, `server.strictPort: true`, `server.hmr.clientPort: 8080`. Vite does not proxy `/api`; nginx routes it. [LOCKED]

```text
browser ──http://localhost:8080──▶ web (nginx)
                                     ├─ /api/*, /up ──FastCGI──▶ app:9000 (php-fpm, Laravel) ──▶ db:5432 (Postgres 18)
                                     └─ /*  dev:  ──HTTP+WS──▶ app:5173 (Vite dev server, started by hand)
                                            prod: ──static──▶ frontend/dist
```

### 7.2 Rules for adding a route or port

- New public routes go through the entry point; services are never exposed directly. [LOCKED]
- Backend routes live under `/api` (plus framework system routes like `/up`). Anything else belongs to the SPA. [LOCKED]
- WebSocket or other long-lived connections: same origin through a path on nginx (e.g. `/ws`), never a separate host port. [LOCKED]
- A capability that adds a route or port records it in its Part B "Impacts: network" row and adds it to **both** `dev.conf` and `prod.conf`. [LOCKED]

## 8. Core dependencies

Only the dependencies that shape the architecture. Not a full lockfile. Capability libraries go in Part B.

| Dependency | Version | Role | Status |
|------------|---------|------|--------|
| PHP | 8.4 | Backend runtime | [LOCKED] |
| laravel/framework | ^12 | Backend framework | [LOCKED] |
| PostgreSQL | 18 | Database | [LOCKED] |
| pgvector | 0.8.2 (bundled in the db image) | Vector similarity search | [LOCKED] |
| Nginx | 1.30 (stable line) | Entry point | [LOCKED] |
| Node.js | 24 LTS | Frontend tooling runtime | [LOCKED] |
| react / react-dom | ^19.2 | SPA | [LOCKED] |
| vite + @vitejs/plugin-react | ^8 | Dev server and bundler | [LOCKED] |
| typescript | current stable, pinned at F000 | Type system (strict) | [LOCKED] |

---

# PART B: Capabilities (decided per milestone, after the PRD)

Filled by `/plan-foundations --capabilities <milestone>`. **An empty Part B when the core is approved is normal.**

Each capability is one block and follows the rules in §5.2, §6.2 and §7.2. If the owner named a library, it is **[LOCKED]**. If not, Claude proposes a default plus alternatives.

Common capabilities: admin panel, realtime / live chat, auth, queue and jobs, cache, search, file storage, mail, payments, observability and logging, scheduler, API docs, mobile client, AI / LLM / vector store, i18n.

### Capability: Authentication (SPA session)

| Item | Value |
|------|-------|
| Needed by | M1 Team access ("nothing is reachable without login") |
| Library / service | `laravel/sanctum`, stateful SPA (cookie) mode only. API tokens are not used. [LOCKED] |
| Version | `^4` (4.3.x supports Laravel 12 and PHP 8.4; exact version resolved by Composer at install) [LOCKED] |
| Why this one | Owner's choice. First-party; its stateful middleware gives session cookies plus CSRF protection for a same-origin SPA, which matches §7.1 exactly |
| Alternatives considered | Sanctum + Fortify (ready-made login, reset and 2FA endpoints; more than M1 needs, and registration would have to be disabled); plain session guard without a package (re-implements what Sanctum's stateful middleware does) |
| Status | [LOCKED] |
| Impacts: Dockerfile | None |
| Impacts: compose | None |
| Impacts: network | None. Sanctum's CSRF cookie route moves under `/api` (`sanctum.prefix = api/sanctum`, so `GET /api/sanctum/csrf-cookie`), and the login, logout and current-user endpoints live under `/api`. The existing `/api/` location in `dev.conf` and `prod.conf` covers all of them, so nginx needs no new route. [LOCKED] |
| Impacts: repo tree | `backend/config/sanctum.php` (published). Installed with `composer require laravel/sanctum` plus config publish, **not** `php artisan install:api` (§0 row 23; `routes/api.php` already exists). The `personal_access_tokens` migration is not published because tokens are unused. [LOCKED] |
| Config / env vars | `backend/.env`: `SANCTUM_STATEFUL_DOMAINS=localhost:8080` (prod: the production host, §12 #4); `SESSION_DRIVER=database` (already set); `SESSION_DOMAIN=null` (host-only cookie, §7.1); `SESSION_SAME_SITE=lax`; `SESSION_SECURE_COOKIE=false` locally, `true` in prod. `bootstrap/app.php` enables `$middleware->statefulApi()`. [LOCKED] |
| Constraints | Same origin only (§7.1); no CORS. The SPA calls `/api/sanctum/csrf-cookie` before login and sends `X-XSRF-TOKEN` on state-changing requests (automatic with axios; with `fetch` the SPA reads the `XSRF-TOKEN` cookie itself). No public registration endpoint. Login is rate-limited with Laravel's built-in rate limiter. Every `/api` route except login and the CSRF cookie requires `auth:sanctum`. [LOCKED] |

### Capability: Authorization (roles)

| Item | Value |
|------|-------|
| Needed by | M1 Team access (admins and employees; "admins manage users") |
| Library / service | None. Laravel's built-in gates and policies, plus a `role` column on `users` (`admin` \| `employee`) [LOCKED] |
| Version | Ships with `laravel/framework ^12` |
| Why this one | Owner's choice. Two fixed roles don't justify a permissions library |
| Alternatives considered | `spatie/laravel-permission` (roles and permissions tables; revisit if the PRD's open question on per-document permissions is answered "yes") |
| Status | [LOCKED] |
| Impacts: Dockerfile | None |
| Impacts: compose | None |
| Impacts: network | None |
| Impacts: repo tree | None beyond Laravel defaults (`app/Policies/`, a migration for `users.role`) |
| Config / env vars | None |
| Constraints | Accounts are created only by admins, who set a temporary password the user changes after first login. Admins reset forgotten passwords. **No mail capability in M1** (owner's choice). The first admin is bootstrapped from the CLI (`docker compose exec app …`), never through a public endpoint. Roles are enforced on the backend; the SPA only hides UI. [LOCKED] |

### Capability: File storage (uploaded documents)

| Item | Value |
|------|-------|
| Needed by | M2 Document library ("An admin uploads internal documents … and can remove them") |
| Library / service | Laravel filesystem, `local` disk (root `backend/storage/app/private`) [LOCKED] |
| Version | Ships with `laravel/framework ^12` |
| Why this one | Owner's choice. No new service, not web-reachable, and it fits the on-premise M4 |
| Alternatives considered | S3-compatible storage (MinIO service); revisit once the deploy target is known (§12 #2) |
| Status | [LOCKED] |
| Impacts: Dockerfile | `docker/app/php/` ini (`dev.ini` and `prod.ini`): `upload_max_filesize` and `post_max_size` set to the server limit [LOCKED: 35M] |
| Impacts: compose | None (files sit in the existing `.:/var/www` bind mount; already gitignored via `backend/storage/*`) |
| Impacts: network | `client_max_body_size` set to the same server limit in **both** `dev.conf` and `prod.conf` (inside the `/api/` location). No new route [LOCKED: 35m] |
| Impacts: repo tree | None beyond Laravel defaults |
| Config / env vars | None new (`FILESYSTEM_DISK=local`, the default) |
| Constraints | Never use the `public` disk or `storage:link` for documents. Files are stored under a generated name (never the client filename); the original name lives in the database. Downloads, if any, go through an `auth:sanctum` route. Deleting a document removes its file, its extracted text and its embeddings in one operation. Upload validation checks extension **and** MIME type against the allowed formats. The app upload limit (Laravel `max:20480`, 20 MB) is what users see; the server limits (php ini and nginx, all equal) sit above it so an oversize file within the server limit gets a JSON `422`, not a `413`. [LOCKED] |

### Capability: Document text extraction

| Item | Value |
|------|-------|
| Needed by | M2 Document library ("sees each listed as ready or failed"; PRD risk: "report 'failed' clearly instead of indexing them silently") |
| Library / service | PDF: `pdftotext` from `poppler-utils`, called through `spatie/pdf-to-text` [LOCKED]. DOCX: `phpoffice/phpword` [LOCKED]. TXT / Markdown: read as UTF-8, no library [LOCKED] |
| Version | `spatie/pdf-to-text` `^1.54` (Composer resolves the newest compatible version); `phpoffice/phpword` `^1.4` (1.4.0 lists PHP 8.4 support); `poppler-utils` from Debian trixie apt |
| Why this one | Owner's choice for PDF. Poppler handles real-world layouts better than pure-PHP parsers, and an empty result is a clear signal for "no text layer" |
| Alternatives considered | `smalot/pdfparser` (pure PHP, limited maintenance); OCR with Tesseract (rejected for M2: scanned PDFs are out of scope) |
| Status | [LOCKED] |
| Impacts: Dockerfile | Add `poppler-utils` to the `base` stage apt install (needed in dev and prod) |
| Impacts: compose | None |
| Impacts: network | None |
| Impacts: repo tree | None beyond Laravel defaults (e.g. extractor classes under `backend/app/`) |
| Config / env vars | None |
| Constraints | Accepted formats in M2: PDF with a text layer, DOCX, TXT, Markdown. Extraction runs in a queued job, never in the upload request. A file whose extracted text is empty or whitespace (e.g. a scanned PDF) is marked `failed` with a readable reason; nothing is indexed for it. [LOCKED] |

### Capability: Queue and background jobs

| Item | Value |
|------|-------|
| Needed by | M2 Document library (extraction and embedding run after upload, then set ready or failed) |
| Library / service | Laravel queues, `database` driver [LOCKED] |
| Version | Ships with `laravel/framework ^12` |
| Why this one | Owner's choice. The `jobs` and `failed_jobs` tables live in the existing Postgres; there's no new store to run |
| Alternatives considered | Redis (+ Horizon later); unnecessary at admin-upload volume |
| Status | [LOCKED] |
| Impacts: Dockerfile | None (same `dev` / `prod` targets) |
| Impacts: compose | New service **`queue`**: build as `app` (target `dev`, same args), bind `.:/var/www`, `working_dir: /var/www/backend`, command `php artisan queue:work --tries=3 --backoff=30,120`, `depends_on: db (service_healthy)`. No ports, no healthcheck (nothing depends on it). It is a worker service, not a dev server, so §0 row 10 still holds for `app`. After backend code changes, restart it with `docker compose restart queue` [LOCKED] |
| Impacts: network | None |
| Impacts: repo tree | Queue migrations (`jobs`, `job_batches`, `failed_jobs`) if the skeleton doesn't already have them |
| Config / env vars | `backend/.env`: `QUEUE_CONNECTION=database` |
| Constraints | Jobs are idempotent (a retry must not duplicate chunks or embeddings). When the final attempt fails, the document is marked `failed`; it is never left in a processing state. Tests use the `sync` driver or `Queue::fake()`. [LOCKED] |

### Capability: Vector store

| Item | Value |
|------|-------|
| Needed by | M2 Document library (owner decision: "ready" means the document is chunked and embedded, so it is searchable by M3) |
| Library / service | pgvector extension in the existing Postgres 18 [LOCKED]. PHP side: Laravel 12's built-in vector column and query helpers (`whereVectorSimilarTo`, available from 12.47) [LOCKED]; fall back to `pgvector/pgvector` (the PHP package) only if those helpers fall short |
| Version | pgvector 0.8.2 (`pgvector/pgvector:0.8.2-pg18-trixie`); `laravel/framework` updated within `^12` to ≥ 12.47 |
| Why this one | Owner's choice. One database for metadata and vectors, so deleting a document removes everything in one transaction. No new service |
| Alternatives considered | Qdrant as a separate `vector` service (two stores to keep in sync) |
| Status | [LOCKED] |
| Impacts: Dockerfile | None |
| Impacts: compose | **Core change** (owner-approved, §13): `db` image `postgres:18` → `pgvector/pgvector:0.8.2-pg18-trixie`. Same volume, port, init scripts and healthcheck |
| Impacts: network | None |
| Impacts: repo tree | A migration that runs `CREATE EXTENSION IF NOT EXISTS vector` (it runs on `docrag_test` too, through the normal migrations) |
| Config / env vars | None |
| Constraints | Column type `vector(768)` to match the embedding dimension below. HNSW index with cosine distance (`vector_cosine_ops`); `vector` HNSW indexes are limited to 2,000 dimensions, which is why the full 3,072-dimension output is not used. Changing the dimension or model means re-embedding every document. [LOCKED] |

### Capability: Embeddings (AI provider)

| Item | Value |
|------|-------|
| Needed by | M2 Document library (owner decision: embedding is part of "ready") |
| Library / service | Google `gemini-embedding-001` through the Gemini API, free tier [LOCKED]. PHP client: `laravel/ai` (official Laravel AI SDK, supports Gemini embeddings, works on Laravel 12) [LOCKED] |
| Version | `laravel/ai` `^1` (Composer resolves; it requires Illuminate `^12 \|\| ^13`). Model id `gemini-embedding-001`, `output_dimensionality = 768` [LOCKED; Google recommends 768, 1536 or 3072] |
| Why this one | Owner's choice: free, multilingual (PT and EN), and `laravel/ai` already supports it |
| Alternatives considered | OpenAI `text-embedding-3-small`; Voyage AI; local Ollama (deferred to M4) |
| Status | [LOCKED] |
| Impacts: Dockerfile | None |
| Impacts: compose | None |
| Impacts: network | Outbound HTTPS from `app` and `queue` to `generativelanguage.googleapis.com`. No inbound route |
| Impacts: repo tree | `backend/config/ai.php` (published by `laravel/ai`) |
| Config / env vars | `backend/.env`: `GEMINI_API_KEY=` (secret, never committed; placeholder in `backend/.env.example`) |
| Constraints | **Document content leaves the infrastructure** (owner decision; this answers the PRD's first open question for M1–M3). **Free-tier ("unpaid services") terms may let Google use submitted content to improve its products. Use only non-confidential documents until a paid tier or M4.** Free-tier rate limits are low (about 100 requests/min and 1,000 requests/day; check the current limits). The embedding job must send chunks in batches, retry on HTTP 429 with backoff, and mark the document `failed` only after retries run out. Chunking is app code (no library). Chunk size and overlap are decided in `/plan-dev`. Every external call is faked in tests; tests never hit the API. The provider must sit behind one interface so M4 can swap in a local model. [LOCKED] |

### Capability: Answer generation (LLM)

| Item | Value |
|------|-------|
| Needed by | M3 Conversational answers with citations ("gets structured answers in their own language citing source passages (or 'not found')") |
| Library / service | Groq API, model `openai/gpt-oss-120b`, through the existing `laravel/ai` `groq` provider (`Laravel\Ai\Providers\GroqProvider`, text generation and streaming) [LOCKED]. `openai/gpt-oss-20b` is the lighter alternative, chosen by config, not code [LOCKED] |
| Version | `laravel/ai` `^1` (installed v1.4.2; no new package). Model ids live in `backend/config/` (e.g. `chat.answer_model`), not in code [LOCKED] |
| Why this one | Owner's choice. The key already exists; the free tier is far roomier than Gemini Flash's (about 20 requests/day); open-weight models are a path to M4 |
| Alternatives considered | Gemini Flash-Lite or Flash, free tier (same provider as embeddings; very low daily quota for Flash); Gemini Flash, paid; Claude via `laravel/ai` (paid) |
| Status | [LOCKED] |
| Impacts: Dockerfile | None |
| Impacts: compose | None |
| Impacts: network | Outbound HTTPS from `app` to `api.groq.com`. No inbound route. Question embeddings still go to `generativelanguage.googleapis.com` (Gemini, 768 dimensions, unchanged) |
| Impacts: repo tree | None beyond Laravel defaults (`groq` entry already in `backend/config/ai.php`) |
| Config / env vars | `backend/.env`: `GROQ_API_KEY=` (secret, never committed; placeholder in `backend/.env.example`) |
| Constraints | **Question text, conversation history and the retrieved passages leave the infrastructure** (same owner decision as embeddings; Groq's data-use terms are §12 #8). **Free-tier limits** (Groq, per organization, third-party readings from Nov 2026; check the Groq console): 30 requests/min, 1,000 requests/day, **8,000 tokens/min**, 200,000 tokens/day. Tokens are the binding limit: prompt size (retrieved chunks + history + system prompt) must be capped, and `/plan-dev` sets the caps. On HTTP 429 the user gets a readable "busy, try again" message, never a raw error. Answers come only from the retrieved passages; with no relevant passage the answer is "not found" and nothing is invented. The answer language follows the question. Every external call is faked in tests. The model sits behind the same kind of interface as the embedder so M4 can swap in a local model. [LOCKED] |

### Capability: Streaming answers (SSE)

| Item | Value |
|------|-------|
| Needed by | M3 Conversational answers with citations (owner's choice: answers appear while they are generated) |
| Library / service | Laravel's built-in `response()->eventStream()` (server-sent events) fed by `laravel/ai` streaming [LOCKED]. The SPA reads the stream with `fetch` + `ReadableStream` (no library; `EventSource` cannot send a POST body or the `X-XSRF-TOKEN` header) [LOCKED] |
| Version | Ships with `laravel/framework ^12` (installed v12.70.0) |
| Why this one | Owner's choice. No new service, same origin, works through the existing nginx `/api/` location |
| Alternatives considered | Plain JSON (full answer in one response); WebSockets with Laravel Reverb (a new service and port; more than one-way streaming needs) |
| Status | [LOCKED] |
| Impacts: Dockerfile | None (no `output_buffering`/`zlib.output_compression` overrides exist in `docker/app/php/`; keep it that way) |
| Impacts: compose | None |
| Impacts: network | None. Streaming responses send `X-Accel-Buffering: no`, which turns off nginx FastCGI buffering for that response only; `dev.conf` and `prod.conf` need no change (no gzip is configured). If a stream can exceed 60 s between bytes, `fastcgi_read_timeout` goes on that route in **both** confs [LOCKED: not needed now] |
| Impacts: repo tree | None beyond Laravel defaults |
| Config / env vars | None |
| Constraints | The stream is a POST under `/api`, behind `auth:sanctum` and CSRF like every other state-changing route. Each open stream holds one php-fpm worker; the pool uses fpm's defaults (`pm.max_children = 5`), so at most 5 answers stream at once. `/plan-dev` decides whether to raise it in `docker/app/php/fpm-pool.conf`. The stream sends the sources (citations) as their own event, separate from the answer text. The full answer and its sources are saved when the stream ends, and a stream that breaks mid-way is not saved as a complete answer. Tests fake the model and assert on the streamed events. [LOCKED] |

---

# PART C: Cross-cutting (core, decided before the PRD)

## 9. Configuration and secrets

- Env files and which are committed: `.env.example`, `backend/.env.example` and `frontend/.env.example` are committed with placeholders. `.env`, `backend/.env` and `frontend/.env` are gitignored. [LOCKED]
- Secret handling per environment: local secrets live in the gitignored `.env` files. `frontend/.env` never holds secrets (anything `VITE_*` ships to the browser). Production secret handling depends on the deploy target [OPEN] (§12 #2).

## 10. Conventions

These are the project's engineering rules. `/implement` follows them. All tools run inside the `app` container.

- Code style / linter / formatter:
  - PHP: Laravel Pint, `laravel` preset. Check with `vendor/bin/pint --test`. [LOCKED]
  - TS: ESLint 10 flat config (`typescript-eslint`, `eslint-plugin-react-hooks`) and Prettier 3. [LOCKED]
- Static analysis:
  - PHP: Larastan 3, PHPStan level 6. [LOCKED]
  - TS: `tsc --noEmit` with `strict: true`. [LOCKED]
- Testing stack and where tests run:
  - Backend: Pest 4 (PHPUnit 12). Pest 5 needs Laravel 13, so it is blocked by row 4 in §0. Tests run against a separate Postgres database `docrag_test`, created by `docker/db/init/`. [LOCKED]
  - Frontend: Vitest (major compatible with Vite 8, pinned at F000) with React Testing Library on jsdom. [LOCKED]
- Commit / branch convention: no enforced convention. The owner decides per moment; commands must not impose one. [LOCKED]
- CI: GitHub Actions. [LOCKED]
  - `.github/workflows/ci.yml`, on every PR and on push to `main`. Required before merging to `main` (branch protection):
    - `php`: `composer install`, `pint --test`, PHPStan and Pest against a Postgres service.
    - `mutation`: `pest --mutate --parallel --min=<N>` with pcov, §10.1.
    - `e2e`: builds the stack with compose and runs Playwright, §10.1.
  - `.github/workflows/smoke.yml`: weekly schedule plus `workflow_dispatch`. Runs `php artisan ai:smoke`. Never runs on pull requests, so PRs never need provider secrets.

### 10.1 Test layers beyond unit and feature tests

The rule in `CLAUDE.md` ("tests use fakes and never call real external services") holds for Pest, Vitest and Playwright. Only `ai:smoke` calls the real providers, and it is not a test suite. [LOCKED]

**Mutation testing** [LOCKED]
- `pest --mutate` with the pcov driver (already in the `dev` image; CI sets `coverage: pcov` in the `mutation` job only).
- Scope: classes marked with `covers()` / `mutates()` in their tests: the core domain logic (chunking, extraction, citation parsing, prompt building, passage retrieval). `--everything` is not used.
- `--min=<N>`: N is the score measured on the first run, rounded down, written in `ci.yml`. N only goes up; lowering it counts as weakening a check.

**E2E** [LOCKED]
- Playwright, `@playwright/test`, version pinned exactly in `e2e/package.json` and equal to the `mcr.microsoft.com/playwright:v<version>-noble` image tag (both 1.61.x at the time of writing). The image carries its own Node; it is a test runner, so §0 row 6 still holds for the app.
- Service `e2e` lives only in `docker-compose.e2e.yml`: image as above, bind `./e2e:/e2e`, `working_dir: /e2e`, no ports, `depends_on: web (service_healthy)`. Base URL `http://web`.
- The overlay also points `app` and `queue` at the e2e setup through compose `environment`: `DB_DATABASE=docrag_e2e`, `AI_DRIVER=fake`, `SANCTUM_STATEFUL_DOMAINS=web`, and mounts `docker/nginx/prod.conf` in `web`, so e2e tests the built SPA (`npm run build`) the way production serves it. Running the overlay replaces the dev configuration of those services until the next plain `docker compose up -d`.
- Uploads go through the real `queue` worker; nothing is switched to `sync`.
- The e2e entry script resets `docrag_e2e` (`migrate:fresh` + seed) and refuses to run against any other database. The destructive-command rule of §6.3 still holds for the dev database.
- Few, critical journeys only (login; upload until ready; ask and get a cited answer). Breadth belongs to Pest and Vitest.

**AI fake driver** [LOCKED]
- Config key `ai.driver` (env `AI_DRIVER`, default `real`). `fake` binds deterministic runtime fakes for `App\Contracts\Embedder` and `App\Contracts\AnswerGenerator`. The runtime fakes live in `backend/app/` (autoloaded in every environment) and carry no spy or failure-injection API. Pest keeps its own programmable test doubles in `backend/tests/Support/`.
- With `APP_ENV=production`, `AI_DRIVER=fake` stops the app at boot with a clear error.

**Real-provider smoke** [LOCKED]
- `php artisan ai:smoke` embeds one fixed, non-confidential sentence through Gemini and asks one short question through Groq (streamed), then checks the shapes the app relies on: 768 dimensions, non-empty streamed text, and the citation format. Exit code 0 on success, non-zero on failure.
- It sends only that fixed text, so the data-use notes in Part B (Embeddings, Answer generation) are not affected. Cost: a couple of requests a week, inside the free tiers.
- Keys come from repo secrets `GEMINI_API_KEY` / `GROQ_API_KEY` in CI and from `backend/.env` by hand.

## 11. Non-goals

What this project deliberately will not do or use. Prevents later commands from adding it.

- No Kubernetes (manifests, Helm charts, k8s-specific tooling). [LOCKED]

## 12. Open questions

Anything still [OPEN]. Commands must ask about these before relying on them.

| # | Question | Blocks |
|---|----------|--------|
| 1 | Laravel 12 bug fixes ended 2026-08-13 and security fixes end 2027-02-24. When will the project move to Laravel 13? (Laravel 13 also unlocks Pest 5.) | Anything shipped after 2027-02-24 |
| 2 | Deploy target (VPS, PaaS, …) and production secret handling. | Production deploy, §9 prod secrets |
| 3 | Production compose and how nginx gets `frontend/dist` in prod (e.g. a shared build artifact, or an nginx stage in the single Dockerfile). | Production deploy |
| 4 | Production domain and TLS termination. | Production deploy |
| 5 | Node 26 becomes LTS on 2026-10-28. Stay on Node 24 (Active LTS until ~2028-04) or move to 26 later? | Nothing now |
| 6 | When to move embeddings off the Gemini free tier (paid tier, or local in M4) so confidential documents can be used. Check Google's current "unpaid services" data-use terms. | Piloting on real company documents |
| 8 | Groq's data-use and retention terms for API input (questions, history, retrieved passages). Check before using confidential documents. | Piloting on real company documents |

## 13. Change log

| Date | Change | Reason |
|------|--------|--------|
| 2026-10-19 | Core drafted (Part A, Part C, §14) | `/plan-foundations` core interview |
| 2026-10-19 | Core approved; all proposed defaults locked | Owner approval |
| 2026-10-19 | Part B: Authentication (Sanctum SPA) and Authorization (built-in roles) for M1; all items locked | `/plan-foundations --capabilities M1`, owner approval |
| 2026-11-12 | Base image pinned to `php:8.4.27-fpm-trixie` (was 8.4.26); Symfony components updated to 7.4.23 / 8.1.11 | `composer audit` advisories (CVE-2026-118514, CVE-2026-118516, CVE-2026-123339, CVE-2026-45070 and others); owner approval |
| 2026-11-12 | Part B for M2: file storage, text extraction, queue, vector store, embeddings. **Core change:** `db` image `postgres:18` → `pgvector/pgvector:0.8.2-pg18-trixie` (§6.1, §8) | `/plan-foundations --capabilities M2`; owner chose embeddings in M2 and pgvector, and explicitly approved the db image change |
| 2026-11-13 | M2 proposed items locked: `laravel/ai` client, 768-dim vectors, Laravel built-in vector helpers, `phpoffice/phpword`, 20 MB upload limit (§12 #7 closed) | Owner approval during `/plan-dev M2` |
| 2026-11-13 | File storage: server upload limits (php `upload_max_filesize`/`post_max_size`, nginx `client_max_body_size`) 20M → 35M; rule changed from "server limits equal the upload limit" to "server limits (all equal) sit above the 20 MB app limit". App limit unchanged | Owner request via `/plan-foundations`; spec 003 needs server limits above Laravel `max:20480` so oversize files get a JSON `422` |
| 2026-11-29 | CI: "None for now" → GitHub Actions with a required `php` job on `main` (§0 row 21, §10) | Owner approval; Build Part 1 (docs/build/part-1-weeks-1-4.md) adds automated checks, hooks and CI |
| 2026-12-01 | Part B for M3: answer generation (Groq `gpt-oss-120b` via `laravel/ai`) and streaming answers (SSE). No core change. All items locked | `/plan-foundations --capabilities M3`; owner chose Groq and SSE, approved the proposed defaults |
| 2026-12-07 | Part C: mutation testing, Playwright e2e (dev-only `e2e` service + `docker-compose.e2e.yml` overlay, root `e2e/`, `docrag_e2e` db), `AI_DRIVER=fake`, `ai:smoke` + `smoke.yml`; CI gains required `mutation` and `e2e` jobs (§0 rows 18, 21, 37-40; §4; §6; §10, §10.1) | Owner decisions on 2026-12-07: tighten checks before further product work |
| 2026-12-07 | §10.1 AI fake driver: runtime fakes in `app/` are separate from Pest's test doubles (was "Pest reuses them") | Found in `/plan-dev`: e2e retrieval needs a bag-of-words fake, and spies don't belong in app code; owner approval |

## 14. Scaffold acceptance (F000)

F000 has no separate spec. Its spec is Part A plus this checklist. `/implement F000` is done only when every line has evidence.

- [ ] The stack builds and starts with `docker compose up -d --build` on a machine with only Docker installed. No PHP, Composer or Node is needed on the host.
- [ ] The repo tree matches §4.
- [ ] `docker/app/Dockerfile` is the only application Dockerfile. It has `dev` and `prod` targets, a non-root user built from `HOST_UID`/`HOST_GID`, and Node 24 alongside PHP 8.4 (`docker compose exec app php -v` and `… node -v`).
- [ ] Compose services match §6.1. Ports are bound to `127.0.0.1`. `db-data` is the only named volume; there are no cache volumes. Healthchecks for `db`, `app` and `web` pass.
- [ ] `app`'s command is php-fpm only. Nothing in compose or the Dockerfile CMD starts `npm run dev` or `artisan serve`.
- [ ] `GET http://localhost:8080/up` returns 200 through nginx → php-fpm.
- [ ] `GET http://localhost:8080/api/<placeholder>` reaches Laravel (a JSON response), with no CORS headers configured.
- [ ] With `docker compose exec app npm run dev` running, `http://localhost:8080/` serves the Vite React app, and editing a component hot-reloads it in the browser (HMR over the WebSocket through nginx).
- [ ] `docker compose exec app npm run build` produces `frontend/dist`, and `docker/nginx/prod.conf` serves it with SPA fallback (checked by mounting `prod.conf` once).
- [ ] `docker build --target prod -f docker/app/Dockerfile .` succeeds.
- [ ] Files created via `docker compose exec app …` (e.g. `vendor/`, `node_modules/`) are owned by the host user.
- [ ] Postgres is reachable from the host on `127.0.0.1:5432`, and the `docrag_test` database exists.
- [ ] Inside the container these pass: `vendor/bin/pint --test`, `vendor/bin/phpstan` (level 6), `vendor/bin/pest` (on `docrag_test`), `npx eslint .`, `npx prettier --check .`, `npx tsc --noEmit`, `npx vitest run`. An empty or example test suite passing is fine.
- [ ] `.env.example`, `backend/.env.example` and `frontend/.env.example` exist with placeholders; all real `.env` files are gitignored.
- [ ] The README documents the `docker compose` commands from §6.3.

---

## How commands must use this file

1. Read section 0, Part A and Part C before doing anything else. Read Part B blocks only when relevant to the current work.
2. Treat **[LOCKED]** items and section 0 as immutable.
3. For any **[OPEN]** or empty field that the current task depends on, ask the owner before proceeding. Never invent a value.
4. A feature that needs a capability missing from Part B: stop and run `/plan-foundations --capabilities <milestone|brief>`. Ordinary libraries inside the established stack do not need a block.
5. A change to a core principle (Part A or C): run `/plan-foundations <change>`. Get approval, then record it in section 13.
6. `/implement` follows sections 4 to 7 exactly, and section 14 for F000.
