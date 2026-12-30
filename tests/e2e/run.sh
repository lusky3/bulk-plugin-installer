#!/usr/bin/env bash
# Starts WordPress Playground with this plugin mounted and runs the E2E suite.
# Usage: tests/e2e/run.sh [php-version] [wp-version] [port]
set -euo pipefail
PHP_VERSION="${1:-8.4}"
WP_VERSION="${2:-7.0}"
PORT="${3:-9400}"
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
LOG="$(mktemp)"
UPLOADS="$(mktemp -d)"
export BPI_E2E_UPLOADS="$UPLOADS"

npx --yes @wp-playground/cli@3.1.72 server \
  --php="$PHP_VERSION" --wp="$WP_VERSION" --login --port="$PORT" ${BPI_E2E_WORKERS:+--workers="$BPI_E2E_WORKERS"} \
  --blueprint="$ROOT/tests/e2e/blueprint.json" \
  --mount="$UPLOADS:/wordpress/wp-content/uploads" \
  --mount="$ROOT/tests/e2e/mu:/wordpress/wp-content/mu-plugins" \
  --mount="$ROOT:/wordpress/wp-content/plugins/bulk-plugin-installer" >"$LOG" 2>&1 &
PID=$!
cleanup() {
  pkill -P "$PID" 2>/dev/null || true
  kill "$PID" 2>/dev/null || true
  wait "$PID" 2>/dev/null || true
  # The server child can outlive the npx wrapper and keep the port.
  fuser -k "$PORT/tcp" >/dev/null 2>&1 || true
}
trap cleanup EXIT

for _ in $(seq 120); do
  if curl -fsS -o /dev/null "http://127.0.0.1:$PORT/wp-login.php" 2>/dev/null; then READY=1; break; fi
  sleep 1
done
if [ -z "${READY:-}" ]; then echo "Playground did not start"; cat "$LOG"; exit 1; fi

node "$ROOT/tests/e2e/e2e.mjs" "http://127.0.0.1:$PORT" || { echo "--- playground log"; tail -40 "$LOG"; exit 1; }
