#!/usr/bin/env bash
#
# issue-stack.sh — run a footy-knowledge worktree on its own Docker stack, next to the main one.
#
# The main stack (compose project footy-knowledge, volume footy-knowledge-db, Traefik host
# local-footy-knowledge.com, ports 8090/3309) serves the main checkout only. Every worktree the
# footy-* issue skills create gets its own compose project instead, so several issues can be built,
# tested and clicked through at the same time without touching the main stack or each other:
#
#   project   footy-<port>             (containers, images, network, database all carry this name)
#   network   footy-<port>             (not the shared footy-knowledge network, no Traefik)
#   database  volume footy-<port>-db   (migrated and seeded with the prototype content on `up`)
#   app       http://localhost:<port>  (nginx bound to 127.0.0.1; session cookie made plain-http)
#   websocket ws://localhost:<port+30000>  (Reverb bound to 127.0.0.1; the page connects to it, so a stack has its
#                                           own websocket port next to its own http port)
#   state     <worktrees-dir>/.stacks/footy-<port>/  (compose override, container logs, build stamp,
#                                                    runs.log, e2e lock)
#
# It uses the worktree's own docker/compose/docker-compose.local.yml (so a branch that changes the
# stack is tested with its change) plus a generated override for the names, port and cookies.
# The gitignored env files (docker/env/*.env, src/.env, src/.env.testing) are copied from the main
# checkout when the worktree has none. The Reverb app id, key and secret of the stack are generated once into
# state/reverb.env (mode 600, kept until `down`) and passed to php, reverb and queue by the override, so the
# copied main src/.env needs none of the realtime keys.
#
# Usage: issue-stack.sh <command> <worktree-path> <port> [args]
#   up       env files, override, images, composer install, npm ci + build, start, migrate, seed,
#            start reverb and queue (a worktree whose compose file has them), health check. A port above 35535 is
#            refused for such a worktree: the websocket port is the port plus 30000.
#   tree     prints the git tree hash of the worktree's content (tracked files with uncommitted edits,
#            untracked files that are not ignored); equal to HEAD^{tree} once that content is
#            committed. Needs no stack.
#   checks   the production gate's Pest and static run (footy-deploy/scripts/full-suite.sh), not run by the issue
#            skills: Pest (artisan test --parallel), Pint --test, Larastan, vue-tsc, Vite build; prints one line per
#            check, exit 1 on any failure. When the build passes and the tree did not change during it, writes the
#            build stamp (state/build-stamp: tree hash and sha256 of src/public/build/manifest.json).
#   e2e      Playwright against http://localhost:<port>, then artisan e2e:prune. Without args it runs
#            the smoke set and the bundle budget checks (src/e2e, chromium); it is the production gate's
#            browser step, run only by full-suite.sh; issue skills never run it. Extra args go to
#            Playwright. Skipped (exit 0, says so) when the branch has no src/playwright.config.ts.
#            Runs `npm run build` first unless the build stamp matches the current tree and manifest
#            (checks just built this code); removes the stamp either way. One e2e at a time per stack
#            (flock on state/e2e.lock): a second one says it waits, then runs.
#   walk     <steps.json>: the browser walk fallback (browser-walk.md). Runs browser-walk.cjs (next to this script)
#            with node in the e2e service against http://localhost:<port>, on a copy of the steps file in a new
#            run directory state/walk/<date>-<time>-XXXX/, which gets one PNG per step; then artisan e2e:prune.
#            Prints `walk    screenshots: <dir>` and exits with the driver's code (1: a step failed, 2: the walk
#            could not run or the steps file is invalid; browser-walk.md, "Exit codes"). Exit 2 without a
#            readable steps file or without browser-walk.cjs. Takes the same e2e lock as e2e; builds nothing
#            and leaves the build stamp alone.
#   status   the stack's containers
#   compose  any docker compose command against the stack, e.g. `compose logs php`
#   down     stop and remove containers, network, database volume and the project's images, then
#            the state directory
#
# checks, e2e and walk each append one line to state/runs.log:
#   <date -Is> checks tree=<hash> exit=<n>
#   <date -Is> e2e tree=<hash> args=<args> build=built|skipped|failed exit=<n>
#   <date -Is> walk tree=<hash> exit=<n> dir=<run directory>
# build=failed means e2e's own npm run build failed and Playwright did not run (exit=1).
#
# Ports used by the skills (worktree-conventions.md): footy-work-issue / footy-resume-issue
# 10000 + <issue-id>, footy-qa-issue 20000 + <issue-id>.

set -uo pipefail

usage() { sed -n '2,/^$/p' "${BASH_SOURCE[0]}" | sed 's/^# \{0,1\}//'; }

[ $# -ge 3 ] || { usage >&2; exit 2; }
cmd="$1"; wt_arg="$2"; port="$3"; shift 3

if ! { [[ "$port" =~ ^[0-9]+$ ]] && [ "$port" -ge 1024 ] && [ "$port" -le 65535 ]; }; then
  echo "issue-stack: port must be a number from 1024 to 65535, got '$port'" >&2; exit 2
fi
[ -d "$wt_arg" ] || { echo "issue-stack: no directory $wt_arg" >&2; exit 2; }
wt="$(cd "$wt_arg" && pwd -P)"
[ -f "$wt/docker/compose/docker-compose.local.yml" ] \
  || { echo "issue-stack: $wt has no docker/compose/docker-compose.local.yml" >&2; exit 2; }

here="$(cd "$(dirname "$(readlink -f "${BASH_SOURCE[0]}")")" && pwd -P)"
main="$(dirname "$(git -C "$here" rev-parse --path-format=absolute --git-common-dir)")"
[ "$wt" != "$main" ] || { echo "issue-stack: $wt is the main checkout; it has its own stack" >&2; exit 2; }

project="footy-$port"
reverb_port=$((port + 30000))
state="$(dirname "$wt")/.stacks/$project"
override="$state/compose.override.yml"
stamp="$state/build-stamp"

dc() {
  docker compose -p "$project" --project-directory "$wt" \
    -f "$wt/docker/compose/docker-compose.local.yml" -f "$override" "$@"
}

# A worktree older than the realtime services has no reverb in its compose file; an override that adds one without a
# build would break compose.
has_reverb() {
  grep -q '^  reverb:' "$wt/docker/compose/docker-compose.local.yml"
}

# 20 characters of a-z and 0-9, the shape artisan reverb:install writes for the key and the secret.
reverb_secret() { head -c 64 /dev/urandom | base64 -w0 | tr -dc 'A-Za-z0-9' | head -c 32 | tr '[:upper:]' '[:lower:]' | head -c 20; }

# $state/reverb.env: REVERB_APP_ID, REVERB_APP_KEY and REVERB_APP_SECRET, generated once (the shapes artisan
# reverb:install writes) and kept. Never printed.
ensure_reverb_env() {
  local file="$state/reverb.env"
  if [ -f "$file" ] && grep -qE '^REVERB_APP_ID=[0-9]+$' "$file" && grep -qE '^REVERB_APP_KEY=[a-z0-9]+$' "$file" \
     && grep -qE '^REVERB_APP_SECRET=[a-z0-9]+$' "$file"; then
    return 0
  fi
  (
    umask 077
    printf 'REVERB_APP_ID=%s\nREVERB_APP_KEY=%s\nREVERB_APP_SECRET=%s\n' \
      "$(( $(od -An -N4 -tu4 /dev/urandom) % 900000 + 100000 ))" "$(reverb_secret)" "$(reverb_secret)" >"$file"
  )
}

reverb_env_value() { grep "^$1=" "$state/reverb.env" | cut -d= -f2-; }

need_override() {
  [ -f "$override" ] || { echo "issue-stack: $project is not set up for $wt (run: up)" >&2; exit 2; }
}

write_override() {
  mkdir -p "$state/logs/php" "$state/logs/nginx" "$state/logs/mysql"
  local php_realtime="" realtime_services=""
  if has_reverb; then
    ensure_reverb_env
    local realtime_env
    realtime_env="      BROADCAST_CONNECTION: reverb
      REVERB_APP_ID: \"$(reverb_env_value REVERB_APP_ID)\"
      REVERB_APP_KEY: \"$(reverb_env_value REVERB_APP_KEY)\"
      REVERB_APP_SECRET: \"$(reverb_env_value REVERB_APP_SECRET)\"
      REVERB_HOST: reverb
      REVERB_PORT: \"8080\"
      REVERB_SCHEME: http
      REVERB_CLIENT_PORT: \"$reverb_port\""
    php_realtime="
$realtime_env"
    # APP_URL on reverb and queue: its host is the only origin Reverb allows (config/reverb.php).
    realtime_services="
  reverb:
    environment:
      APP_URL: \"http://localhost:$port\"
$realtime_env
    ports: !override
      - \"127.0.0.1:$reverb_port:8080\"
    label_file: !reset []
    volumes:
      - \"$state/logs/php:/var/log/php\"

  queue:
    environment:
      APP_URL: \"http://localhost:$port\"
$realtime_env
    volumes:
      - \"$state/logs/php:/var/log/php\"
"
  fi
  # The Google keys switch "Continue with Google" on (GoogleSignIn::enabled()). Any value works (no smoke spec, budget
  # check or walk step signs in with Google), so the gate and the walk don't depend on the developer's src/.env.
  cat >"$override" <<YAML
# Generated by issue-stack.sh for $wt. Do not edit; \`up\` rewrites it.
networks:
  footy-knowledge:
    name: $project
    external: false

volumes:
  footy-knowledge-db:
    name: $project-db

services:
  nginx:
    ports: !override
      - "127.0.0.1:$port:8080"
    label_file: !reset []
    volumes:
      - "$state/logs/nginx:/var/log/nginx"

  php:
    environment:
      APP_URL: "http://localhost:$port"
      SESSION_DOMAIN: "null"
      SESSION_SECURE_COOKIE: "false"
      SANCTUM_STATEFUL_DOMAINS: "localhost:$port"
      GOOGLE_CLIENT_ID: "e2e-client-id"
      GOOGLE_CLIENT_SECRET: "e2e-client-secret"$php_realtime
    volumes:
      - "$state/logs/php:/var/log/php"
$realtime_services
  artisan:
    volumes:
      - "$state/logs/php:/var/log/php"

  mysql:
    ports: !reset []
    volumes:
      - "$state/logs/mysql:/var/log/mysql"

  mysql-testing:
    volumes:
      - "$state/logs/mysql:/var/log/mysql"

  e2e:
    image: mcr.microsoft.com/playwright:v1.65.1-noble
    profiles: [ "e2e" ]
    user: "1000:1000"
    working_dir: /var/www/html
    init: true
    ipc: host
    network_mode: host
    networks: !reset []
    extra_hosts: !reset []
    environment:
      E2E_BASE_URL: "http://localhost:$port"
      HOME: /tmp
    volumes:
      - "./src:/var/www/html"
    entrypoint: [ 'npx', 'playwright', 'test' ]
YAML
  # The override holds the Reverb secret of the stack.
  chmod 600 "$override"
}

copy_env_files() {
  local f
  for f in docker/env/php.env docker/env/mysql.env docker/env/mysql.testing.env docker/env/artisan.env \
           docker/labels/traefik.labels src/.env src/.env.testing; do
    if [ -e "$wt/$f" ]; then
      continue
    fi
    [ -f "$main/$f" ] || { echo "issue-stack: $main/$f is missing (run init.sh in the main checkout)" >&2; exit 1; }
    cp -p "$main/$f" "$wt/$f"
    echo "copied  $f"
  done
  # The reverb service's labels are reset by the override; the file only has to exist for compose. It comes from the
  # worktree's own example: main has none until it runs init.sh after the merge.
  f=docker/labels/traefik.reverb.labels
  if [ ! -e "$wt/$f" ] && [ -f "$wt/$f.example" ]; then
    cp "$wt/$f.example" "$wt/$f"
    echo "created $f"
  fi
}

step() {
  local name="$1"; shift
  echo "==> $name"
  "$@" || { echo "issue-stack: $name failed" >&2; exit 1; }
}

# The git tree hash of the worktree's content, from a copy of its index (keeps the stat cache), so the
# real index is untouched. Ignored files are left out.
tree_hash() {
  local idx src rc
  idx="$(mktemp)" || return 1
  src="$(git -C "$wt" rev-parse --path-format=absolute --git-path index)" || { rm -f "$idx"; return 1; }
  # -p keeps the index mtime: git trusts a cached entry only when the file is older than the index
  # (racy-clean check), so a fresh mtime would hide a same-second, same-size edit.
  if [ -f "$src" ]; then cp -p "$src" "$idx"; else rm -f "$idx"; fi
  GIT_INDEX_FILE="$idx" git -C "$wt" add -A && GIT_INDEX_FILE="$idx" git -C "$wt" write-tree
  rc=$?
  rm -f "$idx" "$idx.lock"
  return "$rc"
}

# sha256 of the built Vite manifest; fails when there is none.
manifest_sum() {
  local sum
  sum="$(sha256sum "$wt/src/public/build/manifest.json" 2>/dev/null)" || return 1
  printf '%s\n' "${sum%% *}"
}

log_run() {
  printf '%s %s\n' "$(date -Is)" "$*" >>"$state/runs.log"
}

port_free() {
  ! ss -Hltn "sport = :${1:-$port}" 2>/dev/null | grep -q .
}

need_running() {
  dc ps -q nginx 2>/dev/null | grep -q . || { echo "issue-stack: $project is not running (run: up)" >&2; exit 1; }
}

# One e2e or walk at a time per stack: every run ends with e2e:prune, which deletes all @e2e.test accounts.
# The lock (fd 9) is held until this process exits.
take_e2e_lock() {
  exec 9>"$state/e2e.lock"
  if ! flock -n 9; then
    echo "==> waiting for the e2e lock of $project"
    flock 9 || { echo "issue-stack: could not take the e2e lock $state/e2e.lock" >&2; exit 1; }
  fi
}

case "$cmd" in
  up)
    if has_reverb && [ "$reverb_port" -gt 65535 ]; then
      echo "issue-stack: port $port is too high: the websocket port is the port plus 30000 and must stay" \
        "at 65535 or below, so the port can be 35535 at most" >&2
      exit 1
    fi
    if dc ps -q nginx 2>/dev/null | grep -q .; then
      echo "issue-stack: $project already has containers; restarting it on the current code"
    elif ! port_free; then
      echo "issue-stack: port $port is in use by another process" >&2; exit 1
    elif has_reverb && ! port_free "$reverb_port"; then
      echo "issue-stack: port $reverb_port (the websocket port of $port) is in use by another process" >&2; exit 1
    fi
    copy_env_files
    write_override
    step "build images" dc build --quiet
    step "composer install" dc run --rm -T composer install --no-interaction --no-progress
    step "npm ci" dc run --rm -T npm ci --no-audit --no-fund
    step "npm run build" dc run --rm -T npm run build
    step "start" dc up -d --wait nginx
    step "migrate" dc run --rm -T artisan migrate --force
    step "seed" dc run --rm -T artisan db:seed --force
    # After migrate: the cache and jobs tables exist. Recreated every time: queue:work and reverb:start hold the PHP
    # classes they started with, and `up` on a running stack must leave them on the current code (--no-deps: mysql
    # stays up, it is not recreated with them).
    if has_reverb; then
      step "start realtime" dc up -d --wait --no-deps --force-recreate reverb queue
    fi
    for _ in 1 2 3 4 5 6 7 8 9 10; do
      if curl -fsS -o /dev/null "http://localhost:$port/up"; then
        echo "up      $project: http://localhost:$port ($wt)"
        if has_reverb; then
          echo "        websocket ws://localhost:$reverb_port"
        fi
        exit 0
      fi
      sleep 2
    done
    echo "issue-stack: http://localhost:$port/up does not answer" >&2
    exit 1
    ;;

  tree)
    tree_hash
    ;;

  checks)
    need_override
    rm -f "$stamp"
    failed=0
    declare -a results=()
    run_check() {
      local name="$1"; shift
      echo "==> $name"
      if "$@"; then results+=("pass  $name"); return 0; fi
      results+=("FAIL  $name"); failed=1; return 1
    }
    run_check "pest"      dc run --rm -T artisan test --parallel
    run_check "pint"      dc run --rm -T --no-deps --entrypoint ./vendor/bin/pint artisan --test
    run_check "larastan"  dc run --rm -T --no-deps --entrypoint ./vendor/bin/phpstan artisan analyse --memory-limit=1G --no-progress
    run_check "typecheck" dc run --rm -T --no-deps npm run typecheck
    # The stamp says the build in src/public/build is of this tree; e2e then skips its own build.
    tree_before="$(tree_hash)" || tree_before=""
    if run_check "build"  dc run --rm -T --no-deps npm run build; then
      tree_after="$(tree_hash)" || tree_after=""
      if [ -n "$tree_before" ] && [ "$tree_before" = "$tree_after" ] && sum="$(manifest_sum)"; then
        printf '%s %s\n' "$tree_before" "$sum" >"$stamp"
      fi
    fi
    echo
    printf '%s\n' "${results[@]}"
    log_run "checks tree=$tree_before exit=$failed"
    exit "$failed"
    ;;

  e2e)
    need_override
    if [ ! -f "$wt/src/playwright.config.ts" ]; then
      echo "e2e     skipped: $wt has no src/playwright.config.ts"
      exit 0
    fi
    need_running
    take_e2e_lock
    tree="$(tree_hash)" || tree=""
    key=""
    if [ -n "$tree" ] && sum="$(manifest_sum)"; then
      key="$tree $sum"
    fi
    if [ -n "$key" ] && [ -f "$stamp" ] && [ "$(cat "$stamp")" = "$key" ]; then
      echo "==> npm run build skipped: checks built tree ${tree:0:12}"
      build=skipped
    else
      build=built
      echo "==> npm run build"
      if ! dc run --rm -T --no-deps npm run build; then
        rm -f "$stamp"
        echo "issue-stack: npm run build failed" >&2
        log_run "e2e tree=$tree args=$* build=failed exit=1"
        exit 1
      fi
    fi
    rm -f "$stamp"
    dc run --rm -T e2e "$@"
    code=$?
    dc run --rm -T artisan e2e:prune || echo "issue-stack: e2e:prune failed" >&2
    log_run "e2e tree=$tree args=$* build=$build exit=$code"
    exit "$code"
    ;;

  walk)
    if [ $# -ne 1 ]; then
      echo "issue-stack: walk takes one steps file: walk <worktree> <port> <steps.json>" >&2; exit 2
    fi
    steps="$1"
    if [ ! -f "$steps" ] || [ ! -r "$steps" ]; then
      echo "issue-stack: <steps.json> $steps is not a readable file" >&2; exit 2
    fi
    need_override
    driver="$here/browser-walk.cjs"
    [ -f "$driver" ] || { echo "issue-stack: the walk driver $driver is missing" >&2; exit 2; }
    need_running
    take_e2e_lock
    tree="$(tree_hash)" || tree=""
    mkdir -p "$state/walk" || exit 1
    run_dir="$(mktemp -d "$state/walk/$(date +%Y%m%d-%H%M%S)-XXXX")" \
      || { echo "issue-stack: could not create a run directory in $state/walk" >&2; exit 1; }
    cp "$steps" "$run_dir/steps.json" || exit 1
    dc run --rm -T -v "$driver:/walk/browser-walk.cjs:ro" -v "$run_dir:/walk/run" --entrypoint node \
      e2e /walk/browser-walk.cjs /walk/run/steps.json /walk/run
    code=$?
    dc run --rm -T artisan e2e:prune || echo "issue-stack: e2e:prune failed" >&2
    log_run "walk tree=$tree exit=$code dir=$run_dir"
    echo "walk    screenshots: $run_dir"
    exit "$code"
    ;;

  status)
    need_override
    dc ps
    ;;

  compose)
    need_override
    dc "$@"
    ;;

  down)
    if [ -f "$override" ]; then
      dc --profile e2e down --volumes --remove-orphans --rmi local
    fi
    rm -rf "$state"
    echo "down    $project"
    ;;

  *)
    usage >&2; exit 2 ;;
esac
