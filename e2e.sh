#!/usr/bin/env bash
# Browser tests (src/e2e, Playwright) against the running local app at https://local-footy-knowledge.com.
#
# Builds the frontend, runs every spec in the Playwright projects chromium and mobile (reduced motion) and motion
# (motion on), then deletes the accounts the tests created (artisan e2e:prune) whatever the result. Exit code is
# Playwright's.
#
# Needs: the stack up (./init.sh) and Traefik routing local-footy-knowledge.com.
# Usage: ./e2e.sh [playwright args]     e.g. ./e2e.sh e2e/auth.spec.ts --project=chromium
# Report: src/storage/e2e/report/index.html (traces and screenshots of failures in src/storage/e2e/results/).
set -uo pipefail
cd "$(dirname "$0")"

docker compose run --rm -T npm run build >/dev/null || { echo "e2e: frontend build failed" >&2; exit 1; }

docker compose run --rm -T e2e "$@"
code=$?

docker compose run --rm -T artisan e2e:prune
exit "$code"
