#!/usr/bin/env bats
# .claude/skills/_shared/issue-stack.sh (tree, checks, e2e) against a fixture repository with a linked worktree, with
# docker stubbed (helpers.bash): the build stamp that lets `e2e` skip the build `checks` just made, runs.log and the
# per-stack e2e lock.

load helpers

SCRIPT="$REPO_ROOT/.claude/skills/_shared/issue-stack.sh"
PORT=12345

setup() {
    helpers_setup
    REAL_SLEEP="$(PATH=/usr/bin:/bin command -v sleep)"
    make_worktree
    STATE="$(cd "$BATS_TEST_TMPDIR" && pwd -P)/.stacks/footy-$PORT"
    mkdir -p "$STATE"
    : > "$STATE/compose.override.yml"
    # A running stack: `e2e` checks for the nginx container first.
    stub_when docker '*ps -q nginx*' 0 cid
}

# A main repository with the script, the files the script checks for and the repository's ignore lines for the build output, and
# a linked worktree of it ($WT, branch feat) with a built manifest (ignored).
make_worktree() {
    local main="$BATS_TEST_TMPDIR/main"
    mkdir -p "$main/docker/compose" "$main/src"
    grep -xF -e '/src/public/build/' -e '/src/public/hot' "$REPO_ROOT/.gitignore" > "$main/.gitignore"
    cp "$REPO_ROOT/docker/compose/docker-compose.local.yml" "$main/docker/compose/"
    mkdir -p "$main/docker/labels"
    cp "$REPO_ROOT/docker/labels/traefik.reverb.labels.example" "$main/docker/labels/"
    cp "$REPO_ROOT/src/playwright.config.ts" "$main/src/"
    # The script runs from inside the fixture repository, as it does from a real checkout: it finds the main checkout
    # (where `up` copies the env files from) through git, and /repo is a worktree without a usable .git here.
    mkdir -p "$main/.claude/skills/_shared"
    cp "$REPO_ROOT/.claude/skills/_shared/issue-stack.sh" "$main/.claude/skills/_shared/"
    SCRIPT="$main/.claude/skills/_shared/issue-stack.sh"
    echo a > "$main/src/a.txt"
    git -C "$main" init --quiet
    git -C "$main" add -A
    git -C "$main" commit --quiet -m init
    WT="$BATS_TEST_TMPDIR/wt"
    git -C "$main" worktree add --quiet "$WT" -b feat
    mkdir -p "$WT/src/public/build"
    echo '{"a":1}' > "$WT/src/public/build/manifest.json"
}

# The gitignored env files `up` copies from the main checkout (not committed, so the worktree has none).
main_env_files() {
    local main="$BATS_TEST_TMPDIR/main" f
    mkdir -p "$main/docker/env" "$main/docker/labels"
    for f in docker/env/php.env docker/env/mysql.env docker/env/mysql.testing.env docker/env/artisan.env \
             docker/labels/traefik.labels src/.env src/.env.testing; do
        echo "KEEP=1" > "$main/$f"
    done
}

# The fixture's compose file without its reverb and queue services (a worktree older than this change).
without_realtime_services() {
    local f="$WT/docker/compose/docker-compose.local.yml"
    awk '/^  (reverb|queue):/ { skip = 1; next } /^  [a-z-]+:|^[a-z]/ { skip = 0 } !skip' "$f" > "$f.new"
    mv "$f.new" "$f"
    ! grep -q '^  reverb:' "$f"
}

stack() {
    run bash "$SCRIPT" "$1" "$WT" "$PORT" "${@:2}"
}

# The tree hash on stdout only (stderr dropped).
tree_of() {
    bash "$SCRIPT" tree "$WT" "$PORT" 2>/dev/null
}

builds() { stub_calls docker | grep -cF 'npm run build' || true; }

# The line number of the first docker call containing the fixed string, 0 when there is none.
call_line() {
    local n
    n="$(stub_calls docker | grep -nF -- "$1" | head -n 1 | cut -d: -f1)"
    echo "${n:-0}"
}

# --- tree ---

@test "tree prints the content hash: same after the commit, changed by edits and new files, not by ignored ones" {
    echo edited > "$WT/src/a.txt"
    echo new > "$WT/src/new.txt"
    before="$(git -C "$WT" status --porcelain)"
    run tree_of
    assert_success
    [[ "$output" =~ ^[0-9a-f]{40}$ ]]
    h1="$output"
    [ "$(git -C "$WT" status --porcelain)" = "$before" ]

    echo built > "$WT/src/public/build/app.js"
    [ "$(tree_of)" = "$h1" ]

    git -C "$WT" add -A
    git -C "$WT" commit --quiet -m pending
    [ "$(tree_of)" = "$h1" ]
    [ "$(git -C "$WT" rev-parse 'HEAD^{tree}')" = "$h1" ]

    echo other > "$WT/src/untracked.txt"
    [ "$(tree_of)" != "$h1" ]
    rm "$WT/src/untracked.txt"
    [ "$(tree_of)" = "$h1" ]

    echo again > "$WT/src/a.txt"
    [ "$(tree_of)" != "$h1" ]
}

@test "tree needs no stack: no override, no docker call" {
    rm -rf "$STATE"
    run tree_of
    assert_success
    [[ "$output" =~ ^[0-9a-f]{40}$ ]]
    [ "$(stub_count docker)" = 0 ]
}

# --- checks ---

@test "checks prints one pass line per check" {
    stack checks
    assert_success
    [ "$(printf '%s\n' "$output" | grep -E '^(pass|FAIL)  ')" = "$(printf '%s\n' \
        'pass  pest' 'pass  pint' 'pass  larastan' 'pass  typecheck' 'pass  build')" ]
}

@test "a failing build: checks prints FAIL build and exits 1, the next e2e builds" {
    stub_when docker '*npm run build*' 1
    stack checks
    assert_failure 1
    assert_output_contains "FAIL  build"
    [ ! -e "$STATE/build-stamp" ]

    stub_reset docker
    stub_when docker '*ps -q nginx*' 0 cid
    stack e2e
    assert_success
    assert_output_contains "==> npm run build"
    refute_output_contains "npm run build skipped"
    [ "$(builds)" = 2 ]
}

# --- e2e and the build stamp ---

@test "e2e directly after checks builds once in total, then runs Playwright and e2e:prune" {
    stack checks
    assert_success
    stack e2e
    assert_success
    assert_output_contains "==> npm run build skipped: checks built tree "
    [ "$(builds)" = 1 ]
    tree="$(tree_of)"
    printf '%s\n' "$output" | grep -qxF "==> npm run build skipped: checks built tree ${tree:0:12}"
    assert_log_contains docker "run --rm -T e2e"
    assert_log_contains docker "run --rm -T artisan e2e:prune"
    [ "$(call_line 'run --rm -T e2e')" -lt "$(call_line 'artisan e2e:prune')" ]
    [ ! -e "$STATE/build-stamp" ]
}

@test "e2e after checks with an edit in between builds again" {
    stack checks
    echo edited > "$WT/src/a.txt"
    stack e2e
    assert_success
    refute_output_contains "npm run build skipped"
    [ "$(builds)" = 2 ]
}

@test "e2e after checks with another build in between builds again" {
    stack checks
    echo '{"b":2}' > "$WT/src/public/build/manifest.json"
    stack e2e
    assert_success
    refute_output_contains "npm run build skipped"
    [ "$(builds)" = 2 ]
}

@test "the stamp is one-shot: a second e2e builds" {
    stack checks
    stack e2e
    assert_output_contains "npm run build skipped"
    stack e2e
    assert_success
    refute_output_contains "npm run build skipped"
    [ "$(builds)" = 2 ]
}

@test "e2e alone builds before Playwright" {
    stack e2e
    assert_success
    assert_output_contains "==> npm run build"
    [ "$(call_line 'npm run build')" -gt 0 ]
    [ "$(call_line 'npm run build')" -lt "$(call_line 'run --rm -T e2e')" ]
}

@test "when git fails, checks writes no stamp and e2e builds" {
    stub_add git
    stub_exit git 128
    stack checks
    assert_success
    [ ! -e "$STATE/build-stamp" ]
    stack e2e
    assert_success
    refute_output_contains "npm run build skipped"
    [ "$(builds)" = 2 ]
}

@test "e2e exits with Playwright's code and still runs e2e:prune" {
    stub_when docker '*run --rm -T e2e*' 3
    stack e2e
    assert_failure 3
    assert_log_contains docker "run --rm -T artisan e2e:prune"
}

@test "e2e without src/playwright.config.ts skips with exit 0" {
    git -C "$WT" rm --quiet src/playwright.config.ts
    stack e2e
    assert_success
    assert_output_contains "e2e     skipped"
    refute_log_contains docker "run --rm -T e2e"
}

# --- runs.log ---

@test "runs.log has one line per checks and e2e run" {
    stack checks
    stack e2e
    stack e2e e2e/x.spec.ts
    assert_log_contains docker "run --rm -T e2e e2e/x.spec.ts"
    date='[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}[+-][0-9]{2}:[0-9]{2}'
    [ "$(wc -l < "$STATE/runs.log")" = 3 ]
    tree="$(tree_of)"
    sed -n 1p "$STATE/runs.log" | grep -qE "^$date checks tree=$tree exit=0\$"
    sed -n 2p "$STATE/runs.log" | grep -qE "^$date e2e tree=$tree args= build=skipped exit=0\$"
    sed -n 3p "$STATE/runs.log" | grep -qE "^$date e2e tree=$tree args=e2e/x.spec.ts build=built exit=0\$"
}

@test "runs.log records a failing run's exit code" {
    stub_when docker '*artisan test*' 1
    stub_when docker '*run --rm -T e2e*' 3
    stack checks
    stack e2e
    grep -qE " checks tree=[0-9a-f]{40} exit=1\$" "$STATE/runs.log"
    # The build passed on the same tree, so the stamp stands although Pest failed.
    grep -qE " e2e tree=[0-9a-f]{40} args= build=skipped exit=3\$" "$STATE/runs.log"
}

# --- the e2e lock ---

@test "a second e2e waits for the lock, then runs Playwright and e2e:prune" {
    exec 8>"$STATE/e2e.lock"
    flock 8
    out="$BATS_TEST_TMPDIR/e2e.out"
    bash "$SCRIPT" e2e "$WT" "$PORT" >"$out" 2>&1 3>&- 8>&- &
    pid=$!
    for _ in $(seq 1 100); do
        grep -qF "==> waiting for the e2e lock of footy-$PORT" "$out" && break
        "$REAL_SLEEP" 0.05
    done
    grep -qF "==> waiting for the e2e lock of footy-$PORT" "$out"
    "$REAL_SLEEP" 0.3
    refute_log_contains docker "run --rm -T e2e"
    refute_log_contains docker "npm run build"

    exec 8>&-
    rc=0
    wait "$pid" || rc=$?
    [ "$rc" = 0 ]
    assert_log_contains docker "run --rm -T e2e"
    assert_log_contains docker "run --rm -T artisan e2e:prune"
}

@test "a failing build in e2e stops before Playwright and is logged" {
    stub_when docker '*npm run build*' 1
    stack e2e
    assert_failure 1
    assert_output_contains "issue-stack: npm run build failed"
    refute_log_contains docker "run --rm -T e2e"
    grep -qE " e2e tree=[0-9a-f]{40} args= build=failed exit=1\$" "$STATE/runs.log"
}

# --- reverb and queue ---

@test "up gives each stack its own websocket port: the port plus 30000, on 127.0.0.1 only" {
    main_env_files
    stack up
    assert_success
    grep -qF -- '"127.0.0.1:42345:8080"' "$STATE/compose.override.yml"
    grep -qF 'REVERB_CLIENT_PORT: "42345"' "$STATE/compose.override.yml"
    assert_output_contains "websocket ws://localhost:42345"

    run bash "$SCRIPT" up "$WT" 12346
    assert_success
    STATE2="$(dirname "$STATE")/footy-12346"
    grep -qF -- '"127.0.0.1:42346:8080"' "$STATE2/compose.override.yml"
    grep -qF 'REVERB_CLIENT_PORT: "42346"' "$STATE2/compose.override.yml"
    ! grep -qF '42346' "$STATE/compose.override.yml"
    ! grep -qF '42345' "$STATE2/compose.override.yml"
    assert_output_contains "websocket ws://localhost:42346"
}

@test "up writes the realtime environment on php, reverb and queue, and the reverb mapping only on reverb" {
    main_env_files
    stack up
    assert_success
    o="$STATE/compose.override.yml"
    grep -qx '  reverb:' "$o"
    grep -qx '  queue:' "$o"
    for k in 'BROADCAST_CONNECTION: reverb' 'REVERB_HOST: reverb' 'REVERB_PORT: "8080"' 'REVERB_SCHEME: http'; do
        [ "$(grep -cF "$k" "$o")" = 3 ]
    done
    for k in REVERB_APP_ID REVERB_APP_KEY REVERB_APP_SECRET REVERB_CLIENT_PORT; do
        [ "$(grep -c "^      $k: " "$o")" = 3 ]
    done
    # php, reverb and queue serve the same APP_URL: it is the origin Reverb allows.
    [ "$(grep -cF 'APP_URL: "http://localhost:12345"' "$o")" = 3 ]
    [ "$(grep -cF 'label_file: !reset []' "$o")" = 2 ]
    [ "$(grep -cF -- '"127.0.0.1:42345:8080"' "$o")" = 1 ]
    [ "$(grep -cF "$STATE/logs/php:/var/log/php" "$o")" = 4 ]
    # The artisan service has none of it: phpunit.xml's values must win in the tests.
    ! awk '/^  artisan:/ { a = 1; next } /^  [a-z-]+:/ { a = 0 } a' "$o" | grep -q 'REVERB\|BROADCAST'
}

@test "up keeps the generated app id, key and secret across runs, in a file only the user can read" {
    main_env_files
    stack up
    assert_success
    f="$STATE/reverb.env"
    [ "$(stat -c %a "$f")" = 600 ]
    grep -qE '^REVERB_APP_ID=[0-9]{6}$' "$f"
    grep -qE '^REVERB_APP_KEY=[a-z0-9]{20}$' "$f"
    grep -qE '^REVERB_APP_SECRET=[a-z0-9]{20}$' "$f"
    [ "$(wc -l < "$f")" = 3 ]
    sum="$(sha256sum "$f")"
    secret="$(grep '^REVERB_APP_SECRET=' "$f" | cut -d= -f2-)"
    key="$(grep '^REVERB_APP_KEY=' "$f" | cut -d= -f2-)"
    refute_output_contains "$secret"
    refute_output_contains "$key"
    grep -qF "REVERB_APP_SECRET: \"$secret\"" "$STATE/compose.override.yml"
    [ "$(stat -c %a "$STATE/compose.override.yml")" = 600 ]

    stack up
    assert_success
    [ "$(sha256sum "$f")" = "$sum" ]
    refute_output_contains "$secret"
}

@test "up refuses a port whose websocket port would pass 65535, before any docker call" {
    main_env_files
    run bash "$SCRIPT" up "$WT" 40000
    assert_failure 1
    assert_output_contains "35535"
    [ "$(stub_count docker)" = 0 ]
    [ ! -e "$(dirname "$STATE")/footy-40000" ]
}

@test "up starts reverb and queue after the seed, recreating them so they run the current code" {
    main_env_files
    stack up
    assert_success
    assert_log_contains docker "up -d --wait --no-deps --force-recreate reverb queue"
    [ "$(call_line 'db:seed --force')" -gt 0 ]
    [ "$(call_line 'up -d --wait --no-deps --force-recreate reverb queue')" -gt "$(call_line 'db:seed --force')" ]
}

@test "up creates the worktree's reverb labels file from its own example, not from the main checkout" {
    main_env_files
    [ ! -e "$WT/docker/labels/traefik.reverb.labels" ]
    stack up
    assert_success
    assert_output_contains "docker/labels/traefik.reverb.labels"
    cmp "$WT/docker/labels/traefik.reverb.labels" "$WT/docker/labels/traefik.reverb.labels.example"
    [ ! -e "$BATS_TEST_TMPDIR/main/docker/labels/traefik.reverb.labels" ]
}

@test "a compose file without reverb gets no reverb or queue block and no start call" {
    without_realtime_services
    main_env_files
    stack up
    assert_success
    o="$STATE/compose.override.yml"
    ! grep -q '^  reverb:' "$o"
    ! grep -q '^  queue:' "$o"
    ! grep -q 'REVERB\|BROADCAST' "$o"
    refute_log_contains docker "reverb"
    refute_log_contains docker "queue"
    refute_output_contains "websocket"
    [ ! -e "$STATE/reverb.env" ]
    # A port the websocket range would not allow is fine without the service.
    run bash "$SCRIPT" up "$WT" 40000
    assert_success
}
