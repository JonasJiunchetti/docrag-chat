# Build Part 2 — Weeks 5–7: deployment, auto-fix, auto-merge for low risk

You are extending the workflow built in Part 1 (read `docs/build/part-1-summary.md` and `CLAUDE.md` first). I will validate, not write code. Work through the weeks in order. Each week ends with a PR and a report; then you stop and wait for me to reply "continue".

Fill in before starting:
- **Hosting target:** `________` (for example: a VPS reached over SSH, Railway, or Fly.io)
- **Staging URL:** `________`  **Production URL:** `________`

## Working rules (same as Part 1)

- One branch and one PR per week. "Done" means every check is green, with the real command output pasted into the report.
- Never weaken a check, lower a threshold or skip a test to get green. If a check looks wrong, stop and explain it to me.
- Secrets live only in GitHub environment secrets or the host's secret store. Give me the exact steps for any secret I need to add.
- At the start of each week, post a short plan and carry on. At the end, write `docs/build/week-N-report.md` (what was built, each config explained in plain words, commands with their real output, exit-check results, decisions, anything not done), open the PR and stop.
- Copy every reusable piece into the matching `workflow-kit` preset at the end of each week.

## Step 0 — Entry gate (before Week 5)

Run `scripts/metrics.sh` over the last 4 weeks and the latest mutation report. Compare them to the gate:

- Revert rate under 1%
- First-try CI pass rate at 80% or more
- No hook false alarms in the last 2 weeks (check `docs/agent-mistakes.md` and recent hook logs)
- Mutation score of 70% or more on services

Post a table of the metric, its target and its actual value. **If any value misses its target, stop. List the weakest areas and suggest the work that would fix them; don't start Week 5.**

## Week 5 — Deployment

1. A production Dockerfile: Laravel and the built React SPA in one image, served by Nginx with PHP-FPM, plus a queue worker process for the ingestion job. Use a multi-stage build so dev tools stay out of the final image. Add a health-check endpoint.
2. CI on every merge to `main`: build the image, tag it with the commit SHA, push it to GitHub Container Registry, then deploy to the staging environment on the hosting target.
3. Production deploy: a manual `workflow_dispatch` workflow that uses a GitHub environment requiring my approval, and deploys an image tag that already passed staging. It never deploys automatically.
4. Migrations:
   - Run them in the deploy step.
   - Add a CI check that flags destructive migrations (dropping or renaming columns or tables) and requires the `risk:high` label.
   - Document the add-first, remove-later pattern in `CONTRIBUTING.md`.
5. After each staging deploy, run the Playwright smoke tests against the staging URL. If they fail, redeploy the previous image tag automatically and mark the workflow as failed.
6. `docs/runbook.md`: how to deploy, how to roll back by hand, where logs are, and how to rotate secrets.

Exit check: merge a deliberately broken build (for example, the chat endpoint returns 500). Show the smoke test failing, staging rolling back to the previous tag, and the app healthy again. Then revert the breakage.

## Week 6 — Auto-fix on CI

1. Turn on Claude auto-fix for failed PR checks, using the current official Claude Code GitHub integration. Read its docs first. Use a built-in auto-fix setting if one exists; otherwise build a workflow that runs when CI fails on a PR.
2. Limits:
   - At most 2 fix attempts per PR, tracked by commits or labels.
   - After that, add a `needs-human` label and comment with what failed.
   - Never auto-fix PRs labelled `risk:high`.
3. Protect the checks themselves with a CI job (`guard-checks`) that fails if a commit made by the auto-fix bot changes any of: `tests/`, `web/src/**/*.test.*`, `.github/`, `.claude/`, `phpstan.neon*`, `pint.json`, ESLint, dependency-cruiser or Playwright configs, or `CLAUDE.md`. Make it a required check.
4. Add to the metrics script: share of red PRs fixed by auto-fix without me, and auto-fix commits later reverted.

Exit check: open a test PR with a real type error. Show auto-fix correcting it. Then open a second PR where the easy "fix" would be editing a test; show `guard-checks` blocking that fix and the PR getting `needs-human`.

## Week 7 — Auto-merge for low risk

1. A `risk-label` CI job that sets the risk label from the changed file paths and diff size. The PR author or agent can't set or override it: the job overwrites any manual label except one I set.
   - **Low:** only docs (`*.md`, `docs/`), UI text or styles, test-only additions, or Dependabot patch updates, *and* under 150 changed lines.
   - **High:** migrations, anything under auth or Sanctum config, `config/`, `.env.example`, `.github/`, `.claude/`, Docker or deploy files, and major dependency updates.
   - **Normal:** everything else.
   - Keep the path rules in one file (`.github/risk-rules.yml`) so I can edit them.
2. Auto-merge using GitHub's auto-merge, enabled by a workflow only when the label is `risk:low`, every required check is green, and the Claude review left no comment marked blocking.
3. Kill switch: a repository variable `AUTO_MERGE_ENABLED`. When it's `false`, nothing auto-merges. Document how to flip it in `docs/runbook.md`.
4. A morning digest: a scheduled workflow that opens or updates one issue listing yesterday's auto-merged PRs (title, link, lines changed), so I can skim them in 5 minutes.
5. Add the auto-merge count and revert rate for auto-merged PRs to the metrics script.

Exit check:
- A docs-only PR gets `risk:low` and merges by itself.
- A PR touching a migration gets `risk:high` and doesn't.
- With `AUTO_MERGE_ENABLED=false`, the docs PR doesn't merge.

## When Part 2 is done

Write `docs/build/part-2-summary.md` with: the deploy flow (one short numbered list), the risk rules, the auto-fix limits, the kill switch location, the new metrics, and anything left undone.
