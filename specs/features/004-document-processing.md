# F004: Document processing (extract, chunk, embed)

## Status
done

## Source
- Milestone M2 (Document library) in [`../product.md`](../product.md): "sees each listed as ready or failed". PRD risk: "report 'failed' clearly instead of indexing them silently".
- Owner decision (foundations, 2026-11-12): embeddings are part of M2, so `ready` means the document is chunked and embedded and can be searched by M3.

## Objective
Every uploaded document is turned, in the background, into searchable passages: its text is extracted, split into chunks and embedded into pgvector. The document ends as `ready`, or as `failed` with a reason an admin can understand. M3 can then retrieve and cite passages without further work on the library.

## Scope
- Included: the infrastructure the pipeline needs (pgvector db image, `vector` extension, `queue` worker service, `poppler-utils`, `laravel/ai` with Gemini, `phpoffice/phpword`); a queued processing job dispatched on upload; text extraction for PDF, DOCX, TXT and MD; chunking; batched embedding with retries; storing chunks with their vectors and an HNSW index; final status `ready` / `failed` with a reason; the SPA list refreshing on its own while any document is `processing`.
- Excluded: OCR (scanned PDFs end `failed`), retry or re-process of a failed document (owner decision: delete and re-upload), similarity search or any query path (M3), re-embedding when the model changes, progress percentages, notifications.

## Requirements
- FR-1: Creating a document (F003, FR-1) dispatches one processing job for it after the database transaction commits.
- FR-2: The job extracts plain text:
  - PDF through `pdftotext`, keeping page boundaries (form feeds) so each chunk can record its page.
  - DOCX through `phpoffice/phpword` (paragraph text, plus the text of tables in reading order).
  - TXT and MD read as UTF-8. Markdown is kept as-is; its syntax is harmless in passages.
- FR-3: Text that is empty or only whitespace after extraction fails the document with "No readable text found. Scanned PDFs are not supported." A file that can't be parsed (corrupt, encrypted or password-protected PDF, invalid DOCX, invalid UTF-8) fails with a short, specific reason. Raw exception messages are never shown.
- FR-4: The text is split into ordered chunks, preferring paragraph, then sentence, then word boundaries. Target size and overlap are constants in one place ([architecture "Document processing"](../architecture.md)). Each chunk stores its position (0-based), its content and, for PDFs, the page it starts on.
- FR-5: Chunks are embedded with `gemini-embedding-001` at 768 dimensions in batched requests, using the provider's document or retrieval task type where `laravel/ai` exposes it.
- FR-6: Chunks and vectors are written in one transaction, replacing any chunks from an earlier attempt, so a retried job never duplicates them. Then the document becomes `ready` and `processed_at` is set.
- FR-7: A temporary provider failure (HTTP 429, 5xx or a network error) is retried by the queue (foundations: `--tries=3 --backoff=30,120`). When the last attempt fails, the document becomes `failed` with "The embedding service is unavailable or over its limit. Delete and upload again later." No document is ever left `processing` after its job has finished or given up.
- FR-8: If the document is deleted while its job runs, the job stops quietly (no error, no orphan chunks).
- FR-10: Every stage of the pipeline writes structured log lines (context: `document_id`, `format`, `attempt`), so a document's journey can be followed with `docker compose logs queue` or by grepping the document id:
  - Job: `info` at start and at end (final status, total chunk count, total duration in ms).
  - Extract: `info` at start and end (extractor used, characters extracted, pages for PDFs, duration in ms); an expected failure (no text, unparsable file) is logged at `warning` with the technical cause.
  - Chunk: `info` at end (chunk count, average chunk size in characters, duration in ms).
  - Embed: `info` per batch (batch n of N, chunks in the batch, duration in ms) and at end (total batches, duration in ms); `warning` on each failed attempt (HTTP status or exception class, attempt number, tries left).
  - Persist: `info` once the transaction commits (chunks written).
  - Never log document text, chunk content, vectors or the API key. Technical detail from exceptions goes to the log only, never to `failure_reason`.
- FR-9: While any listed document is `processing`, the Documents page in the SPA re-fetches the list every few seconds, and it stops once none are processing.

## Business Rules and Constraints
- Document content is sent to Google's Gemini API (free tier). Use only non-confidential documents until [foundations §12 #6](../../docs/foundations.md) is resolved. The page should show a one-line notice saying so to the admin.
- Foundations constraints apply as written: the provider sits behind one interface so M4 can swap in a local model; changing the model or dimension means re-embedding everything; tests never call the real API.
- Status moves only `processing` → `ready` or `processing` → `failed`. Nothing in M2 moves a document back.

## Acceptance Criteria
- Given a text-layer PDF, a DOCX, a TXT and an MD file with known content, when each is processed (fake embedding provider), then each becomes `ready`, has at least one chunk with a 768-dimension vector, and their chunk texts together cover the source text in order.
- Given a multi-page PDF, when it is processed, then every chunk's page is set and the chunks of a later page never carry an earlier page number.
- Given an image-only PDF, when it is processed, then the document is `failed` with the "No readable text found" reason and has no chunks.
- Given a corrupt PDF or DOCX, when it is processed, then the document is `failed` with a readable reason and the failed job doesn't leave it `processing`.
- Given the provider answers 429 on every attempt, when the job runs out of tries, then the document is `failed` with the embedding-service reason and has no chunks.
- Given the provider fails once and then succeeds, when the job is retried, then the document is `ready` and its chunk count equals that of a clean run (no duplicates).
- Given a document deleted while processing, when the job continues, then no chunks exist for it and the job ends without an exception.
- Given an admin on the Documents page with a `processing` document, when the document becomes `ready`, then the badge updates without a manual reload.
- Given the stack is rebuilt with the new db image, when migrations run on the dev database and on `docrag_test`, then the `vector` extension exists in both and the existing users, sessions and data are intact.

## Dependencies
- F003: the `documents` table, upload flow and Documents page.
- Foundations Part B: Document text extraction, Queue and background jobs, Vector store, Embeddings (AI provider), and the core change to the `db` image.
- External: Google Gemini API (a `GEMINI_API_KEY` in `backend/.env`).

## Technical Approach
- Infrastructure, all as recorded in [foundations Part B](../../docs/foundations.md):
  - In `docker-compose.yml`, the `db` image becomes `pgvector/pgvector:0.8.2-pg18-trixie`.
  - New `queue` service, defined as in the foundations "Queue" block.
  - `poppler-utils` added to the `base` stage of `docker/app/Dockerfile`.
  - New Composer packages: `laravel/ai`, `spatie/pdf-to-text`, `phpoffice/phpword`.
  - `QUEUE_CONNECTION=database`, plus a `GEMINI_API_KEY=` placeholder in `backend/.env.example`. `LOG_STACK=single,stderr` in `.env.example`, so the worker's logs also appear in `docker compose logs queue`; `storage/logs/laravel.log` keeps them too.
- Components (proposed design; there is no existing pattern for jobs or external services):
  - `ProcessDocument` queued job, which orchestrates the pipeline.
  - `TextExtractor`, with one implementation per format, chosen by `documents.format`.
  - `Chunker`, a pure function and the easiest place to unit test.
  - An `Embedder` interface with a Gemini implementation built on `laravel/ai` and a fake for tests, bound in a service provider.
- Failure handling: an expected failure (no text, unparsable file) marks the document `failed` and ends the job without throwing, so it isn't retried. Provider and network errors throw, so the queue retries them, and the job's `failed()` hook sets the final `failed` status and reason.
- Dispatch with `afterCommit` so the worker never sees an uncommitted document.
- Frontend: the Documents page polls `GET /api/documents` while any row is `processing` (interval in one constant, cleared on unmount). No new library.

## Data and API Impact
- **Infrastructure-sensitive:** switching the `db` image recreates the db container on the existing `db-data` volume. Both images are Postgres 18, so the data directory is compatible, but take a backup (`pg_dump`) before the switch, and the implementer must confirm with the owner before recreating the container.
- New migration: `CREATE EXTENSION IF NOT EXISTS vector`.
- New table `document_chunks`: `id`, `document_id` (FK → `documents`, cascade on delete), `position` (int, unique with `document_id`), `page` (nullable int), `content` (text), `embedding` (`vector(768)`), timestamps. HNSW index on `embedding` with `vector_cosine_ops`.
- `documents.status`, `failure_reason` and `processed_at` (from F003) are written by the job.
- No API changes: `GET /api/documents` already exposes status and failure reason.

## Testing and Verification
- Unit:
  - `Chunker`: boundaries, overlap, an empty input, a single word longer than the target size, page tracking across form feeds.
  - Each extractor, against small fixture files committed under `backend/tests/Fixtures/documents/`: a text PDF, an image-only PDF, a corrupt PDF, a DOCX with a table, a TXT in UTF-8 with Portuguese accents, an invalid-UTF-8 TXT and an MD file.
- Feature (Pest, with the `Embedder` fake bound and `Queue::fake()` for dispatch assertions, or the `sync` driver for end-to-end runs): upload dispatches the job after commit; each acceptance criterion above; delete during processing; idempotent retry.
- Logging: with `Log::spy()` or `Log::shouldReceive`, a successful run emits the start, extract, chunk, embed and end lines with the same `document_id`; a failed extraction and a failed embed attempt emit a `warning`; no logged context contains document text or the API key.
- A test asserts that no HTTP call reaches `generativelanguage.googleapis.com` (`Http::preventStrayRequests()`).
- Vitest + RTL: polling starts with a `processing` row and stops once all rows are `ready` or `failed` (fake timers).
- Manual, once a real key is set: upload a small, non-confidential PDF and watch it reach `ready` in `docker compose logs queue`. Check in `psql` that the chunk rows have vectors.
- Validation commands as in F003. `docker compose up -d --build` must bring up `db`, `app`, `web` and `queue`.

## Risks and Open Questions
- Free-tier quota of about 1,000 requests a day: a large PDF could produce hundreds of chunks. Batching keeps the request count low, but a big upload day can still hit the limit and the documents end `failed` (by owner decision, the admin deletes and re-uploads them later). Record the batch size used and the real limits observed during implementation.
- `laravel/ai` API surface: confirm during implementation that it lets you set `output_dimensionality` and the task type for Gemini. If it doesn't, the Gemini `Embedder` calls the REST endpoint through Laravel's HTTP client instead. The interface stays the same, and there's no foundations change because the provider is unchanged.
- Gemini's guidance for dimensions below 3072 is to normalize vectors. Cosine distance is unaffected, but normalizing on write keeps the option of inner-product search open. That decision is recorded in architecture.
- Chunk size and overlap are an assumption until M3's question set measures retrieval quality. M3 may change them, which means re-processing every document.
- The worker runs from the bind mount and caches code in memory. After backend changes, run `docker compose restart queue` (documented in the README by this feature).
