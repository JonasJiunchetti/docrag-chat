Read docs/foundations.md before any planning or implementation; its locked decisions are immutable.

## Checks

Run from the repo root; PHP tooling only exists inside the `app` container.

- Format: `docker compose exec -T -w /var/www/backend app vendor/bin/pint --test` (drop `--test` to fix in place)
- Static analysis: `docker compose exec -T -w /var/www/backend app vendor/bin/phpstan analyse --no-progress --memory-limit=1G`
- Tests: `docker compose exec -T -w /var/www/backend app vendor/bin/pest` (includes the arch tests and the PHPStan rule tests)

Claude Code hooks in `.claude/hooks/` run Pint and PHPStan on each edited PHP file and Pest when you stop. A failure there is a real failure: fix it.

## Architecture rules

Controllers handle HTTP only: validate with a Form Request, call a service, return a response. Services hold the business logic and never import `Illuminate\Http`. Repositories are the only classes that query the database. Collaborators come in through the constructor, never as method arguments. Pint keeps method arguments that fit on one line on one line, so do not wrap them by hand. Arch tests and custom PHPStan rules enforce all of this.

## Definition of done

- Pint, PHPStan and Pest are all green, and you have shown their real output.
- Never weaken a check: do not lower a threshold, add a baseline, add an ignore, or skip or delete a test to get green.
- Secrets come from the environment; tests use fakes and never call real external services.
