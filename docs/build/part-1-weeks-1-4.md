# Build Part 1 — Weeks 1–4: checks, hooks, CI, reusable kit, deeper verification

You are building a development workflow for me. I will not write this code; I will validate it. Work through the four weeks below in order. Each week ends with a pull request and a report, then you stop and wait for me to reply "continue" before starting the next week.

## Context

- I'm a junior developer. PHP/Laravel is my main stack; I'm learning TypeScript and Python. Write every report so I can understand and verify it: for each tool or config you add, one or two plain sentences on what it does and why.
- Two repositories, side by side in the current folder:
  - `docrag/`: a RAG chat over internal documentation. Laravel API in `api/`, React + Vite + TypeScript SPA in `web/`, auth with Laravel Sanctum (SPA cookie auth) + Breeze API. No Vite dev proxy; Nginx serves the app.
  - `workflow-kit/`: created in Week 3. Reusable presets so my next project (Python or TypeScript) starts with this same workflow.
- If `docrag/` already exists, inspect it first and keep what's there, including any existing folder names, `.claude/` hooks (I have hooks that block `rm`, `DROP TABLE` and docker compose commands) and SDD commands in `.claude/commands/`. Integrate them; don't replace them.
- Laravel architecture rules (these become automated checks):
  - Controllers handle HTTP only: validate input (Form Requests), call a service, return a response.
  - Services hold business logic.
  - Repositories are the only classes that run database queries.
  - Dependencies are injected through constructors only, never as method arguments.
  - Formatting: when a call or signature's arguments fit, keep them on one line (Pint `method_argument_space` with `on_multiline: ensure_single_line`).

## Working rules

- One branch and one PR per week (`week-1-php-checks`, and so on), with small focused commits.
- "Done" means every check is green and you show the actual command output in the report. Don't summarise output; paste it.
- Never weaken a check, lower a threshold, add a baseline entry or skip a test to get green. If a check looks wrong, stop and explain it to me.
- Never commit secrets. Anything needing an API key reads it from the environment, with a fake implementation for tests and CI.
- At the start of each week, post a short plan (5–10 lines) and then carry on without waiting, unless something is irreversible or genuinely ambiguous.
- At the end of each week, write `docs/build/week-N-report.md` in docrag (in workflow-kit for Week 3) containing: what you built; each config explained in plain words; the commands you ran with their real output; the results of the planted-bug exit check; decisions you made and why; anything you couldn't do. Then open the PR and stop.

## Week 1 — Safety layer, PHP checks, first CI

1. Set up the monorepo (if new): a fresh Laravel app in `api/` with Sanctum, pushed to GitHub with `gh`.
2. In `.claude/settings.json`, add deny rules for irreversible actions: reading `.env*` files, `git reset --hard`, `git clean`, `git push --force`, `rm -rf`. Keep my existing block hooks. Use the current Claude Code permission syntax.
3. Write `CLAUDE.md`, under 40 lines. Include only what can't be learned by reading the code: the commands that run each check, the architecture rules above in one short paragraph, and the definition of done. Don't restate the stack or folder layout. Don't use capitalised emphasis (IMPORTANT, NEVER).
4. Install Pint (with the formatting rule above) and Larastan at level 5.
5. Install Pest. Write one feature test, then `arch()` tests for the architecture rules: controllers don't use `DB` or Eloquent models; services don't depend on `Illuminate\Http`; only repositories query; no `dd`, `dump` or `ray`. For constructor-only injection, add a check if one is feasible (a Pest arch rule or a small custom PHPStan rule); otherwise explain why in the report.
6. Hooks (shell scripts in `.claude/hooks/`, registered in settings):
   - PostToolUse on Edit and Write: for `.php` files, run Pint and PHPStan on that file.
   - Stop: run Pest, including the arch tests.
   - On failure, write the error to stderr and exit with code 2, so Claude is sent back to fix it. The Stop hook checks `stop_hook_active` so it can't loop forever.
7. CI: `.github/workflows/ci.yml` with a `php` job that runs setup-php, `composer install`, `pint --test`, PHPStan and Pest. Turn on branch protection for `main` so the `php` job must pass (`gh api`). If you lack permission, give me the exact command to run.

Exit check (put the results in the report): on a scratch branch, put a database query inside a controller. Show the hook blocking it, and show CI failing on a draft PR. Then delete the scratch branch.

## Week 2 — TypeScript checks

1. React + Vite + TypeScript in `web/`, with `strict` and `noUncheckedIndexedAccess` on.
2. ESLint flat config with type-aware typescript-eslint, plus Prettier. Include at least `no-explicit-any`, `no-floating-promises` and `no-misused-promises`.
3. Vitest + Testing Library: one component test, and one test of the API client against a mocked response.
4. dependency-cruiser: components never import the API client or call `fetch` directly (only through hooks or services); no circular imports.
5. Rewrite the edit hook as one dispatcher script that routes by file extension: `.php` to Pint + PHPStan, `.ts`/`.tsx` to Prettier + ESLint on that file. Add `tsc --noEmit`, Vitest and depcruise to the Stop hook. Use exit code 2 on failure.
6. Add a `web` CI job in parallel with `php`: `npm ci`, lint, `tsc --noEmit`, `vitest run`, depcruise. Add it to branch protection. Report how long the full CI run takes (target: under 5 minutes).

Exit check: add an `any`, and a component that calls `fetch` directly. Both should be blocked, in the hook and in CI.

## Week 3 — Reusable kit + Python preset

1. Create the `workflow-kit/` repo with `presets/php/`, `presets/ts/` and `presets/python/`. Also `hooks/` (deny rules and the dispatcher, with a branch per language), `templates/` (CLAUDE.md, PR template) and an `install.sh` that copies chosen presets into a project (`./install.sh php ts` or `./install.sh python`). Move docrag's configs, hooks and CI jobs into the PHP and TS presets, generalised so they aren't docrag-specific.
2. Build the Python preset on a small sample project in `workflow-kit/examples/python-chunker/`: a CLI made with uv that splits markdown into chunks (chunk size, overlap), with layers `domain/`, `services/` and `adapters/`.
   - Ruff for lint and format (rule sets `E, F, I, B, UP, SIM`), mypy `--strict`, pytest with coverage. Write the chunker tests first: chunk size, overlap, empty file, a file smaller than one chunk.
   - An import-linter contract: `domain` imports nothing from `services` or `adapters`; `services` doesn't import `adapters` directly.
   - A `.py` branch in the dispatcher (`ruff format`, `ruff check`, mypy on the file); pytest and `lint-imports` in the Stop hook.
   - A CI job: setup-uv, `uv sync`, ruff check, `ruff format --check`, mypy, pytest, `lint-imports`.
3. Fresh-install test: create two empty throwaway projects (one TypeScript, one Python), run `install.sh` on each, and get CI green. Report how long each took and what you had to fix in the kit.
4. Add path filters to docrag's CI so each job runs only when its folder (or the CI config) changes.

Exit check: in the Python sample, import an adapter inside `domain`. import-linter should block it, in the hook and in CI.

## Week 4 — Deeper verification, review, metrics, first real feature

1. Mutation testing in a separate weekly workflow (scheduled, and also runnable by hand), not on every PR: Pest `--mutate` on services, and StrykerJS on web services and hooks. Add mutmut to the kit's Python preset. Report the first scores and list the surviving mutants. Then write the tests that kill them and report the new score.
2. Playwright end-to-end smoke tests (1–3): log in, upload a document, ask a question. Run them on pushes to `main` and on PRs labelled `risk:high`.
3. Dependency audits: `composer audit` and `npm audit --audit-level=high` in CI, `pip-audit` in the Python preset, and Dependabot config.
4. Review and risk:
   - A PR template with a risk field (low, normal, high) and an evidence section (check output, a screenshot for UI changes).
   - Claude review on every PR in a fresh context, using the current official Claude Code GitHub integration. It comments only; it never blocks a merge. If an `ANTHROPIC_API_KEY` repository secret is needed, tell me the exact steps.
   - Document the review rule in `CONTRIBUTING.md`: low risk = read the evidence; normal = evidence plus a skim of the diff; high (auth, migrations, deleting data, payments) = I read every line.
5. Metrics:
   - `scripts/metrics.sh`, using `gh`, writes `docs/metrics/YYYY-WW.md` with PRs merged, reverts (revert rate), PRs green on their first CI run (first-try pass rate), median changed lines per PR, and median CI duration.
   - A weekly workflow that runs it and opens a PR with the file.
   - `docs/agent-mistakes.md` with the columns: date, mistake, times seen, rule added.
6. First real feature, built through the workflow. Use my SDD commands in `.claude/commands/` if they exist; otherwise write a short PRD in `docs/specs/` and a task list. **Stop and wait for me to approve the acceptance criteria before writing any code.** The feature: upload a markdown document; a Laravel queued job chunks it and creates embeddings through a provider interface (a fake provider for tests and CI, a real one configured by env); the chat answers questions with a citation to the source chunk. Explain your choice of vector storage in the report. Each task is one small PR with all checks green.
7. Copy every new config, hook and rule from this week into the matching `workflow-kit` presets.

Exit check: deliberately weaken one service test so a mutant survives, and show the mutation report catching it. Then restore the test.

## When Part 1 is done

Write `docs/build/part-1-summary.md` with: a table of every check (language, tool, where it runs: hook, CI or weekly); the final CI time; the first metrics file; the mutation scores; and a list of anything left undone.
