# Build Part 3 — Week 8: parallel agents + retro

You are extending the workflow from Parts 1 and 2. Read `CLAUDE.md`, `docs/build/part-1-summary.md` and `docs/build/part-2-summary.md` first. I will validate, not write code. This part has two checkpoints where you stop and wait for me to reply "continue".

## Working rules (same as before)

- One branch and PR for the setup work. "Done" means checks are green, with the real command output pasted into the report.
- Never weaken a check or a risk rule to get green. If something looks wrong, stop and explain it.
- Copy everything reusable into `workflow-kit` (agent definitions, commands, scripts).

## Step 1 — Coordinator and worker agents

1. Define two subagents in `.claude/agents/`, using the current Claude Code subagent format:
   - **`coordinator`:** reads a PRD in `docs/specs/` and splits it into tasks in `docs/specs/<feature>/tasks.md`. It assigns each task to a worker, then checks the results (CI status, report evidence) and writes a status summary. It writes no code: its tool access excludes Edit and Write on source files and allows only the task and status files. It never merges.
   - **`worker`:** implements exactly one task on its own branch in its own git worktree, under all existing hooks, and opens one PR with the evidence section filled in.
2. Task format in `tasks.md` (each task):
   - id
   - title
   - acceptance criteria
   - **files it may touch** (an explicit list or glob)
   - dependencies on other task ids
   - expected risk level

   Two tasks that run in parallel must not share files. The coordinator checks this before starting workers; if tasks overlap, they run in order instead.
3. `scripts/worktree.sh` creates, lists and removes worktrees per task (`../docrag-wt/<task-id>`), and removes them once their PR is merged or closed.
4. A `/coordinate <prd-path> [max-parallel]` command in `.claude/commands/` that runs the coordinator. Default parallelism is 2.
5. A CI check (`scope-check`) that fails a PR if it changes files outside its task's allowed list. The PR body names the task id, and the check reads `tasks.md`.
6. If Claude Code Projects (coordinator + cloud threads) is available on my plan, document in `docs/runbook.md` how to run the same flow there. Keep the worktree flow as the default that always works.

Write `docs/build/week-8-report.md` (what was built, each piece explained in plain words, command output). Open the PR and **stop: checkpoint 1**.

## Step 2 — Trial run with 2, then 3 parallel workers

After I reply "continue":

1. Write a small PRD for a real docrag improvement with 4–6 independent tasks. Suggestions: a document list page with delete, search over document titles, a re-index button, and a chunk preview. **Stop and wait for me to approve the PRD and acceptance criteria before any worker starts.**
2. Run `/coordinate` with max-parallel 2. Once those PRs are merged, run the remaining tasks with max-parallel 3.
3. Record per run: wall-clock time, merge conflicts, `scope-check` failures, CI queue time, auto-fix attempts, PRs that needed me, and how many low-risk PRs auto-merged.

Add the results to the week 8 report and **stop: checkpoint 2**.

## Step 3 — Retro (after checkpoint 2)

Write `docs/build/retro-month-2.md` with:

1. **Month 1 vs month 2:** a table with revert rate, first-try CI pass rate, median PR size, median CI time, mutation score, auto-fix success rate, auto-merge count, and bugs that reached production.
2. **Gate decision:** if the revert rate in month 2 went above 1%, set `AUTO_MERGE_ENABLED=false` and state that auto-merge is off until the Week 7 gate is met again. Otherwise say it stays on.
3. **Hooks and rules that caught nothing in 8 weeks:** list them with how much time each adds, and recommend keep or remove. Don't remove them yourself; I decide.
4. **Every rule added from `docs/agent-mistakes.md`:** confirm each one exists in the `workflow-kit` presets.
5. **CLAUDE.md audit:** list lines that restate things readable from the code, or that conflict with each other, and propose removals. I'll also run `/doctor prompt-audit` myself.
6. **Still human:** confirm which steps still need me (specs, risk rules, production deploy approval, high-risk merges, deciding new rules), and whether anything else should move to that list.
