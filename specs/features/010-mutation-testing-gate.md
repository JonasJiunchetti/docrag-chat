# F010: Mutation testing gate

> **Withdrawn 2026-12-10.** Owner decision: mutation testing was removed from the project (foundations §13). The tests added under this spec stay; the workflow and `covers()` scope are gone. Kept for history.

## Status
done

## Source
- Small feature: "tighten checks before more product work", owner decisions of 2026-12-07 recorded in [foundations §10.1](../../docs/foundations.md) ("Mutation testing") and §0 rows 18 and 21.

## Objective
Prove that the unit tests of the core domain logic actually assert behavior, not just execute lines, and stop any PR that makes them weaker.

## Scope
- Included:
  - `covers()` declarations on the tests of the core classes
  - tests added where the first run shows surviving mutants that matter
  - the `mutation` job in `.github/workflows/ci.yml`
  - the measured `--min` value
  - a README line on running it locally
- Excluded:
  - mutating controllers, repositories, jobs or clients
  - `--everything`
  - coverage-percentage gates

## Requirements
- FR-1: Every class below is the target of at least one `covers()` (or `mutates()`) in its tests:
  - `App\Services\Processing\Chunker`
  - `App\Services\Chat\CitationParser`
  - `App\Services\Chat\PromptBuilder`
  - `App\Services\PassageRetriever`
  - `App\Services\Processing\TextExtractors`
  - `App\Services\Processing\PlainTextExtractor`
  - `App\Services\Processing\DocxExtractor`
  - `App\Services\Processing\PdfExtractor`
- FR-2: `vendor/bin/pest --mutate --parallel --min=<N>` runs in the `app` container (pcov is already in the `dev` image) and in CI.
- FR-3: CI job `mutation` in `ci.yml`:
  - triggers: same as `php`
  - same Postgres service and setup as `php`, but `coverage: pcov`
  - runs FR-2
  - fails the PR below N
- FR-4: N is the integer part of the score from the first full run, after the tests added under FR-5. The exact score and N are recorded in this spec's implementation notes.
- FR-5: For each surviving mutant on the first run, either add or sharpen a test that kills it, or list it in the implementation notes as equivalent (the mutated code behaves the same) with a one-line reason. Do not pick N low to leave room.

## Business Rules and Constraints
- N only goes up. Lowering it, removing a `covers()`, or skipping the job counts as weakening a check (CLAUDE.md).
- Making the `mutation` job a required check is a GitHub branch-protection setting the owner changes by hand (foundations §0 row 21).

## Acceptance Criteria
- Given the classes in FR-1, when `pest --mutate` runs, then each appears in the mutation report.
- Given a PR that deletes an assertion from `CitationParserTest` so a mutant survives and the score drops below N, when CI runs, then `mutation` fails.
- Given the main branch, when CI runs, then `mutation` passes with a score of at least N.
- Given the implementation notes, then they show the first measured score, N, and every equivalent mutant with its reason.

## Dependencies
- F004 and F005/F006, for the classes under test.
- Foundations §10.1 "Mutation testing".

## Technical Approach
- Pest 4 mutation testing needs Xdebug 3 or PCOV. The `dev` image already installs pcov (`docker/app/Dockerfile`, `dev` stage), and CI's `mutation` job sets `coverage: pcov`. The `php` job stays at `coverage: none`, so it doesn't slow down.
- `covers()` goes in the existing `tests/Unit/**` files. Where a class is only exercised by feature tests (for example the extractors through `ProcessDocumentTest`), add the `covers()` there or add a focused unit test, whichever kills more mutants.
- `--parallel` keeps the job short. Expected runtime: a few minutes.

## Data and API Impact
- None.

## Testing and Verification
- Local: `docker compose exec -T -w /var/www/backend app vendor/bin/pest --mutate --parallel --min=<N>`, with the output shown.
- Prove the gate works: temporarily remove one assertion and show `mutation` failing locally. Do not commit that change.
- Checks: Pint, PHPStan, Pest (CLAUDE.md).

## Risks and Open Questions
- Mutants in the PDF and DOCX extractors depend on fixture files and system tools (`pdftotext`). If they are slow or noisy, keep them in scope and improve the fixtures. Don't drop them.

## Implementation notes

- First measured score (before the new tests, `covers()` added): 67.29% (376 mutants: 244 tested, 9 timeout, 107 untested, 16 uncovered).
- Score after the new tests: 91.76% (30 untested, 1 uncovered, 7 timeout, 338 tested). N = 91 (integer part). Three runs on the final tests gave 91.76%, 91.76% and 92.02%: timeouts count as killed and vary by 1 to 3 between runs, which moves the score by under 1 point, and 91 stays below all of them.
- Per class (killed / total): `Chunker` 141/154, `CitationParser` 43/43, `PromptBuilder` 57/65 (3 of them timeouts, counted as killed), `PassageRetriever` 25/32, `PdfExtractor` 27/30, `PlainTextExtractor` 7/7, `DocxExtractor` 45/45. `TextExtractors` has no mutable code (a `match` that returns objects), so it is listed in `covers()` but produces no mutant.
- Command (pcov is installed but disabled in the dev image, so the run enables it through an extra ini directory; `php -d pcov.enabled=1 ... --parallel` and `--passthru-php` do not work, see README):

  ```bash
  docker compose exec -T app sh -c 'mkdir -p /tmp/pcov-on && echo pcov.enabled=1 > /tmp/pcov-on/pcov.ini'
  docker compose exec -T -w /var/www/backend -e PHP_INI_SCAN_DIR=/usr/local/etc/php/conf.d:/tmp/pcov-on app vendor/bin/pest --mutate --parallel --min=91
  ```

- Gate proof: no single assertion removal drops the score below 91 (tests overlap on purpose; removing the assertions of one test at a time gave 91.49% to 92.55%). Removing every assertion in `CitationParserTest` gave 80.32% and `FAIL Mutation score below expected: 80.3 %. Minimum: 91.0 %.` with exit code 1. The file was restored afterwards.

### Survivors left, all equivalent (the mutated code behaves the same) or not killable

`Chunker`
- L20 `(int)` removed on the two config reads: `new self(...)` has `int` parameters and PHP coerces numeric strings (the config values are numeric), so nothing changes.
- L29 `''` removed from the `str_replace` replacement list: a missing replacement is treated as `''`.
- L32 `[0]` to `[-1]` or `[1]`: `$pageStarts[0]` is only ever read as `<= $start` after `$page` has advanced past it, or never read; the first page start never changes a page number.
- L36 `$found + 1` to `$found + 0`: `$start` never equals the form feed offset (it was turned into a newline and `strspn` skips it), so `<= $start` gives the same answer.
- L45 `$page = 0` to `-1`: the first loop iteration moves it to 0 because `$pageStarts[0] <= $start`.
- L47 `<` to `<=` and L50 `>=` to `>`: with `$start === $length` the loop would run once more, `end()` returns `$length`, the content is empty and `$end >= $length` breaks; no chunk is added.
- L51 `break` to `continue`: `$start >= $length` makes the `while` condition false, so the loop ends the same way.
- L121 `$start + 1` to `+ 0`, L128 `+ 1` to `+ 0` and `- 1`: `$text[$start]` is never whitespace here, so the word-snapping loop walks to the same position; the outer `max` is redundant for the same reason.

`PdfExtractor`
- L17 `['-enc UTF-8']` to `[]`: constant declaration, reported UNCOVERED by pcov; poppler already defaults to UTF-8 in this image, so no input tells them apart.
- L37 `-f {page}` or `...OPTIONS` removed: the loop asks for page 1 to N and stops at the first non-empty answer, which is the same page as asking for page N alone.

`PromptBuilder`
- L37, L78, L98 (two) `(int)` removed and L81 `(string)` removed: PHP coerces numeric strings, and `preg_replace` returns a string for a string subject, so nothing changes.
- L35 `(int)` removed and `max(0, ...)` to `max(-1, ...)`: same result for every non-negative configuration.
- L35 `max(0, ...)` to `max(1, ...)`: differs only for `chat.history_turns = 0`. Today `0` keeps the whole history (`array_slice($x, -0)` is `array_slice($x, 0)`), which looks like a bug; a test would have to assert that behaviour, so it was left alone and reported (not fixed, outside this feature).

`PassageRetriever`
- L39 `(float)` removed and L40 `(int)` removed: the config values are numeric strings or numbers and are compared or passed on with coercion.
- L54 `(int)`, `round` to `floor`/`ceil`, `1000000` to `999999`/`1000001`: the elapsed time in milliseconds depends on the clock; the tests only assert that it is an integer in a sane range, because an exact value would make the tests flaky.
