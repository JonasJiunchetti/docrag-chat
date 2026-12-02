# F008: Answer quality evaluation

## Status
proposed

## Source
- Milestone M3 in [`../product.md`](../product.md). Success metrics "Retrieval quality" and "Answer language". Risk: "Build a real question set with known answers early in M3, and measure against it before calling M3 complete".
- Owner decision (2026-12-01): measure first, then set the target. M3 stays `in-progress` until the target the owner sets after the baseline is met.

## Objective
Give the owner a repeatable measurement of answer quality on real questions, so retrieval and prompt settings can be tuned on evidence and M3 can be declared done against a target.

## Scope
- Included: a committed question-set file format; an Artisan command that runs the set through retrieval only (cheap) or through the full answer path (retrieval + generation); per-question results and a summary with the PRD's metrics; a saved JSON report per run; pacing that stays within the free-tier limits.
- Excluded: writing the real questions (the owner supplies them, see Dependencies); automatic tuning; a UI for results; running the real evaluation in CI or in the Pest suite (it uses real APIs and quota); LLM-as-judge scoring.

## Requirements
- FR-1: The question set lives in `backend/resources/evaluation/questions.json` (committed). Each entry: `id`, `question`, `language` (`en` | `pt`), and either `expected` (a list of `{ document, contains }`: the document's original name and a short text the correct passage contains) or `"not_in_library": true`.
- FR-2: `php artisan chat:evaluate --mode=retrieval` runs retrieval only (F005) and reports, per question, whether an expected passage is among the top-k results, its rank and score. It uses only Gemini embedding requests.
- FR-3: `php artisan chat:evaluate --mode=answer` runs the same answer service as F006 (without streaming and without saving a conversation) and reports, per question:
  - **cites correct passage**: at least one citation's document matches an expected document and its passage contains the `contains` text (case- and whitespace-insensitive);
  - **not found correct**: for `not_in_library`, `not_found` is true; for others, it is false;
  - **language match**: the answer is in the question's `language`, decided by a simple stop-word heuristic for English and Portuguese (no library, no extra API call).
- FR-4: The summary prints the PRD metrics: share of in-library questions citing a correct passage, share of out-of-library questions answered "not found", share of answers in the right language, plus (retrieval mode) recall@k and mean rank.
- FR-5: Each run saves a JSON report under `backend/storage/app/evaluation/` (gitignored, like the rest of `storage/`) with a timestamp, the mode, the relevant config (models, top-k, threshold, chunk size, budget) and the per-question results, so two runs can be compared.
- FR-6: Options `--only=<id,…>` and `--limit=<n>` run part of the set. A configurable delay between questions (default sized for about 8,000 tokens/min) keeps the answer mode under Groq's free-tier rate. A provider 429 waits and retries that question once, then records it as `error` and continues.
- FR-7: Running with no question file or an invalid one fails with a message naming the problem (file missing, entry `id` and field).

## Business Rules and Constraints
- The question set refers to real, **non-confidential** documents that are uploaded and `ready` (foundations §12 #6, #8). The file is committed, so it must not contain confidential text.
- Daily free-tier quotas (Groq about 1,000 requests / 200,000 tokens; Gemini embeddings about 1,000 requests) cap a full answer-mode run to roughly 40 questions per day. Keep the set at about 20–30 questions, with both languages, cross-language pairs (PT question, EN document and vice versa) and about 20% out-of-library questions.
- The target is set by the owner after the first baseline and recorded in [architecture "Evaluation"](../architecture.md). The M3 milestone is complete only when an answer-mode run meets it.

## Acceptance Criteria
- Given a question file with one in-library and one out-of-library question and the fake embedder and generator, when `chat:evaluate --mode=answer` runs, then it prints both results and a summary with the three PRD metrics, and writes a report file.
- Given the fake generator cites a passage containing the expected text, then that question counts as "cites correct passage"; given it cites another document, then it does not.
- Given an out-of-library question and an answer with `not_found = true`, then "not found correct" counts it.
- Given a Portuguese question answered in English (fake), then "language match" is false for it.
- Given `--mode=retrieval`, then the generator is never called, and recall@k and mean rank are printed.
- Given `--only=q2`, then only `q2` runs.
- Given the fake generator throws a rate-limit error twice for one question, then that question is recorded as `error` and the run continues to the next.
- Given a malformed entry (missing `question`), then the command exits non-zero naming the entry id and field.

## Dependencies
- F005 (retrieval) and F006 (the answer service, citation parsing, `not_found`).
- **Owner input:** about 20–30 real questions with known source passages, over non-confidential documents uploaded to the library. Implementation can proceed with a small example file; the baseline needs the real set.

## Technical Approach
- One Artisan command class, with the scoring logic in a service (unit-testable). The answer mode calls the same chat service method F006 uses, so the measured path is the shipped path, minus persistence and SSE.
- The language heuristic counts frequent stop words of each language in the answer, and is kept small and tested.
- Report writing uses the `local` disk (`storage/app/evaluation/`).

## Data and API Impact
- No database changes. No HTTP endpoints.
- New committed file `backend/resources/evaluation/questions.json`; initially a 2–3 question example that the owner replaces.

## Testing and Verification
- Feature (Pest, fakes, `Http::preventStrayRequests()`): every acceptance criterion; reports go to `Storage::fake('local')`.
- Unit: scoring rules (matching with case and whitespace differences), the language heuristic on short PT and EN samples.
- Manual baseline (the real gate for M3): upload the documents, write the question set, run `--mode=retrieval`, tune `top_k`, `min_similarity` (and chunking if needed, which means re-processing), then run `--mode=answer` and record the numbers and the owner's target in architecture "Evaluation".
- Commands: Pint, PHPStan and Pest as in [CLAUDE.md](../../CLAUDE.md).

## Risks and Open Questions
- The stop-word heuristic can misjudge very short answers. Spot-check them in the report.
- "Contains" matching depends on chunk boundaries: an expected text split across two chunks never matches. Keep `contains` short (a phrase, not a paragraph).
- If tuning changes the chunk size, every document must be re-processed (delete and re-upload, per M2), which costs embedding quota.
- Owner action outside code: the PRD risk "name the pilot colleagues before M3 ends" is not part of this feature.
