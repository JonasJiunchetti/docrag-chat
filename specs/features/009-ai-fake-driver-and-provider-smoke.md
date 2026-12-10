# F009: AI fake driver and provider smoke check

## Status
done

## Source
- Small feature: "tighten checks before more product work", owner decisions of 2026-12-07 recorded in [foundations §10.1](../../docs/foundations.md) ("AI fake driver", "Real-provider smoke") and §0 rows 38 and 40.

## Objective
Two complementary checks on the AI seam:
1. A full stack that runs with no provider at all, so the e2e journeys (F011) are deterministic and free.
2. One cheap, real call per provider that tells the owner when Gemini or Groq changed something the app relies on (response shape, model id, streaming, key). The faked tests can't notice that.

## Scope
- Included:
  - the `ai.driver` config switch (`real` | `fake`) and its production guard
  - deterministic runtime fakes for `Embedder` and `AnswerGenerator` in `backend/app/`
  - the `php artisan ai:smoke` command and the service behind it
  - `.github/workflows/smoke.yml`
  - README lines for running both
- Excluded:
  - replacing the Pest test doubles in `tests/Support/` (they stay as programmable spies)
  - answer-quality scoring (F008)
  - any change to the real clients' behavior

## Requirements
- FR-1: `config('ai.driver')` reads `AI_DRIVER`, default `real`. `real` binds `GeminiEmbedder` and `GroqAnswerGenerator`, as today. `fake` binds the runtime fakes of FR-3 and FR-4. Any other value stops boot with an error naming the allowed values.
- FR-2: With `APP_ENV=production` and `AI_DRIVER=fake`, the app fails at boot with a clear message. It never serves requests with fakes.
- FR-3: **Fake embedder.**
  - A bag-of-words hashing embedder: lowercase words (Unicode letters and digits), each hashed into one of `documents.embedding_dimensions` buckets, then the vector is L2-normalized.
  - Same text gives the same vector.
  - A question that shares most of its words with a short chunk scores above `chat.retrieval_min_similarity`. A question with no shared words scores near 0.
  - `embedDocuments` returns one vector per text, in order.
- FR-4: **Fake answer generator.**
  - It makes no network call.
  - With passages in the prompt, it streams at least 3 text deltas that quote the first sentence of passage 1 and end with the marker `[1]`.
  - With no passages, it streams a short "not found" sentence and no marker.
  - Its return value is a token count, the same as the real generator.
- FR-5: **`php artisan ai:smoke`.**
  - It uses the container-bound `Embedder` and `AnswerGenerator`.
  - It refuses to run, with a non-zero exit, when `ai.driver` is `fake`.
  - It runs these checks, printing one PASS/FAIL line each:
    - (a) `embedDocuments` with one fixed sentence returns 1 vector of `documents.embedding_dimensions` floats
    - (b) `embedQuery` returns a vector of the same size
    - (c) streaming an answer, built with the existing `PromptBuilder` from one fixed passage and a fixed question, yields non-empty text in more than one delta, or at least one delta plus a token count
    - (d) `CitationParser` finds at least one valid citation in that answer
  - Exit code is 0 only if every check passes.
  - Provider exceptions (`AiProviderMisconfigured`, `AiProviderUnavailable`) are reported as FAIL with their readable message, never with a stack trace or the key.
- FR-6: **`.github/workflows/smoke.yml`.**
  - Runs on a weekly `schedule` and on `workflow_dispatch`, never on `pull_request` or `push`.
  - PHP 8.4 via `setup-php`, `composer install`, `.env` from `.env.example`, `key:generate`, then `php artisan ai:smoke`.
  - `GEMINI_API_KEY` and `GROQ_API_KEY` come from repo secrets. It needs no database.

## Business Rules and Constraints
- The fixed smoke text is non-confidential and lives in code. Nothing from the database or the document store is ever sent (foundations §10.1).
- One smoke run makes 3 provider requests (2 embeddings, 1 answer), far inside both free tiers.
- Pest still never calls real providers. `ai:smoke` is not a test and is not run by Pest, the hooks, or `ci.yml`.

## Acceptance Criteria
- Given `AI_DRIVER` is unset, when the app boots, then `Embedder` resolves to `GeminiEmbedder` and `AnswerGenerator` to `GroqAnswerGenerator`.
- Given `AI_DRIVER=fake` and `APP_ENV=local`, when the app boots, then both contracts resolve to the runtime fakes.
- Given `AI_DRIVER=fake` and `APP_ENV=production`, when the app boots, then it throws a clear error and serves nothing.
- Given `AI_DRIVER=banana`, when the app boots, then it throws an error listing `real` and `fake`.
- Given the fake embedder, when the chunk "The refund window is 30 days." and the question "What is the refund window?" are embedded, then their cosine similarity is above `chat.retrieval_min_similarity`. A question with no shared words scores below it.
- Given the fake generator and a prompt with passages, when streamed, then at least 3 deltas arrive and the joined text ends in `[1]`. With no passages, the text has no marker.
- Given `AI_DRIVER=fake`, when `ai:smoke` runs, then it exits non-zero without calling anything.
- Given faked providers that behave correctly (Pest binds test doubles), when `ai:smoke` runs, then 4 PASS lines are printed and the exit code is 0.
- Given an embedder that returns the wrong dimension, or a generator that throws `AiProviderMisconfigured`, when `ai:smoke` runs, then that check prints FAIL with a readable reason and the exit code is non-zero.
- Given the workflow file, then its only triggers are `schedule` and `workflow_dispatch`.

## Dependencies
- F004 (Embedder contract, embedding dimensions), F006 (AnswerGenerator contract, `PromptBuilder`, `CitationParser`).
- Foundations Part B "Embeddings", "Answer generation".

## Technical Approach
- **Binding:** chosen in `AppServiceProvider::register()` from `config('ai.driver')`. The production guard runs there too, so it fails before any request. `ai.driver` is added to the published `backend/config/ai.php`.
- **Runtime fakes:** under `backend/app/Clients/Fake/` (proposed), next to the real clients. They have no spy or failure-injection API; that stays in `tests/Support/`.
- **Smoke logic:** lives in a service (proposed `App\Services\ProviderSmokeCheck`) that returns a list of check results. The command only prints them and picks the exit code (architecture rules in `CLAUDE.md`: collaborators through the constructor). The command name is `ai:smoke`.
- `.env.example` documents `AI_DRIVER=real`.

## Data and API Impact
- None. No migration, no route, no API change.

## Testing and Verification
- Pest feature tests:
  - driver binding for `real`, `fake`, invalid, and `fake` + production
  - fake embedder similarity properties and determinism
  - fake generator streaming with and without passages
  - `ai:smoke` with Pest's test doubles: all pass, one failing check, and refusing under `fake`
- Arch and PHPStan rules stay green: the fakes and the service import no `Illuminate\Http`.
- By hand, once, with real keys: `docker compose exec -T -w /var/www/backend app php artisan ai:smoke`, with the output shown.
- Checks: Pint, PHPStan, Pest (CLAUDE.md).

## Risks and Open Questions
- Check (d) depends on the real model following the citation instruction. A weekly false alarm is possible. If it flakes, the fix is to make the instructions clearer, not to drop the check (CLAUDE.md: never weaken a check).
- Groq or Gemini may change free-tier limits. Three requests a week is negligible.
