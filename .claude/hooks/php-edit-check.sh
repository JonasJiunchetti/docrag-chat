#!/usr/bin/env bash
# PostToolUse (Edit|Write|MultiEdit): format the edited PHP file with Pint, then run PHPStan on it.
# Exit 2 sends the error back to Claude.
set -euo pipefail

project_dir="${CLAUDE_PROJECT_DIR:-$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)}"
backend_dir="$project_dir/backend"

file_path="$(jq -r '.tool_input.file_path // empty')"

# Act only on PHP files under backend/.
case "$file_path" in
  "$backend_dir"/*.php) ;;
  *) exit 0 ;;
esac

[ -f "$file_path" ] || exit 0

rel="${file_path#"$backend_dir"/}"

run_in_container() {
  docker compose exec -T -w /var/www/backend app "$@"
}

cd "$project_dir"

if ! command -v docker >/dev/null 2>&1; then
  echo "php-edit-check: docker is not installed, cannot check $rel." >&2
  exit 2
fi

if ! docker compose exec -T app true >/dev/null 2>&1; then
  echo "php-edit-check: the app container is not running, cannot check $rel. Start it with 'docker compose up -d'." >&2
  exit 2
fi

if ! pint_output="$(run_in_container vendor/bin/pint "$rel" 2>&1)"; then
  {
    echo "php-edit-check: Pint failed on $rel."
    echo "$pint_output"
  } >&2
  exit 2
fi

if ! phpstan_output="$(run_in_container vendor/bin/phpstan analyse --no-progress --error-format=raw --memory-limit=1G "$rel" 2>&1)"; then
  {
    echo "php-edit-check: PHPStan found errors in $rel. Fix them before continuing."
    echo "$phpstan_output"
  } >&2
  exit 2
fi

exit 0
