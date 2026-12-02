# F005: Passage retrieval

## Status
proposed

## Source
- Milestone M3 (Conversational answers with citations) in [`../product.md`](../product.md): answers "citing source passages (or 'not found')". Quality requirement: "Answers come only from the company's documents".

## Objective
Given a question (and, for follow-ups, the previous question), find the few passages in the library most likely to answer it, or report that none are relevant enough. F006 builds answers on this, and F008 measures it. There is no UI of its own.

## Scope
- Included: embedding the question with the retrieval-query task type; a cosine-similarity search over `document_chunks` restricted to `ready` documents; a top-k limit and a minimum-similarity threshold, both in config; returning each passage with its document id, document name, page, position, content and score; an Artisan command that prints the passages retrieved for a question (used to tune retrieval in F008).
- Excluded: answer generation (F006), hybrid or keyword search, re-ranking, query rewriting with the LLM, per-document permissions (open PRD question; everyone searches the whole library), re-chunking.

## Requirements
- FR-1: The `Embedder` contract gains a query method that embeds one question with the provider's retrieval-query task type (`RETRIEVAL_QUERY` for Gemini) at the configured 768 dimensions. The existing document method is unchanged.
- FR-2: A retrieval service takes the search text and returns at most `top_k` passages, ordered by cosine similarity (highest first), dropping any below `min_similarity`. Both values live in `backend/config/` next to the other retrieval settings.
- FR-3: Only chunks of documents whose status is `ready` are searched. A document deleted between the search and its use is simply absent (FK cascade already removes its chunks).
- FR-4: Each returned passage carries: `document_id`, `document_name` (the document's `original_name`), `page` (nullable), `position`, `content`, `score` (similarity, 0–1).
- FR-5: An empty result is a normal outcome ("nothing relevant"), not an error.
- FR-6: A temporary embedding failure (429, 5xx, network) surfaces as one typed exception that F006 turns into a readable message. A rejected API key surfaces as a different typed exception. Neither is retried inside the request.
- FR-7: `php artisan chat:retrieve "<question>"` prints the passages (document, page, score, the first characters of the content) for that question using the real configuration. It is a development tool, run through `docker compose exec`.
- FR-8: Retrieval logs one `info` line per search: number of passages returned, top score and duration in ms. Never the question text, the passage content or the vector.

## Business Rules and Constraints
- The question text is sent to Gemini to be embedded (foundations Part B "Embeddings": content leaves the infrastructure; use non-confidential documents only).
- Query vectors must use the same model and dimension as the stored chunks (768). Changing either means re-embedding everything (foundations "Vector store").
- Starting values (**Assumption**, tuned in F008): `top_k = 5`, `min_similarity = 0.55`.

## Acceptance Criteria
- Given three ready documents whose chunks have known fake vectors, when retrieval runs for a question whose fake vector is closest to a chunk of document B, then that chunk comes first and carries B's name and page.
- Given more matching chunks than `top_k`, when retrieval runs, then exactly `top_k` passages come back, ordered by descending score.
- Given chunks whose similarity is below `min_similarity`, when retrieval runs, then they are not returned, and if none qualify the result is empty.
- Given a document in `processing` or `failed` that still has chunks in the table (e.g. an inconsistent row inserted by the test), when retrieval runs, then its chunks are never returned.
- Given the embedder throws a rate-limit error, when retrieval runs, then the typed "temporarily unavailable" exception is raised and nothing is logged with the question text.
- Given the command `chat:retrieve "..."` with the fake embedder, when it runs, then it prints one line per passage with document name, page and score.

## Dependencies
- F004: `document_chunks` with `vector(768)` embeddings and the HNSW cosine index; the `Embedder` contract and Gemini client.
- Foundations Part B: Vector store, Embeddings (AI provider).

## Technical Approach
- Extend `App\Contracts\Embedder` with a query method. `GeminiEmbedder` implements it with `taskType: RETRIEVAL_QUERY`, reusing its existing bad-key handling. `Tests\Support\FakeEmbedder` implements it deterministically.
- The vector query lives in a repository (CLAUDE.md: only repositories query the database), using Laravel's vector helpers (`whereVectorSimilarTo` / cosine distance, foundations "Vector store"), joined to `documents` for `status = ready` and `original_name`. Similarity = `1 - cosine distance`.
- A `PassageRetriever` service (name indicative) orchestrates embedding and search and returns a list of passage DTOs (the project already uses `App\DataTransferObjects`).
- Embedding failures in the request path are mapped to typed exceptions, as described in [architecture "Retrieval"](../architecture.md). The F004 `DocumentProcessingFailed` exception stays specific to processing.
- See [architecture "Retrieval"](../architecture.md) for how follow-up questions build the search text (F006 passes it in).

## Data and API Impact
- No migration. The HNSW index from F004 serves the query.
- New config keys (e.g. `chat.retrieval_top_k`, `chat.retrieval_min_similarity`) in a new `backend/config/chat.php`, which F006 also uses.
- No HTTP endpoint.

## Testing and Verification
- Feature (Pest, `RefreshDatabase`, fake embedder): every acceptance criterion above. Chunks are inserted with chosen vectors, so the expected order is known.
- Unit: the score conversion and the threshold filter.
- `Http::preventStrayRequests()` stays on; no test reaches Gemini.
- The arch tests and the custom PHPStan rules must stay green (the query only in a repository, constructor injection).
- Manual, with a real key and a few ready non-confidential documents: `docker compose exec -w /var/www/backend app php artisan chat:retrieve "<question>"` returns sensible passages.
- Commands: Pint, PHPStan and Pest as in [CLAUDE.md](../../CLAUDE.md).

## Risks and Open Questions
- The threshold and top-k are guesses until F008 runs real questions. A threshold too high produces false "not found"; too low feeds irrelevant passages to the model (and costs tokens).
- Cross-language retrieval (a Portuguese question against English documents) relies on `gemini-embedding-001` being multilingual. F008 must include such pairs.
- Each question costs one Gemini embedding request from the free-tier daily quota shared with document processing.
