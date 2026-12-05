#!/usr/bin/env bats
# deploy/server-deploy.sh against a fixture origin repo built from the real files, with docker, curl and sleep
# stubbed (helpers.bash).

load helpers

SCRIPT="$REPO_ROOT/deploy/server-deploy.sh"
DOMAIN_STAGING=footy-knowledge.tail19737d.ts.net
DOMAIN_PRODUCTION=footy-knowledge.com

setup() {
    helpers_setup
    unset FOOTY_CHECKOUT FOOTY_DEPLOY_STAGE
    ORIGIN="$BATS_TEST_TMPDIR/origin.git"
    CO="$HOME/co"
    make_origin
}

# A bare origin with commit A (tag v1.0.0) and commit B on main. The work tree stays in $BATS_TEST_TMPDIR/work.
make_origin() {
    local work="$BATS_TEST_TMPDIR/work"
    mkdir -p "$work/deploy" "$work/docker/compose" "$work/docker/env" "$work/docker/labels" \
        "$work/src/storage/framework"
    cp "$REPO_ROOT/.gitignore" "$work/.gitignore"
    cp "$SCRIPT" "$work/deploy/server-deploy.sh"
    cp "$REPO_ROOT/docker/compose/docker-compose.server.yml" "$work/docker/compose/"
    cp "$REPO_ROOT"/docker/env/*.example "$work/docker/env/"
    cp "$REPO_ROOT"/docker/labels/*.example "$work/docker/labels/"
    cp "$REPO_ROOT/src/.env.example" "$work/src/.env.example"
    cp "$REPO_ROOT/src/storage/framework/.gitignore" "$work/src/storage/framework/.gitignore"
    echo A > "$work/version.txt"
    git -C "$work" init --quiet
    git -C "$work" add -A
    git -C "$work" commit --quiet -m A
    git -C "$work" tag v1.0.0
    SHA_A="$(git -C "$work" rev-parse HEAD)"
    echo B > "$work/version.txt"
    git -C "$work" commit --quiet -am B
    SHA_B="$(git -C "$work" rev-parse HEAD)"
    git clone --quiet --bare "$work" "$ORIGIN"
}

# Adds a commit to origin's main and prints its SHA.
origin_commit() {
    local work="$BATS_TEST_TMPDIR/work"
    echo "$1" > "$work/version.txt"
    git -C "$work" commit --quiet -am "$1"
    git -C "$work" push --quiet "$ORIGIN" main
    git -C "$work" rev-parse HEAD
}

# The checkout at <sha>, as an earlier deploy leaves it (detached).
clone_at() {
    git clone --quiet "$ORIGIN" "$CO"
    git -C "$CO" checkout --quiet --detach "$1"
}

# docker as a healthy server answers: Traefik running and on the network, MySQL up. With "volume", the database
# volume exists. Rules a test adds before this call win.
stub_docker() {
    if [ "${1:-}" = volume ]; then
        stub_when docker 'volume inspect *' 0 '[]'
    else
        stub_when docker 'volume inspect *' 1 'Error response from daemon: get footy-knowledge-db: no such volume'
    fi
    stub_when docker 'ps --format *' 0 $'other-container\ntraefik-reverse-proxy-1'
    stub_when docker 'inspect traefik-reverse-proxy-1 *' 0 'bridge footy-knowledge '
    # The websocket handshake through Traefik (101 Switching Protocols); every other call is /up.
    stub_when curl '*Upgrade: websocket*' 0 101
    stub_output curl 200
}

deploy() {
    run bash "$SCRIPT" "$@"
}

head_of() { git -C "$CO" rev-parse HEAD; }

# Every file of the checkout except .git, with its checksum.
tree_state() { (cd "$CO" && find . -path ./.git -prune -o -type f -print0 | sort -z | xargs -0 sha256sum); }

# The line number of the first docker call containing the fixed string, 0 when there is none.
call_line() {
    local n
    n="$(stub_calls docker | grep -nF -- "$1" | head -n 1 | cut -d: -f1)"
    echo "${n:-0}"
}

# --- arguments ---

@test "missing --env exits 1 with a message" {
    deploy --ref main
    assert_failure 1
    assert_output_contains "--env staging|production is required"
}

@test "an unknown argument exits 1 with a message" {
    deploy --env staging --bogus
    assert_failure 1
    assert_output_contains "unknown argument: --bogus"
}

@test "--help exits 0 and prints the header" {
    deploy --help
    assert_success
    assert_output_contains "server-deploy.sh --env staging|production"
    assert_output_contains "--dry-run"
}

# --- dry run ---

@test "--dry-run changes nothing and prints the settings and the state" {
    clone_at "$SHA_A"
    stub_when docker 'volume inspect *--format*' 0 '2026-01-02T03:04:05Z'
    stub_when docker 'compose ps -a --format*' 0 $'php Up 2 hours (healthy)\nreverb Up 2 hours (healthy)\nqueue Restarting (1) 5 seconds ago\nscheduler Up 3 minutes (healthy)'
    stub_when docker 'compose ps *' 0 'php'
    stub_when docker 'compose exec -T php php artisan migrate:status --pending*' 0 'INFO  No pending migrations.'
    stub_docker volume
    mkdir -p "$CO/src/public/build"
    printf 'MYSQL_PASSWORD=SENTINEL-DB-PW\nMYSQL_ROOT_PASSWORD=SENTINEL-ROOT-PW\n' > "$CO/docker/env/mysql.env"
    printf 'APP_KEY=base64:SENTINEL-APP-KEY\n' > "$CO/src/.env"
    echo '{}' > "$CO/src/public/build/manifest.json"
    cp "$CO/docker/compose/docker-compose.server.yml" "$CO/docker-compose.yml"
    before="$(tree_state)"

    deploy --env staging --dir co --repo "$ORIGIN" --ref main --dry-run
    assert_success
    assert_output_contains "env: staging"
    assert_output_contains "dir: $CO"
    assert_output_contains "HEAD: $SHA_A"
    assert_output_contains "clean: yes"
    assert_output_contains "target: main -> $SHA_B"
    assert_output_contains "volume footy-knowledge-db created: 2026-01-02T03:04:05Z"
    assert_output_contains "mysql.env sha256: $(sha256sum "$CO/docker/env/mysql.env" | cut -c1-64)"
    assert_output_contains "APP_KEY: set (sha256 $(printf '%s' 'base64:SENTINEL-APP-KEY' | sha256sum | cut -c1-12))"
    assert_output_contains "manifest.json mtime:"
    assert_output_contains "No pending migrations"
    assert_output_contains "reverb: Up 2 hours (healthy)"
    assert_output_contains "queue: Restarting (1) 5 seconds ago"
    assert_output_contains "scheduler: Up 3 minutes (healthy)"
    assert_output_contains "traefik: traefik-reverse-proxy-1"
    assert_output_contains "/up: 200"
    refute_output_contains "SENTINEL"
    [ "$(head_of)" = "$SHA_A" ]
    [ "$(tree_state)" = "$before" ]
    [ ! -e "$HOME/co.deploy.lock" ]
    for c in ' build' 'compose run' ' up ' 'restart' 'network create' 'network connect'; do
        refute_log_contains docker "$c"
    done
}

@test "--dry-run finds php running even when the service list outlives grep (no SIGPIPE)" {
    clone_at "$SHA_A"
    stub_when docker 'compose exec -T php php artisan migrate:status --pending*' 0 'INFO  No pending migrations.'
    stub_docker
    cp "$CO/docker/compose/docker-compose.server.yml" "$CO/docker-compose.yml"
    # compose ps prints php first, then far more than a pipe buffer: a reader that stops at the first match makes the
    # writer die of SIGPIPE.
    mkdir -p "$STUB_BIN/generic"
    mv "$STUB_BIN/docker" "$STUB_BIN/generic/docker"
    cat > "$STUB_BIN/docker" <<'STUB'
#!/bin/bash
if [ "$*" = "compose ps --status running --services" ]; then
    printf '%s\n' "$*" >> "$STUB_LOG/docker.log"
    exec awk 'BEGIN { print "php"; for (i = 0; i < 200000; i++) print "service-" i }'
fi
exec "${0%/*}/generic/docker" "$@"
STUB
    chmod +x "$STUB_BIN/docker"

    deploy --env staging --dir co --repo "$ORIGIN" --ref main --dry-run
    assert_success
    assert_output_contains "No pending migrations"
    refute_output_contains "php is not running"
}

@test "--dry-run says not created for reverb, queue and scheduler that have no container" {
    clone_at "$SHA_A"
    stub_docker
    cp "$CO/docker/compose/docker-compose.server.yml" "$CO/docker-compose.yml"
    deploy --env staging --dir co --repo "$ORIGIN" --ref main --dry-run
    assert_success
    assert_output_contains "reverb: not created"
    assert_output_contains "queue: not created"
    assert_output_contains "scheduler: not created"
}

@test "--dry-run without a checkout clones nothing" {
    stub_docker
    deploy --env production --dir co --repo "$ORIGIN" --dry-run
    assert_success
    assert_output_contains "checkout: missing"
    assert_output_contains "volume footy-knowledge-db created: missing"
    [ ! -e "$CO" ]
}

# --- checkout ---

@test "--ref <sha> checks out that commit, detached" {
    clone_at "$SHA_B"
    stub_docker
    deploy --env staging --dir co --repo "$ORIGIN" --ref "$SHA_A"
    assert_success
    [ "$(head_of)" = "$SHA_A" ]
    run git -C "$CO" symbolic-ref -q HEAD
    assert_failure
}

@test "--ref <tag> checks out the tag's commit" {
    clone_at "$SHA_B"
    stub_docker
    deploy --env production --dir co --repo "$ORIGIN" --ref v1.0.0
    assert_success
    [ "$(head_of)" = "$SHA_A" ]
}

@test "a tag moved on origin is deployed at its new commit" {
    local work="$BATS_TEST_TMPDIR/work"
    clone_at "$SHA_B"
    sha_c="$(origin_commit C)"
    git -C "$work" tag v1.1.0 "$sha_c"
    git -C "$work" push --quiet "$ORIGIN" v1.1.0
    stub_docker
    deploy --env production --dir co --repo "$ORIGIN" --ref v1.1.0
    assert_success
    [ "$(head_of)" = "$sha_c" ]
    [ "$(git -C "$CO" rev-parse 'refs/tags/v1.1.0^{commit}')" = "$sha_c" ]

    sha_d="$(origin_commit D)"
    git -C "$work" tag -f v1.1.0 "$sha_d" >/dev/null
    git -C "$work" push --quiet --force "$ORIGIN" v1.1.0
    deploy --env production --dir co --repo "$ORIGIN" --ref v1.1.0
    assert_success
    [ "$(head_of)" = "$sha_d" ]
}

@test "--ref main checks out origin's main after a fetch" {
    clone_at "$SHA_A"
    sha_c="$(origin_commit C)"
    stub_docker
    deploy --env staging --dir co --repo "$ORIGIN" --ref main
    assert_success
    [ "$(head_of)" = "$sha_c" ]
}

@test "staging defaults to main" {
    clone_at "$SHA_A"
    stub_docker
    deploy --env staging --dir co --repo "$ORIGIN"
    assert_success
    [ "$(head_of)" = "$SHA_B" ]
}

@test "production without --ref redeploys the commit already checked out" {
    clone_at "$SHA_A"
    origin_commit C >/dev/null
    stub_docker
    deploy --env production --dir co --repo "$ORIGIN"
    assert_success
    [ "$(head_of)" = "$SHA_A" ]
    assert_log_contains docker "compose --profile tools build"
}

@test "production without --ref and without a checkout stops before the clone" {
    stub_docker
    deploy --env production --dir co --repo "$ORIGIN"
    assert_failure 1
    assert_output_contains "no checkout in $CO yet: give --ref <tag> for the first production deploy."
    [ ! -e "$CO" ]
    [ "$(stub_count docker)" = 0 ]

    deploy --env production --dir co --repo "$ORIGIN" --dry-run
    assert_success
    assert_output_contains "checkout: missing (a deploy stops: give --ref <tag> for the first production deploy)"
    [ ! -e "$CO" ]
}

@test "production with --ref and without a checkout clones and deploys that ref" {
    stub_docker
    deploy --env production --dir co --repo "$ORIGIN" --ref v1.0.0
    assert_success
    [ "$(head_of)" = "$SHA_A" ]
}

@test "an unknown ref exits non-zero and leaves HEAD" {
    clone_at "$SHA_A"
    stub_docker
    deploy --env staging --dir co --repo "$ORIGIN" --ref no-such-ref
    assert_failure
    assert_output_contains "no-such-ref"
    [ "$(head_of)" = "$SHA_A" ]
    [ "$(stub_count docker)" = 0 ]
}

@test "the first run clones the repo" {
    stub_docker
    deploy --env staging --dir co --repo "$ORIGIN"
    assert_success
    [ "$(head_of)" = "$SHA_B" ]
}

@test "--dir may be absolute, and defaults to FOOTY_CHECKOUT" {
    stub_docker
    deploy --env staging --dir "$BATS_TEST_TMPDIR/abs" --repo "$ORIGIN"
    assert_success
    [ "$(git -C "$BATS_TEST_TMPDIR/abs" rev-parse HEAD)" = "$SHA_B" ]

    export FOOTY_CHECKOUT="$BATS_TEST_TMPDIR/from-env"
    deploy --env staging --repo "$ORIGIN" --ref "$SHA_A"
    assert_success
    [ "$(git -C "$FOOTY_CHECKOUT" rev-parse HEAD)" = "$SHA_A" ]
}

@test "a modified tracked file stops the deploy before anything else" {
    clone_at "$SHA_A"
    stub_docker
    echo local > "$CO/version.txt"
    deploy --env staging --dir co --repo "$ORIGIN" --ref main
    assert_failure
    assert_output_contains "has local changes"
    [ "$(head_of)" = "$SHA_A" ]
    [ "$(stub_count docker)" = 0 ]
}

@test "an untracked maintenance file (artisan down) survives a deploy" {
    clone_at "$SHA_A"
    stub_docker
    echo '{}' > "$CO/src/storage/framework/down"
    deploy --env staging --dir co --repo "$ORIGIN" --ref main
    assert_success
    [ -f "$CO/src/storage/framework/down" ]
    refute_log_contains docker "artisan up"
    refute_log_contains docker "artisan down"
}

@test "the queue worker of both compose files runs jobs in maintenance mode (--force)" {
    # Staging and production run behind `artisan down --secret`; without --force queue:work idles and no broadcast leaves.
    for f in server local; do
        run grep -E '^[[:space:]]+command:.*"queue:work"' "$REPO_ROOT/docker/compose/docker-compose.$f.yml"
        assert_success
        assert_output_contains '"--force"'
    done
}

@test "the rest of the deploy runs the deployed commit's own script" {
    local work="$BATS_TEST_TMPDIR/work"
    sed -i '0,/^set -euo pipefail$/s//set -euo pipefail\necho "HANDOVER-MARKER stage=${FOOTY_DEPLOY_STAGE:-}"/' \
        "$work/deploy/server-deploy.sh"
    grep -q HANDOVER-MARKER "$work/deploy/server-deploy.sh"
    git -C "$work" commit --quiet -am marker
    git -C "$work" push --quiet "$ORIGIN" main
    sha_m="$(git -C "$work" rev-parse HEAD)"
    clone_at "$SHA_A"
    stub_docker
    deploy --env staging --dir co --repo "$ORIGIN" --ref "$sha_m"
    assert_success
    assert_output_contains "HANDOVER-MARKER stage=2"
    [ "$(head_of)" = "$sha_m" ]
}

@test "a branch deleted on origin is no longer deployable" {
    local work="$BATS_TEST_TMPDIR/work"
    clone_at "$SHA_A"
    git -C "$work" branch feature "$SHA_A"
    git -C "$work" push --quiet "$ORIGIN" feature
    stub_docker
    deploy --env staging --dir co --repo "$ORIGIN" --ref feature
    assert_success
    [ "$(head_of)" = "$SHA_A" ]

    git -C "$work" push --quiet "$ORIGIN" --delete feature
    : > "$STUB_LOG/docker.log"
    deploy --env staging --dir co --repo "$ORIGIN" --ref feature
    assert_failure
    assert_output_contains "--ref feature is no tag, branch of origin or commit"
    [ "$(head_of)" = "$SHA_A" ]
    [ "$(stub_count docker)" = 0 ]
    run git -C "$CO" rev-parse --verify --quiet refs/remotes/origin/feature
    assert_failure
}

@test "a --ref older than this script stops before the checkout moves" {
    local work="$BATS_TEST_TMPDIR/work"
    git -C "$work" rm --quiet deploy/server-deploy.sh
    git -C "$work" commit --quiet -m "no deploy script"
    sha_old="$(git -C "$work" rev-parse HEAD)"
    git -C "$work" checkout --quiet HEAD~1 -- deploy/server-deploy.sh
    git -C "$work" commit --quiet -m "deploy script back"
    git -C "$work" push --quiet "$ORIGIN" main
    clone_at "$SHA_A"
    stub_docker
    deploy --env production --dir co --repo "$ORIGIN" --ref "$sha_old"
    assert_failure
    assert_output_contains "commit $sha_old has no deploy/server-deploy.sh: it predates this deploy."
    [ "$(head_of)" = "$SHA_A" ]
    [ -f "$CO/deploy/server-deploy.sh" ]
    [ "$(stub_count docker)" = 0 ]
}

# --- lock ---

@test "the lock file is next to the checkout, not in it" {
    stub_docker
    deploy --env staging --dir co --repo "$ORIGIN"
    assert_success
    [ -f "$HOME/co.deploy.lock" ]
    [ ! -e "$CO/.git/footy-deploy.lock" ]
    [ -z "$(git -C "$CO" status --porcelain)" ]
}

@test "the lock's parent is created, and a trailing slash in --dir is ignored" {
    stub_docker
    deploy --env staging --dir "$BATS_TEST_TMPDIR/new/parent/co/" --repo "$ORIGIN"
    assert_success
    [ -f "$BATS_TEST_TMPDIR/new/parent/co.deploy.lock" ]
    [ "$(git -C "$BATS_TEST_TMPDIR/new/parent/co" rev-parse HEAD)" = "$SHA_B" ]
}

@test "a held lock stops the deploy before the first clone" {
    stub_docker
    exec 8>"$HOME/co.deploy.lock"
    flock -n 8
    FOOTY_DEPLOY_LOCK_WAIT=1 deploy --env staging --dir co --repo "$ORIGIN"
    exec 8>&-
    assert_failure
    assert_output_contains "waiting up to 1 s for the running deploy in $CO (lock $HOME/co.deploy.lock)"
    assert_output_contains "another deploy is running"
    [ ! -e "$CO" ]
    [ "$(stub_count docker)" = 0 ]
}

@test "--dry-run takes no lock" {
    stub_docker
    deploy --env staging --dir co --repo "$ORIGIN" --dry-run
    assert_success
    [ ! -e "$HOME/co.deploy.lock" ]
}

@test "a lock held longer than FOOTY_DEPLOY_LOCK_WAIT stops the deploy" {
    clone_at "$SHA_A"
    stub_docker
    exec 8>"$HOME/co.deploy.lock"
    flock -n 8
    FOOTY_DEPLOY_LOCK_WAIT=1 deploy --env staging --dir co --repo "$ORIGIN" --ref main
    exec 8>&-
    assert_failure
    assert_output_contains "waiting up to 1 s for the running deploy"
    assert_output_contains "another deploy is running"
    [ "$(head_of)" = "$SHA_A" ]
    [ "$(stub_count docker)" = 0 ]
}

@test "a lock released within FOOTY_DEPLOY_LOCK_WAIT is waited for, then the deploy runs" {
    clone_at "$SHA_A"
    stub_docker
    # sleep is stubbed; the holder needs the real one.
    real_sleep="$(PATH=/usr/bin:/bin command -v sleep)"
    flock "$HOME/co.deploy.lock" bash -c 'touch "$1"; "$2" 2' _ "$BATS_TEST_TMPDIR/held" "$real_sleep" \
        >/dev/null 2>&1 3>&- &
    holder=$!
    for _ in $(seq 1 100); do
        [ -e "$BATS_TEST_TMPDIR/held" ] && break
        "$real_sleep" 0.05
    done
    [ -e "$BATS_TEST_TMPDIR/held" ]

    FOOTY_DEPLOY_LOCK_WAIT=30 deploy --env staging --dir co --repo "$ORIGIN" --ref main
    wait "$holder"
    assert_success
    assert_output_contains "waiting up to 30 s for the running deploy"
    [ "$(head_of)" = "$SHA_B" ]
    assert_log_contains docker "compose --profile tools build"
}

@test "a FOOTY_DEPLOY_LOCK_WAIT that is no number of seconds stops the deploy" {
    clone_at "$SHA_A"
    stub_docker
    FOOTY_DEPLOY_LOCK_WAIT=soon deploy --env staging --dir co --repo "$ORIGIN" --ref main
    assert_failure
    assert_output_contains "FOOTY_DEPLOY_LOCK_WAIT"
    [ "$(head_of)" = "$SHA_A" ]
    [ "$(stub_count docker)" = 0 ]
}

@test "the second stage refuses to run without the lock of the first" {
    clone_at "$SHA_A"
    stub_docker
    FOOTY_DEPLOY_STAGE=2 run bash "$CO/deploy/server-deploy.sh" --env staging --dir co
    assert_failure
    [ "$(stub_count docker)" = 0 ]
}

# --- configuration ---

@test "the first run writes the configuration and creates the env files once" {
    stub_docker
    deploy --env staging --dir co --repo "$ORIGIN"
    assert_success
    [ "$(stat -c %a "$CO/docker/env/mysql.env")" = 600 ]
    grep -q '^MYSQL_PASSWORD=.\{32\}$' "$CO/docker/env/mysql.env"
    grep -q '^MYSQL_ROOT_PASSWORD=.\{32\}$' "$CO/docker/env/mysql.env"
    [ "$(cat "$CO/docker/env/php.env")" = XDEBUG_ENABLED=false ]
    [ "$(cat "$CO/docker/env/artisan.env")" = XDEBUG_ENABLED=false ]
    cmp "$CO/docker-compose.yml" "$REPO_ROOT/docker/compose/docker-compose.server.yml"
    [ "$(cat "$CO/.env")" = "LOG_ROOT=$HOME/logs/footy-knowledge" ]
    [ -d "$HOME/logs/footy-knowledge/mysql" ]
    db_pw="$(grep '^MYSQL_PASSWORD=' "$CO/docker/env/mysql.env" | cut -d= -f2-)"
    grep -qx 'APP_ENV=staging' "$CO/src/.env"
    grep -qx 'APP_DEBUG=false' "$CO/src/.env"
    grep -qx "APP_URL=https://$DOMAIN_STAGING" "$CO/src/.env"
    grep -qx "ASSET_URL=https://$DOMAIN_STAGING" "$CO/src/.env"
    grep -qx 'DB_HOST=mysql' "$CO/src/.env"
    grep -qx 'DB_DATABASE=footy_knowledge' "$CO/src/.env"
    grep -qx 'DB_USERNAME=footy' "$CO/src/.env"
    grep -qx "DB_PASSWORD=$db_pw" "$CO/src/.env"
    grep -qx "SESSION_DOMAIN=$DOMAIN_STAGING" "$CO/src/.env"
    grep -qx 'SESSION_SECURE_COOKIE=true' "$CO/src/.env"
    grep -qx "SANCTUM_STATEFUL_DOMAINS=$DOMAIN_STAGING" "$CO/src/.env"
    [ "$(grep -c '^APP_ENV=' "$CO/src/.env")" = 1 ]
    refute_output_contains "$db_pw"
    assert_log_contains docker "compose run --rm -T artisan key:generate --force"
    grep -qx 'BROADCAST_CONNECTION=reverb' "$CO/src/.env"
    grep -qx 'REVERB_HOST=reverb' "$CO/src/.env"
    grep -qx 'REVERB_PORT=8080' "$CO/src/.env"
    grep -qx 'REVERB_SCHEME=http' "$CO/src/.env"
    grep -qE '^REVERB_APP_ID=[0-9]{6}$' "$CO/src/.env"
    grep -qE '^REVERB_APP_KEY=[a-z0-9]{20}$' "$CO/src/.env"
    grep -qE '^REVERB_APP_SECRET=[a-z0-9]{20}$' "$CO/src/.env"
    for k in BROADCAST_CONNECTION REVERB_HOST REVERB_PORT REVERB_SCHEME REVERB_APP_ID REVERB_APP_KEY REVERB_APP_SECRET; do
        [ "$(grep -c "^$k=" "$CO/src/.env")" = 1 ]
    done
    # Server to Reverb is internal, and the client port is the page's own: no REVERB_CLIENT_PORT is set.
    ! grep -qE '^REVERB_CLIENT_PORT=.' "$CO/src/.env"
    assert_output_contains "src/.env: REVERB_APP_ID generated"
    assert_output_contains "src/.env: REVERB_APP_KEY generated"
    assert_output_contains "src/.env: REVERB_APP_SECRET generated"
}

@test "the deploy sets the realtime keys over a hand edit, except the generated ones" {
    clone_at "$SHA_A"
    grep -vE '^(BROADCAST_CONNECTION|REVERB_HOST|REVERB_PORT|REVERB_SCHEME|REVERB_APP_ID)=' "$CO/src/.env.example" \
        > "$CO/src/.env"
    printf 'BROADCAST_CONNECTION=log\nREVERB_HOST=other\nREVERB_PORT=9\nREVERB_SCHEME=https\nREVERB_APP_ID=424242\n' \
        >> "$CO/src/.env"
    stub_docker
    deploy --env staging --dir co --repo "$ORIGIN" --ref "$SHA_A"
    assert_success
    grep -qx 'BROADCAST_CONNECTION=reverb' "$CO/src/.env"
    grep -qx 'REVERB_HOST=reverb' "$CO/src/.env"
    grep -qx 'REVERB_PORT=8080' "$CO/src/.env"
    grep -qx 'REVERB_SCHEME=http' "$CO/src/.env"
    grep -qx 'REVERB_APP_ID=424242' "$CO/src/.env"
    for k in BROADCAST_CONNECTION REVERB_HOST REVERB_PORT REVERB_SCHEME REVERB_APP_ID; do
        [ "$(grep -c "^$k=" "$CO/src/.env")" = 1 ]
    done
    refute_output_contains "REVERB_APP_ID generated"
    assert_output_contains "src/.env: REVERB_APP_KEY generated"
}

@test "a second run keeps the generated app id, key and secret and says nothing about them" {
    stub_docker
    deploy --env staging --dir co --repo "$ORIGIN"
    assert_success
    ids="$(grep -E '^REVERB_APP_(ID|KEY|SECRET)=' "$CO/src/.env")"
    [ "$(printf '%s\n' "$ids" | wc -l)" = 3 ]
    : > "$STUB_LOG/docker.log"

    stub_reset docker
    stub_docker volume
    deploy --env staging --dir co --repo "$ORIGIN"
    assert_success
    [ "$(grep -E '^REVERB_APP_(ID|KEY|SECRET)=' "$CO/src/.env")" = "$ids" ]
    refute_output_contains "generated"
}

@test "an empty app key is filled in, the other two stay" {
    stub_docker
    deploy --env staging --dir co --repo "$ORIGIN"
    assert_success
    id="$(grep '^REVERB_APP_ID=' "$CO/src/.env")"
    secret="$(grep '^REVERB_APP_SECRET=' "$CO/src/.env")"
    sed -i 's/^REVERB_APP_KEY=.*/REVERB_APP_KEY=/' "$CO/src/.env"
    deploy --env staging --dir co --repo "$ORIGIN"
    assert_success
    grep -qE '^REVERB_APP_KEY=[a-z0-9]{20}$' "$CO/src/.env"
    [ "$(grep '^REVERB_APP_ID=' "$CO/src/.env")" = "$id" ]
    [ "$(grep '^REVERB_APP_SECRET=' "$CO/src/.env")" = "$secret" ]
    assert_output_contains "src/.env: REVERB_APP_KEY generated"
    refute_output_contains "REVERB_APP_ID generated"
}

@test "a staging first run leaves the Google keys empty: no Google sign-in on staging" {
    stub_docker
    deploy --env staging --dir co --repo "$ORIGIN"
    assert_success
    grep -qx 'GOOGLE_CLIENT_ID=' "$CO/src/.env"
    grep -qx 'GOOGLE_CLIENT_SECRET=' "$CO/src/.env"
    grep -qx 'GOOGLE_REDIRECT_URI=' "$CO/src/.env"
    run grep '^GOOGLE_[A-Z_]*=.' "$CO/src/.env"
    [ "$status" -eq 1 ]
}

@test "a production deploy keeps the Google keys set by hand in src/.env and never prints them" {
    clone_at "$SHA_A"
    grep -v '^GOOGLE_' "$CO/src/.env.example" > "$CO/src/.env"
    google=$'GOOGLE_CLIENT_ID=SENTINEL-GOOGLE-ID.apps.googleusercontent.com\nGOOGLE_CLIENT_SECRET=GOCSPX-SENTINEL-GOOGLE-SECRET'
    printf '%s\n' "$google" >> "$CO/src/.env"
    stub_docker
    deploy --env production --dir co --repo "$ORIGIN" --ref v1.0.0
    assert_success
    [ "$(grep '^GOOGLE_' "$CO/src/.env")" = "$google" ]
    refute_output_contains "SENTINEL"
    deploy --env production --dir co --repo "$ORIGIN" --ref v1.0.0 --dry-run
    assert_success
    [ "$(grep '^GOOGLE_' "$CO/src/.env")" = "$google" ]
    refute_output_contains "SENTINEL"
}

@test "staging labels route plain HTTP on web" {
    stub_docker
    deploy --env staging --dir co --repo "$ORIGIN"
    assert_success
    grep -qx "traefik.http.routers.footy-knowledge.rule=Host(\`$DOMAIN_STAGING\`)" "$CO/docker/labels/traefik.labels"
    grep -qx 'traefik.http.routers.footy-knowledge.entrypoints=web' "$CO/docker/labels/traefik.labels"
    grep -qx 'traefik.http.routers.footy-knowledge.tls=false' "$CO/docker/labels/traefik.labels"
}

@test "staging reverb labels route only /app/ on web" {
    stub_docker
    deploy --env staging --dir co --repo "$ORIGIN"
    assert_success
    l="$CO/docker/labels/traefik.reverb.labels"
    [ "$(wc -l < "$l")" = 8 ]
    grep -qx 'traefik.enable=true' "$l"
    grep -qx "traefik.http.routers.footy-knowledge-reverb.rule=Host(\`$DOMAIN_STAGING\`) && PathPrefix(\`/app/\`)" "$l"
    grep -qx 'traefik.http.routers.footy-knowledge-reverb.priority=100' "$l"
    grep -qx 'traefik.http.routers.footy-knowledge-reverb.entrypoints=web' "$l"
    grep -qx 'traefik.http.routers.footy-knowledge-reverb.tls=false' "$l"
    grep -qx 'traefik.http.routers.footy-knowledge-reverb.service=footy-knowledge-reverb' "$l"
    grep -qx 'traefik.docker.network=footy-knowledge' "$l"
    grep -qx 'traefik.http.services.footy-knowledge-reverb.loadbalancer.server.port=8080' "$l"
    # The app's own router is untouched.
    [ "$(wc -l < "$CO/docker/labels/traefik.labels")" = 6 ]
}

@test "production reverb labels route TLS on websecure" {
    stub_docker
    deploy --env production --dir co --repo "$ORIGIN" --ref v1.0.0
    assert_success
    l="$CO/docker/labels/traefik.reverb.labels"
    grep -qx "traefik.http.routers.footy-knowledge-reverb.rule=Host(\`$DOMAIN_PRODUCTION\`) && PathPrefix(\`/app/\`)" "$l"
    grep -qx 'traefik.http.routers.footy-knowledge-reverb.entrypoints=websecure' "$l"
    grep -qx 'traefik.http.routers.footy-knowledge-reverb.tls=true' "$l"
    grep -qx 'traefik.http.services.footy-knowledge-reverb.loadbalancer.server.port=8080' "$l"
}

@test "production labels route TLS on websecure" {
    stub_docker
    deploy --env production --dir co --repo "$ORIGIN" --ref v1.0.0
    assert_success
    grep -qx "traefik.http.routers.footy-knowledge.rule=Host(\`$DOMAIN_PRODUCTION\`)" "$CO/docker/labels/traefik.labels"
    grep -qx 'traefik.http.routers.footy-knowledge.entrypoints=websecure' "$CO/docker/labels/traefik.labels"
    grep -qx 'traefik.http.routers.footy-knowledge.tls=true' "$CO/docker/labels/traefik.labels"
    grep -qx 'APP_ENV=production' "$CO/src/.env"
}

@test "the deploy keeps the server's umask: only mysql.env is private" {
    stub_docker
    umask 027
    deploy --env staging --dir co --repo "$ORIGIN"
    assert_success
    [ "$(stat -c %a "$CO/docker/env/mysql.env")" = 600 ]
    [ "$(stat -c %a "$CO/docker/env/php.env")" = 640 ]
    [ "$(stat -c %a "$CO/docker/env/artisan.env")" = 640 ]
    [ "$(stat -c %a "$CO/docker/labels/traefik.labels")" = 640 ]
    [ "$(stat -c %a "$CO/docker/labels/traefik.reverb.labels")" = 640 ]
}

@test "the deploy sets LOG_LEVEL=info in src/.env, over a hand edit" {
    clone_at "$SHA_A"
    grep -v '^LOG_LEVEL=' "$CO/src/.env.example" > "$CO/src/.env"
    printf 'LOG_LEVEL=debug\n' >> "$CO/src/.env"
    stub_docker
    deploy --env staging --dir co --repo "$ORIGIN" --ref "$SHA_A"
    assert_success
    [ "$(grep -c '^LOG_LEVEL=' "$CO/src/.env")" = 1 ]
    grep -qx 'LOG_LEVEL=info' "$CO/src/.env"
}

@test "a second run keeps mysql.env and the APP_KEY" {
    stub_docker
    deploy --env staging --dir co --repo "$ORIGIN"
    assert_success
    sed -i 's/^APP_KEY=.*/APP_KEY=base64:SENTINEL-APP-KEY/' "$CO/src/.env"
    sum="$(sha256sum "$CO/docker/env/mysql.env")"
    : > "$STUB_LOG/docker.log"

    stub_reset docker
    stub_docker volume
    deploy --env staging --dir co --repo "$ORIGIN"
    assert_success
    [ "$(sha256sum "$CO/docker/env/mysql.env")" = "$sum" ]
    grep -qx 'APP_KEY=base64:SENTINEL-APP-KEY' "$CO/src/.env"
    refute_log_contains docker "key:generate"
    assert_output_contains "APP_KEY already set"
}

@test "src/.env values with backslashes survive every run byte for byte" {
    clone_at "$SHA_A"
    # Literal backslashes: awk -v would turn \n into a newline and \\ into one backslash.
    pw='a\\nb\tc\'
    printf 'MYSQL_DATABASE=footy_knowledge\nMYSQL_USER=footy\nMYSQL_PASSWORD=%s\nMYSQL_ROOT_PASSWORD=root\n' "$pw" \
        > "$CO/docker/env/mysql.env"
    stub_docker volume
    for _ in 1 2; do
        deploy --env staging --dir co --repo "$ORIGIN" --ref "$SHA_A"
        assert_success
        grep -qxF "DB_PASSWORD=$pw" "$CO/src/.env" || { grep '^DB_PASSWORD' "$CO/src/.env" | od -c; false; }
        [ "$(grep -c '^DB_PASSWORD=' "$CO/src/.env")" = 1 ]
    done
}

@test "an existing volume without mysql.env stops the deploy" {
    stub_docker volume
    deploy --env staging --dir co --repo "$ORIGIN"
    assert_failure
    assert_output_contains "passwords are unknown"
    [ ! -e "$CO/docker/env/mysql.env" ]
    refute_log_contains docker "build"
}

# --- the deploy steps ---

@test "the steps run in order and never remove anything" {
    stub_docker
    deploy --env staging --dir co --repo "$ORIGIN"
    assert_success
    prev=0
    for c in 'compose --profile tools build' \
        'compose run --rm -T composer install --no-dev' \
        'compose run --rm -T npm ci' \
        'compose run --rm -T npm run build' \
        'compose up -d --wait mysql' \
        'compose run --rm -T artisan migrate --force' \
        'compose run --rm -T artisan db:seed --force' \
        'compose run --rm -T artisan optimize' \
        'compose up -d --remove-orphans' \
        'compose restart php nginx reverb queue scheduler' \
        'compose up -d --wait reverb queue scheduler'; do
        n="$(call_line "$c")"
        [ "$n" -gt "$prev" ] || { echo "out of order or missing: $c (line $n, after $prev)"; stub_calls docker; false; }
        prev="$n"
    done
    [ "$(stub_count curl)" -ge 1 ]
    refute_log_contains docker " down"
    refute_log_contains docker "volume rm"
    refute_log_contains docker " -v"
    refute_log_contains docker " --volumes"
    assert_output_contains "deployed $SHA_B ("
}

@test "a failing migrate stops the deploy before the containers start" {
    stub_when docker 'compose run --rm -T artisan migrate --force*' 1 'migration failed'
    stub_docker
    deploy --env staging --dir co --repo "$ORIGIN"
    assert_failure
    refute_log_contains docker "db:seed"
    refute_log_contains docker "up -d --remove-orphans"
}

@test "an /up that is not 200 fails the deploy and shows the logs" {
    stub_docker
    stub_output curl 503
    deploy --env staging --dir co --repo "$ORIGIN"
    assert_failure
    assert_output_contains "/up through Traefik for $DOMAIN_STAGING answered 503"
    assert_log_contains docker "compose logs --tail 40 php nginx"
    refute_output_contains "deployed "
}

@test "reverb, queue or scheduler that does not get healthy fails the deploy and shows their logs" {
    stub_when docker 'compose up -d --wait reverb queue scheduler*' 1 'container footy-knowledge-reverb-1 is unhealthy'
    stub_docker
    deploy --env staging --dir co --repo "$ORIGIN"
    assert_failure
    assert_output_contains "reverb, queue or scheduler is not healthy"
    assert_log_contains docker "compose logs --tail 40 reverb queue scheduler"
    refute_output_contains "deployed "
    refute_log_contains curl "Upgrade: websocket"
}

@test "staging checks the websocket handshake through Traefik for /app/<key> and expects 101" {
    stub_docker
    deploy --env staging --dir co --repo "$ORIGIN"
    assert_success
    key="$(grep '^REVERB_APP_KEY=' "$CO/src/.env" | cut -d= -f2-)"
    assert_log_contains curl "-H Host: $DOMAIN_STAGING"
    assert_log_contains curl "-H Connection: Upgrade -H Upgrade: websocket -H Sec-WebSocket-Version: 13 -H Sec-WebSocket-Key: dGhlIHNhbXBsZSBub25jZQ=="
    assert_log_contains curl "--max-time 3"
    assert_log_contains curl "--http1.1"
    assert_log_contains curl "http://127.0.0.1/app/$key?protocol=7&client=js&version=8.6.0"
    assert_output_contains "websocket handshake through Traefik: 101 for $DOMAIN_STAGING"
    refute_output_contains "$key"
}

@test "production checks the websocket handshake over https resolved to this server" {
    stub_docker
    deploy --env production --dir co --repo "$ORIGIN" --ref v1.0.0
    assert_success
    key="$(grep '^REVERB_APP_KEY=' "$CO/src/.env" | cut -d= -f2-)"
    assert_log_contains curl "--resolve $DOMAIN_PRODUCTION:443:127.0.0.1"
    assert_log_contains curl "https://$DOMAIN_PRODUCTION/app/$key?protocol=7&client=js&version=8.6.0"
    # HTTP/2 has no Connection/Upgrade headers: without --http1.1 Traefik's websecure never answers 101.
    assert_log_contains curl "--http1.1"
    assert_log_contains curl "Upgrade: websocket"
    refute_output_contains "$key"
}

@test "a handshake that does not answer 101 fails the deploy and shows the reverb logs" {
    stub_docker
    stub_reset curl
    stub_when curl '*Upgrade: websocket*' 0 404
    stub_output curl 200
    deploy --env staging --dir co --repo "$ORIGIN"
    assert_failure
    assert_output_contains "websocket handshake through Traefik for $DOMAIN_STAGING answered 404, not 101."
    assert_log_contains docker "compose logs --tail 40 reverb"
    refute_output_contains "deployed "
    refute_output_contains "$(grep '^REVERB_APP_KEY=' "$CO/src/.env" | cut -d= -f2-)"
}

@test "the handshake is only checked after /up is 200" {
    stub_docker
    stub_reset curl
    stub_output curl 503
    deploy --env staging --dir co --repo "$ORIGIN"
    assert_failure
    assert_output_contains "/up through Traefik for $DOMAIN_STAGING answered 503"
    refute_log_contains curl "Upgrade: websocket"
}

@test "staging checks /up over http with the Host header" {
    stub_docker
    deploy --env staging --dir co --repo "$ORIGIN"
    assert_success
    assert_log_contains curl "-H Host: $DOMAIN_STAGING"
    assert_log_contains curl "http://127.0.0.1/up"
    refute_log_contains curl "--resolve"
}

@test "production checks /up over https resolved to this server" {
    stub_docker
    deploy --env production --dir co --repo "$ORIGIN" --ref v1.0.0
    assert_success
    assert_log_contains curl "--resolve $DOMAIN_PRODUCTION:443:127.0.0.1"
    assert_log_contains curl "https://$DOMAIN_PRODUCTION/up"
}

@test "--domain overrides the domain" {
    stub_docker
    deploy --env staging --dir co --repo "$ORIGIN" --domain other.test
    assert_success
    grep -qx 'APP_URL=https://other.test' "$CO/src/.env"
    assert_log_contains curl "-H Host: other.test"
}

@test "no Traefik container stops the deploy" {
    stub_when docker 'ps --format *' 0 'other-container'
    stub_docker
    deploy --env staging --dir co --repo "$ORIGIN"
    assert_failure
    assert_output_contains "no running traefik-reverse-proxy container"
    refute_log_contains docker "build"
}

@test "Traefik is connected to the network when it is not on it yet" {
    stub_when docker 'network inspect *' 1
    stub_when docker 'inspect traefik-reverse-proxy-1 *' 0 'bridge '
    stub_docker
    deploy --env staging --dir co --repo "$ORIGIN"
    assert_success
    assert_log_contains docker "network create --driver bridge footy-knowledge"
    assert_log_contains docker "network connect footy-knowledge traefik-reverse-proxy-1"
}

@test "Traefik already on the network is found even when its network list outlives grep (no SIGPIPE)" {
    # footy-knowledge first, then far more than a pipe buffer: a reader that stops at the first match makes the
    # writers die of SIGPIPE.
    stub_when docker 'inspect traefik-reverse-proxy-1 *' 0 \
        "$(awk 'BEGIN { printf "footy-knowledge"; for (i = 0; i < 200000; i++) printf " net-%d", i }')"
    stub_docker
    deploy --env staging --dir co --repo "$ORIGIN"
    assert_success
    assert_output_contains "traefik-reverse-proxy-1 is on network footy-knowledge"
    refute_log_contains docker "network connect"
}

@test "no env-file secret ever reaches the output" {
    clone_at "$SHA_A"
    printf 'MYSQL_DATABASE=footy_knowledge\nMYSQL_USER=footy\nMYSQL_PASSWORD=SENTINEL-DB-PW\nMYSQL_ROOT_PASSWORD=SENTINEL-ROOT-PW\n' \
        > "$CO/docker/env/mysql.env"
    cp "$CO/src/.env.example" "$CO/src/.env"
    sed -i 's/^APP_KEY=.*/APP_KEY=base64:SENTINEL-APP-KEY/' "$CO/src/.env"
    stub_docker volume
    deploy --env staging --dir co --repo "$ORIGIN"
    assert_success
    refute_output_contains "SENTINEL"
    deploy --env staging --dir co --repo "$ORIGIN" --dry-run
    assert_success
    refute_output_contains "SENTINEL"
    stub_output curl 503
    deploy --env staging --dir co --repo "$ORIGIN"
    assert_failure
    refute_output_contains "SENTINEL"
}

@test "the realtime app key and secret never reach the output, in any run" {
    stub_docker
    deploy --env staging --dir co --repo "$ORIGIN"
    assert_success
    id="$(grep '^REVERB_APP_ID=' "$CO/src/.env" | cut -d= -f2-)"
    key="$(grep '^REVERB_APP_KEY=' "$CO/src/.env" | cut -d= -f2-)"
    secret="$(grep '^REVERB_APP_SECRET=' "$CO/src/.env" | cut -d= -f2-)"
    refute_output_contains "$key"
    refute_output_contains "$secret"
    refute_output_contains "REVERB_APP_ID=$id"

    deploy --env staging --dir co --repo "$ORIGIN"
    assert_success
    refute_output_contains "$key"
    refute_output_contains "$secret"

    deploy --env staging --dir co --repo "$ORIGIN" --dry-run
    assert_success
    refute_output_contains "$key"
    refute_output_contains "$secret"

    stub_when docker 'compose up -d --wait reverb queue scheduler*' 1 'unhealthy'
    deploy --env staging --dir co --repo "$ORIGIN"
    assert_failure
    refute_output_contains "$key"
    refute_output_contains "$secret"
}
