# Architecture

Shared technical decisions that are **not** in [`docs/foundations.md`](../docs/foundations.md). Stack, repo tree, Docker, network, tooling and the auth/roles capabilities live there and are not restated here. Status tags: **Confirmed** (owner decision), **Observed** (found in the repo), **Proposed** (this plan; not yet implemented), **Assumption** (needs validation).

## Observed conventions (F000 scaffold)

| Area | What exists | Reference |
|---|---|---|
| API routing | One flat `routes/api.php` with a single `GET /ping`; CORS middleware removed (same origin) | `backend/routes/api.php`, `backend/bootstrap/app.php` |
| Backend structure | Laravel defaults. `app/Http/Controllers` is empty; the only model is `User`; no policies, requests or resources yet | `backend/app/` |
| Users table | `name`, `email` (unique), `password`, `remember_token`, timestamps, plus unused `email_verified_at`; `sessions` table with `user_id`; `password_reset_tokens` table unused | `backend/database/migrations/0001_01_01_000000_create_users_table.php` |
| Backend tests | Pest `it('…')` functions in `tests/Feature`; `TestCase` is applied to `Feature` only; tests run on `docrag_test`; `RefreshDatabase` is not enabled globally | `backend/tests/Pest.php`, `backend/phpunit.xml` |
| Frontend structure | Bare Vite template: `src/App.tsx`, `src/main.tsx`; no router, no API client, no state library | `frontend/src/` |
| Frontend tests | Vitest + RTL, co-located `*.test.tsx`, jest-dom set up, `cleanup` after each | `frontend/src/App.test.tsx`, `frontend/tests/setup.ts` |
| Logging, error handling | Framework defaults only | `backend/bootstrap/app.php` |

There is no existing example for validation, authorization, data access or API resources; the patterns below are proposals, not conventions.

## Decisions

### API conventions (Proposed)
- All backend routes live under `/api` ([foundations §7.2](../docs/foundations.md)). JSON in, JSON out.
- Errors use Laravel's standard JSON shapes: `422 {message, errors{field:[…]}}` for validation, `401` unauthenticated, `403` forbidden, `429` throttled. For paths under `api/*`, the exception handler always renders JSON, so a missing `Accept` header never produces a redirect to a nonexistent login route.
- Validation lives in Form Request classes; controllers stay thin and return Eloquent API Resources, never raw models (so `password` and other internals can't leak).
- Plural resource naming (`/api/users`). Actions that are not CRUD use a verb sub-path (`POST /api/users/{id}/deactivate`).

### Authentication and session (Proposed, builds on foundations Part B "Authentication")
- Cookie session via Sanctum stateful mode. The SPA's `fetch` wrapper calls `GET /api/sanctum/csrf-cookie` before the first state-changing request and echoes the `XSRF-TOKEN` cookie as `X-XSRF-TOKEN` (foundations: "with `fetch` the SPA reads the cookie itself"). It always sends `credentials: 'same-origin'`, `Accept: application/json`.
- Session lifetime is 120 minutes of inactivity (existing `SESSION_LIFETIME`), owner-confirmed.
- On login the session id is regenerated; on logout the session is invalidated and the CSRF token regenerated.
- Login is throttled per email + IP.
- Every `/api` route sits behind `auth:sanctum`, **except** `GET /api/ping`, `GET /api/sanctum/csrf-cookie` and `POST /api/login`. This is the single enforcement point for the PRD rule "nothing is accessed without login"; new routes are protected by default by being added inside the authenticated group.
- A deactivated user is rejected on every request even if a session survives (defence in depth beyond deleting that user's rows from `sessions`). The check lives in one place (the authenticated group), not in individual controllers.
- Controllers and the login request name the `web` guard explicitly; the default guard switches to `sanctum` once `auth:sanctum` has run. Guests are never redirected (`redirectGuestsTo` returns null) because there is no server-side login page.
- Login failure messages are identical for unknown email, wrong password and deactivated account, so the response never reveals which accounts exist.

### Authorization (Proposed, builds on foundations Part B "Authorization")
- `users.role` is a string column cast to a backed PHP enum with two cases, `admin` and `employee`; the default is `employee`.
- Admin-only actions are protected by a `UserPolicy` and `authorize()` calls in controllers, not by checks in the SPA. The SPA hides admin navigation only for convenience.
- Later milestones add their own policies in the same place (`app/Policies`).

### User lifecycle (Proposed)
- Accounts are created only by an admin (API) or, for the very first admin, by an Artisan command run through `docker compose exec app …`. There is no public registration route.
- "Remove" means deactivate: `users.deactivated_at` (nullable timestamp). Rows are never hard-deleted in M1, so M3 can keep conversation ownership intact.
- Password changes (self or admin reset) end the user's other sessions. Mechanism (implemented in F001): Sanctum's stateful middleware already runs its `AuthenticateSession`, which compares a password hash kept in the session with the user's current one; login stores that hash (a session that never makes another request would otherwise survive), and a self-service change calls `logoutOtherDevices`. An admin reset only needs to update the password.
- An admin cannot deactivate themselves or change their own role, which guarantees at least one active admin.
- Email is stored lowercase and unique.
- Password policy: minimum 12 characters (Laravel `Password` rule). **Assumption**, needs the owner's check.

### Frontend structure (Proposed)
- Feature folders under `frontend/src/`: `features/auth/`, `features/users/`, shared `lib/` (API client). Components PascalCase, hooks/utilities camelCase ([foundations §4](../docs/foundations.md)).
- `react-router` provides client-side routes (ordinary library inside the established stack; version pinned at implementation to the current stable that supports React 19). Nginx's SPA fallback in prod and Vite's fallback in dev already serve deep links.
- Server state is fetched with a thin `fetch` wrapper in `lib/`; no data-fetching or state library until a feature needs one.
- Auth state is read once on load from `GET /api/me`. Loading, unauthenticated and authenticated are three explicit states, so protected pages never flash before the session check completes.

### Testing strategy (Proposed, in addition to foundations §10)
- Backend feature tests with Pest `it()` cases enable `RefreshDatabase` for the `Feature` directory via `tests/Pest.php`. Authorization is tested per role (guest, employee, admin) for every endpoint.
- Frontend tests use Vitest + RTL with `fetch` mocked per test; assert on roles and visible text, not implementation.
- Tests use `SESSION_DRIVER=array`, whose store is shared across requests inside one test. `TestCase::withSessionFrom()` replays a login's session cookie the way a browser would (flushing the shared store and enabling credentials); use it instead of assuming cookies persist. Session ending is asserted through the password-hash check, so no `database`-driver test is needed.
- Beyond unit and feature tests, three layers follow [foundations §10.1](../docs/foundations.md): mutation testing on the core domain classes ([F010](features/010-mutation-testing-gate.md)), Playwright journeys against the full stack with `AI_DRIVER=fake` ([F011](features/011-end-to-end-journeys.md)), and the weekly real-provider `ai:smoke` ([F009](features/009-ai-fake-driver-and-provider-smoke.md)). Pest keeps its programmable spies in `tests/Support/`; the runtime fakes in `app/` have no spy or failure-injection API.

### Document lifecycle (Proposed, M2; builds on foundations Part B "File storage", "Queue")
- A document has one status, a backed enum: `processing` → `ready` | `failed`. Nothing moves it back in M2. A failed document is deleted and uploaded again (owner decision; there is no retry).
- One document per unique content: `documents.content_hash` (SHA-256) is unique. The admin sees a duplicate as a `422` on `file`.
- The library is admin-only (owner decision). A `DocumentPolicy` holds the rule, following `UserPolicy`. Every authenticated user reads the whole library through chat in M3. Per-document permissions remain an open PRD question.
- Hard delete only: the row, the stored file and the chunks (via FK cascade) go together. M3 citations must therefore tolerate a document disappearing (to be designed in M3).
- `failure_reason` holds a short sentence written for the admin, never an exception message. Technical detail goes to the log with the document id.

### Document processing (Proposed, M2; builds on foundations Part B "Text extraction", "Vector store", "Embeddings")
- Pipeline: upload → `ProcessDocument` job (dispatched after commit) → extract → chunk → embed in batches → write the chunks in one transaction → `ready`.
- Expected failures (no text, unparsable file) end the job without retry. Provider and network failures throw and are retried by the queue; the job's `failed()` hook records the final status.
- Embeddings sit behind one `Embedder` interface (Gemini now, a local model in M4). Tests bind a deterministic fake, and `Http::preventStrayRequests()` guards against real calls.
- Chunking (Assumption, to be tuned with M3's question set): about 1,200 characters per chunk with about 200 characters of overlap, splitting on paragraph, then sentence, then word boundaries. Kept in one config constant. Each chunk stores its position and, for PDFs, its page, so M3 can cite "document, page N".
- Vectors are `vector(768)`, normalized to unit length on write, with an HNSW index using cosine distance. Queries (M3) embed with the provider's retrieval-query task type; documents use the retrieval-document type.
- Job logs: one `info` line at the start and end of each stage (extract, chunk, embed, persist) and of the job itself, always with `document_id`, plus counts and duration in ms; failures and failed attempts at `warning` with the exception. Never log document text, chunk content, vectors or the API key. Logs go to `single` and `stderr`, so `docker compose logs queue` shows them. There is no other observability tooling.

### Testing additions (Proposed, M2)
- Small fixture documents live in `backend/tests/Fixtures/documents/` and are committed.
- Upload tests use `Storage::fake('local')`. Processing tests run the job directly or through the `sync` queue, with the fake `Embedder`.

### Retrieval (Proposed, M3; builds on foundations Part B "Vector store", "Embeddings")
- The `Embedder` contract has two methods: documents (`RETRIEVAL_DOCUMENT`, F004) and one question (`RETRIEVAL_QUERY`, F005). Both use the same model and 768 dimensions.
- Search is cosine similarity over chunks of `ready` documents only, `top_k` results above `min_similarity` (config `chat.php`; starting values 5 and 0.55 are **Assumptions** tuned by F008). Similarity = `1 - cosine distance`.
- Follow-ups: the search text is the current question plus the previous user question of the same conversation. There's no LLM query rewriting, which would cost an extra request and tokens on a tight free tier. **Assumption**, measured by F008 with follow-up questions in the set.
- Provider failures in the request path (embedding or generation) map to two typed exceptions: "temporarily unavailable" (429, 5xx, network) and "misconfigured" (rejected key). Controllers turn them into readable messages (F006 FR-10). They are never retried inside a user request.
- Implemented in F005: the exceptions are `App\Exceptions\AiProviderUnavailable` and `AiProviderMisconfigured`, thrown by the provider client (the services can't see HTTP exceptions). The repository runs a plain `ORDER BY distance LIMIT top_k` over ready chunks so the HNSW index can serve it, and `PassageRetriever` drops scores below the threshold afterwards (same result as filtering in SQL).

### Chat and conversations (Proposed, M3; builds on foundations Part B "Answer generation", "Streaming answers")
- Conversations belong to one user. A `ConversationPolicy` allows only the owner. Non-owners, admins included, get `404`, so ids don't reveal that a conversation exists (owner decision 2026-12-01).
- The answer path is one chat service used by both the SSE endpoint (F006) and the evaluation command (F008), so what is measured is what ships.
- Generation sits behind an `AnswerGenerator` contract (Groq `gpt-oss-120b` now, a local model in M4), mirroring `Embedder`. Tests bind fakes for both.
- A question and its answer are saved together, only after the full answer is generated. A failed or aborted stream saves nothing.
- Citations: the model cites `[n]` markers; the server keeps only markers that point to a sent passage, renumbers them by first appearance and rewrites the text. No valid marker means `not_found = true`. Each citation stores a snapshot (document name, page, passage text) and a nullable `document_id` (null on delete). This resolves M2's "citations must tolerate a document disappearing".
- Answers are Markdown. The SPA renders them with raw HTML disabled.
- Implemented in F006: `ChatService::answer()` is a generator that yields text deltas and returns the saved assistant `Message`; it saves through `ConversationRepository::saveExchange()` in one transaction. Prompt assembly and citation parsing are `App\Services\Chat\PromptBuilder` and `CitationParser`. `GroqAnswerGenerator` (behind `AnswerGenerator`) uses `laravel/ai`'s Groq provider through the `GroqAnswerAgent`.

### Streaming protocol (Proposed, M3)
- `POST /api/conversations/{id}/messages` answers with `text/event-stream` and `X-Accel-Buffering: no`. Events: `delta {text}`, then either `done {message}` or `error {message}`. Errors that happen before the stream starts are ordinary JSON (`422`, `429`, `503`).
- The SPA reads the stream with `fetch` + `ReadableStream`, reusing the XSRF handling of `lib/api.ts`. `EventSource` is not used (it can't POST).
- Implemented in F006: the controller starts the answer generator before opening the stream, so a provider failure during retrieval or before the first token is still a JSON `503`. Only failures after that become an `error` event. A client that disconnects stops the generator before the save, so nothing is stored. In the SPA, `lib/eventStream.ts` parses the events and `lib/api.ts` exposes `apiRequest()`/`errorFrom()` for it.
- Implemented in F007: `GET/DELETE /api/conversations/{id}` check `ConversationPolicy` (`view`, `delete`) and answer `404` on refusal, like the message endpoint. The list is a standard Laravel paginated resource collection (`data`, `links`, `meta`, 50 per page). The SPA keeps the list in `features/chat/useConversations.ts` and reloads its first page after each answer and keeps the list in sync after each delete.

### Prompt and token budget (Proposed, M3)
- The prompt holds the instructions, the numbered passages, the last 3 exchanges (answers truncated) and the question. If it exceeds the budget, history is dropped first, then the lowest-scoring passages.
- The budget is about 4,000 input tokens plus a capped output (about 800 tokens), so one question stays within Groq's free tier of about 8,000 tokens/min. Tokens are estimated from characters (about 4 characters per token). All numbers live in `config/chat.php` and are **Assumptions** until measured.
- Per-user limit: 6 questions per minute (named rate limiter).

### Evaluation (Proposed, M3)
- The question set is committed in `backend/resources/evaluation/questions.json`, and reports go to `backend/storage/app/evaluation/` (gitignored). The `chat:evaluate` command has two modes: `retrieval` (cheap, for tuning) and `answer` (full path).
- Target: **set by the owner after the first baseline** (owner decision 2026-12-01). Record the baseline numbers and the target here. M3 is complete when an answer-mode run meets the target.

## Unresolved technical questions
- None blocking M1. The password minimum length (above) is an assumption to confirm during F001 review.
- M2: whether `laravel/ai` lets you set Gemini's output dimensionality and task type. If it doesn't, use the HTTP client behind the same `Embedder` interface (F004).
- M2: chunk size and overlap are assumptions until M3 measures retrieval quality.
- ~~M3: whether `laravel/ai` v1.4.2's Groq streaming exposes text deltas, token usage and `gpt-oss` options.~~ Resolved in F006: yes. Text deltas and usage come through, and `max_completion_tokens` and `reasoning_effort` reach the request body (covered by `GroqAnswerGeneratorTest` with `Http::fake`). Note that the library itself retries a `429`/`5xx` whose `Retry-After` is 10 seconds or less, so "never retried inside a user request" holds only for longer waits.
- M3: retrieval `top_k`, `min_similarity`, history depth and token budget are assumptions until F008's baseline.
- Production values for `SANCTUM_STATEFUL_DOMAINS` and secure cookies wait for foundations §12 #4 (domain and TLS).
