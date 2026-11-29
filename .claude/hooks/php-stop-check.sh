#!/usr/bin/env bash
# Stop: run the whole Pest suite (feature, unit, arch and PHPStan rule tests).
# Exit 2 sends the failure back to Claude.
set -euo pipefail

project_dir="${CLAUDE_PROJECT_DIR:-$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)}"

# Already continuing because of a previous Stop block: do not loop.
if [ "$(jq -r '.stop_hook_active // false')" = "true" ]; then
  exit 0
fi

cd "$project_dir"

if ! command -v docker >/dev/null 2>&1; then
  echo "php-stop-check: docker is not installed, cannot run Pest." >&2
  exit 2
fi

if ! docker compose exec -T app true >/dev/null 2>&1; then
  echo "php-stop-check: the app container is not running, cannot run Pest. Start it with 'docker compose up -d'." >&2
  exit 2
fi

if ! pest_output="$(docker compose exec -T -w /var/www/backend app vendor/bin/pest --colors=never 2>&1)"; then
  {
    echo "php-stop-check: Pest failed. Fix the failures below before finishing."
    echo "$pest_output" | tail -n 40
  } >&2
  exit 2
fi

exit 0
