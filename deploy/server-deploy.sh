#!/bin/bash
#
# Deploys Footy Knowledge on the server it runs on: by the deploy workflows' self-hosted runner
# (.github/workflows/deploy-on-*.yml), or by deploy/deploy.sh over SSH from the developer machine:
#
#   bash deploy/server-deploy.sh --env staging|production [--ref R] [--dir D] [--repo URL] [--domain D] [--dry-run]
#
#   --env      staging:    https://footy-knowledge.tail19737d.ts.net (TLS ends at the Tailscale Service, Traefik
#                          routes plain HTTP on "web")
#              production: https://footy-knowledge.com (Cloudflare, Full (strict); Traefik serves the origin
#                          certificate on "websecure", deploy/traefik-setup.sh)
#   --ref      what to deploy: a tag, a branch of origin or a commit SHA, checked out detached
#              (staging default: main; production default: the commit already checked out, a redeploy; without a
#              checkout yet, production stops before the clone: the first production deploy needs --ref <tag>)
#   --dir      the checkout, absolute or relative to $HOME (default: $FOOTY_CHECKOUT when set, else
#              staging: Projects/footy-knowledge, production: footy-knowledge)
#   --repo     the git remote cloned when the checkout does not exist yet (staging:
#              git@github.com:abekarovski/footy-knowledge.git, production:
#              https://github.com/abekarovski/footy-knowledge.git, public, no key on the server)
#   --domain   the name the app is served on; Traefik routes it, Laravel builds its URLs and cookies for it
#   --dry-run  changes nothing (no clone, fetch, checkout, file or container): prints the settings and the state
#              (HEAD and whether the checkout is clean, the commit --ref resolves to with what is fetched, the
#              footy-knowledge-db volume's creation time, the sha256 of docker/env/mysql.env, whether APP_KEY is
#              set with a short sha256 fingerprint, the mtime of the frontend build's manifest.json, the pending
#              migrations, the state of the reverb, queue and scheduler containers, the Traefik container, the /up
#              code).
#              Run it before and after a deploy to compare.
#
# What it does, as the user that owns the checkout, no sudo:
#   1. takes a lock on <dir>.deploy.lock next to the checkout (e.g. ~/footy-knowledge.deploy.lock; one deploy at a
#      time: while another deploy holds it, waits up to $FOOTY_DEPLOY_LOCK_WAIT seconds, default 900, then stops with
#      "another deploy is running"; the workflows time out after 30 minutes); clones the repo when the checkout does
#      not exist; stops when the checkout has local changes; fetches (tags moved on origin are updated, branches
#      deleted on origin are dropped), stops when the commit --ref resolves to has no deploy/server-deploy.sh (it
#      predates this deploy; the checkout stays where it is), checks that commit out (detached HEAD), then hands over
#      to that commit's own copy of this script for the rest;
#   2. writes docker-compose.yml from the checkout's docker/compose/docker-compose.server.yml, .env (LOG_ROOT), the
#      Traefik labels for --domain (traefik.labels for the app, traefik.reverb.labels for the websocket: only /app/
#      goes to Reverb), and creates the env files once (MySQL passwords generated here; existing files and the
#      database volume are never replaced). src/.env gets the environment's values every run (APP_ENV,
#      APP_DEBUG=false, APP_URL, ASSET_URL, LOG_LEVEL=info, DB_HOST, DB_DATABASE, DB_USERNAME, DB_PASSWORD,
#      SESSION_DOMAIN, SESSION_SECURE_COOKIE=true, SANCTUM_STATEFUL_DOMAINS, BROADCAST_CONNECTION=reverb,
#      REVERB_HOST=reverb, REVERB_PORT=8080, REVERB_SCHEME=http): a hand edit of these keys on the server is
#      overwritten by the next deploy. REVERB_APP_ID, REVERB_APP_KEY and REVERB_APP_SECRET are generated once, when
#      empty or missing, and kept after that; the output says "generated" and never shows a value;
#   3. creates the footy-knowledge network and connects the server's Traefik (traefik-reverse-proxy-*) to it;
#   4. builds the images, composer install --no-dev, npm ci, npm run build, APP_KEY once, migrate, db:seed, optimize;
#   5. docker compose up -d, restarts php, nginx, reverb, queue and scheduler (they read the code and the caches
#      at start), waits until reverb, queue and scheduler are healthy, then checks /up through the server's Traefik
#      for --domain and a websocket handshake on /app/<REVERB_APP_KEY> through it (HTTP 101); prints the deployed
#      commit. Every deploy restarts reverb and drops every open socket; the browsers reconnect on their own.
# Never runs artisan up/down, git clean, docker compose down or removes a volume: maintenance mode, untracked files
# and the database stay as they are. Prints no secret (MySQL passwords, APP_KEY): the workflow logs are public. Safe to
# run again: every re-run is the update.
# The options of step 1 (--env, --ref, --dir, --repo) stay backward compatible: the runner calls the checkout's
# current copy, the previous deploy's version.

set -euo pipefail

step() { printf '\n==> %s\n' "$*"; }
die() { printf 'ERROR: %s\n' "$*" >&2; exit 1; }
usage() { sed -n '3,/^[^#]/p' "${BASH_SOURCE[0]}" | sed '$d' | sed 's/^# \{0,1\}//'; exit "${1:-1}"; }

args=("$@")
env="" ref="" dir="" repo="" domain="" dry_run=false
while [ $# -gt 0 ]; do
    case "$1" in
        --env|--ref|--dir|--repo|--domain)
            [ $# -ge 2 ] || die "$1 needs a value"
            v="${1#--}"; declare "$v=$2"; shift ;;
        --dry-run) dry_run=true ;;
        -h|--help) usage 0 ;;
        *) die "unknown argument: $1 (see --help)" ;;
    esac
    shift
done

case "$env" in
    staging)
        : "${domain:=footy-knowledge.tail19737d.ts.net}" "${dir:=${FOOTY_CHECKOUT:-Projects/footy-knowledge}}"
        : "${repo:=git@github.com:abekarovski/footy-knowledge.git}" "${ref:=main}"
        entrypoint=web tls=false ;;
    production)
        : "${domain:=footy-knowledge.com}" "${dir:=${FOOTY_CHECKOUT:-footy-knowledge}}"
        : "${repo:=https://github.com/abekarovski/footy-knowledge.git}"
        entrypoint=websecure tls=true ;;
    *) die "--env staging|production is required (see --help)" ;;
esac
case "$dir" in
    /*) ;;
    *) dir="$HOME/$dir" ;;
esac
# Next to the checkout, not in it: the lock is taken before the first clone.
lock_file="${dir%/}.deploy.lock"
lock_wait="${FOOTY_DEPLOY_LOCK_WAIT:-900}"
[[ "$lock_wait" =~ ^[0-9]+$ ]] || die "FOOTY_DEPLOY_LOCK_WAIT=$lock_wait is no number of seconds."

# The commit <ref> names with what is fetched: a tag, a branch of origin, then a commit.
resolve() {
    local r
    for r in "refs/tags/$1" "refs/remotes/origin/$1" "$1"; do
        git rev-parse --verify --quiet "$r^{commit}" && return 0
    done
    return 1
}

# The /up check through this server's Traefik, not the public name: staging on "web" (http), production on
# "websecure" with the origin certificate (-k: only Cloudflare trusts it).
if [ "$tls" = true ]; then
    check=(curl -sk --resolve "$domain:443:127.0.0.1" -o /dev/null -w '%{http_code}' "https://$domain/up")
else
    check=(curl -s -H "Host: $domain" -o /dev/null -w '%{http_code}' http://127.0.0.1/up)
fi

if [ "$dry_run" = true ]; then
    echo "dry run: nothing is changed"
    echo "env: $env"
    echo "dir: $dir"
    echo "repo: $repo"
    echo "domain: $domain (Traefik entrypoint $entrypoint, tls=$tls)"
    echo "ref: ${ref:-(the commit already checked out)}"
    if [ -d "$dir/.git" ]; then
        cd "$dir"
        echo "HEAD: $(git rev-parse HEAD) ($(git describe --tags --always))"
        if [ -z "$(git status --porcelain --untracked-files=no)" ]; then echo "clean: yes"; else echo "clean: no"; fi
        if [ -n "$ref" ]; then
            echo "target: $ref -> $(resolve "$ref" || echo "not found in what is fetched")"
        fi
    elif [ "$env" = production ] && [ -z "$ref" ]; then
        echo "checkout: missing (a deploy stops: give --ref <tag> for the first production deploy)"
    else
        echo "checkout: missing (a deploy clones $repo)"
    fi
    created="$(docker volume inspect footy-knowledge-db --format '{{.CreatedAt}}' 2>/dev/null)" || created=""
    echo "volume footy-knowledge-db created: ${created:-missing}"
    if [ -f docker/env/mysql.env ] && [ -d "$dir/.git" ]; then
        echo "mysql.env sha256: $(sha256sum docker/env/mysql.env | cut -c1-64)"
    else
        echo "mysql.env: missing"
    fi
    key=""
    [ -d "$dir/.git" ] && [ -f src/.env ] && key="$(grep '^APP_KEY=' src/.env | cut -d= -f2- || true)"
    if [ -n "$key" ]; then
        echo "APP_KEY: set (sha256 $(printf '%s' "$key" | sha256sum | cut -c1-12))"
    else
        echo "APP_KEY: not set"
    fi
    unset key
    if [ -d "$dir/.git" ] && [ -f src/public/build/manifest.json ]; then
        echo "manifest.json mtime: $(stat -c %y src/public/build/manifest.json)"
    else
        echo "manifest.json: missing"
    fi
    services=""
    if [ -d "$dir/.git" ] && [ -f docker-compose.yml ]; then
        # Captured first: grep -q stops at the first match, which under pipefail could fail on the writer's SIGPIPE.
        services="$(docker compose ps --status running --services 2>/dev/null || true)"
    fi
    all_services=""
    if [ -d "$dir/.git" ] && [ -f docker-compose.yml ]; then
        all_services="$(docker compose ps -a --format '{{.Service}} {{.Status}}' 2>/dev/null || true)"
    fi
    for svc in reverb queue scheduler; do
        # Every line is read (no early exit), so the writer never meets a closed pipe.
        state="$(awk -v s="$svc" '$1 == s { sub(/^[^ ]+ /, ""); print }' <<<"$all_services")"
        state="${state%%$'\n'*}"
        echo "$svc: ${state:-not created}"
    done
    if grep -qx php <<<"$services"; then
        echo "pending migrations:"
        docker compose exec -T php php artisan migrate:status --pending --no-ansi 2>&1 || true
    else
        echo "pending migrations: unknown (php is not running)"
    fi
    traefik="$(docker ps --format '{{.Names}}' | grep '^traefik-reverse-proxy' | head -n 1 || true)"
    echo "traefik: ${traefik:-none running}"
    echo "/up: $("${check[@]}" || true)"
    exit 0
fi

if [ "${FOOTY_DEPLOY_STAGE:-}" != 2 ]; then
    step "Checkout"
    # One deploy at a time per checkout (runner and manual), also around the first clone. fd 9 stays open through
    # the hand-over below.
    mkdir -p "${lock_file%/*}"
    exec 9>"$lock_file"
    if ! flock -n 9; then
        echo "waiting up to $lock_wait s for the running deploy in $dir (lock $lock_file)"
        flock -w "$lock_wait" 9 || die "another deploy is running in $dir (lock $lock_file), still after $lock_wait s."
    fi
    if [ ! -d "$dir/.git" ]; then
        # Production's default is a redeploy of the commit checked out: without a checkout, a clone would deploy the
        # default branch's tip instead.
        [ "$env" != production ] || [ -n "$ref" ] \
            || die "no checkout in $dir yet: give --ref <tag> for the first production deploy."
        git clone --quiet "$repo" "$dir"
    fi
    cd "$dir"
    [ -z "$(git status --porcelain --untracked-files=no)" ] || { git status --short; die "$dir has local changes: resolve them first."; }
    # --force: a tag moved on origin replaces the local one instead of failing every later fetch. --prune: a branch
    # deleted on origin is no longer a --ref (tags are kept: --tags exempts them from pruning).
    git fetch --quiet --prune --tags --force origin
    if [ -n "$ref" ]; then
        sha="$(resolve "$ref")" || die "--ref $ref is no tag, branch of origin or commit."
    else
        sha="$(git rev-parse HEAD)"
    fi
    # Before the checkout: a commit without this script can't be deployed, and the checkout must stay where it is.
    git cat-file -e "$sha:deploy/server-deploy.sh" 2>/dev/null \
        || die "commit $sha has no deploy/server-deploy.sh: it predates this deploy."
    git checkout --quiet --detach "$sha"
    echo "at $(git log -1 --format='%h %s')"
    # The rest runs the deployed commit's own copy of this script.
    export FOOTY_DEPLOY_STAGE=2
    exec bash "$dir/deploy/server-deploy.sh" "${args[@]}"
fi

# Stage 2, from the deployed commit: only after stage 1, which holds the lock on fd 9.
cd "$dir"
flock -n 9 2>/dev/null || die "FOOTY_DEPLOY_STAGE=2 is set but this process holds no deploy lock: run without it."
unset FOOTY_DEPLOY_STAGE

step "Configuration"
LOG_ROOT="$HOME/logs/footy-knowledge"
cp docker/compose/docker-compose.server.yml docker-compose.yml
printf 'LOG_ROOT=%s\n' "$LOG_ROOT" > .env
mkdir -p "$LOG_ROOT/php" "$LOG_ROOT/nginx" "$LOG_ROOT/mysql"
# The containers run as different users; mysql takes its folder over once it is 777, so only change what isn't.
for d in "$LOG_ROOT/php" "$LOG_ROOT/nginx" "$LOG_ROOT/mysql"; do
    [ "$(stat -c %a "$d")" = 777 ] || chmod 777 "$d"
done

cat > docker/labels/traefik.labels <<LABELS
traefik.enable=true
traefik.http.routers.footy-knowledge.rule=Host(\`$domain\`)
traefik.http.routers.footy-knowledge.entrypoints=$entrypoint
traefik.http.routers.footy-knowledge.tls=$tls
traefik.docker.network=footy-knowledge
traefik.http.services.footy-knowledge.loadbalancer.server.port=8080
LABELS

# Only /app/ goes to Reverb; its /apps/* HTTP API stays inside the network. Higher priority than the app's router.
cat > docker/labels/traefik.reverb.labels <<LABELS
traefik.enable=true
traefik.http.routers.footy-knowledge-reverb.rule=Host(\`$domain\`) && PathPrefix(\`/app/\`)
traefik.http.routers.footy-knowledge-reverb.priority=100
traefik.http.routers.footy-knowledge-reverb.entrypoints=$entrypoint
traefik.http.routers.footy-knowledge-reverb.tls=$tls
traefik.http.routers.footy-knowledge-reverb.service=footy-knowledge-reverb
traefik.docker.network=footy-knowledge
traefik.http.services.footy-knowledge-reverb.loadbalancer.server.port=8080
LABELS

secret() { head -c 64 /dev/urandom | base64 -w0 | tr -dc 'A-Za-z0-9' | head -c 32; }
if [ ! -f docker/env/mysql.env ]; then
    docker volume inspect footy-knowledge-db >/dev/null 2>&1 \
        && die "volume footy-knowledge-db exists but docker/env/mysql.env does not: its passwords are unknown."
    # The umask only for this file: the rest of the deploy keeps the server's.
    (umask 077; printf 'MYSQL_DATABASE=footy_knowledge\nMYSQL_USER=footy\nMYSQL_PASSWORD=%s\nMYSQL_ROOT_PASSWORD=%s\n' \
        "$(secret)" "$(secret)" > docker/env/mysql.env)
    echo "created docker/env/mysql.env (generated passwords)"
fi
[ -f docker/env/php.env ] || { printf 'XDEBUG_ENABLED=false\n' > docker/env/php.env; echo "created docker/env/php.env"; }
[ -f docker/env/artisan.env ] || { printf 'XDEBUG_ENABLED=false\n' > docker/env/artisan.env; echo "created docker/env/artisan.env"; }
if [ ! -f src/.env ]; then
    (umask 077; cp src/.env.example src/.env)
    echo "created src/.env from src/.env.example"
fi

# KEY=value in src/.env: replaced when present, appended when not. awk reads both from the environment: -v would
# turn backslashes in the value into escapes.
set_env() {
    local key="$1" value="$2"
    if grep -q "^$key=" src/.env; then
        local tmp; tmp="$(mktemp)"
        SET_ENV_KEY="$key" SET_ENV_VALUE="$value" awk '
            index($0, ENVIRON["SET_ENV_KEY"] "=") == 1 { print ENVIRON["SET_ENV_KEY"] "=" ENVIRON["SET_ENV_VALUE"]; next }
            { print }' src/.env > "$tmp"
        cat "$tmp" > src/.env && rm -f "$tmp"
    else
        printf '%s=%s\n' "$key" "$value" >> src/.env
    fi
}
db_password="$(grep '^MYSQL_PASSWORD=' docker/env/mysql.env | cut -d= -f2-)"
set_env APP_ENV "$env"
set_env APP_DEBUG false
set_env APP_URL "https://$domain"
# Staging: Traefik passes X-Forwarded-Proto: http (the TLS ends before it), so asset URLs are pinned to https.
set_env ASSET_URL "https://$domain"
set_env LOG_LEVEL info
set_env DB_HOST mysql
set_env DB_DATABASE footy_knowledge
set_env DB_USERNAME footy
set_env DB_PASSWORD "$db_password"
set_env SESSION_DOMAIN "$domain"
set_env SESSION_SECURE_COOKIE true
set_env SANCTUM_STATEFUL_DOMAINS "$domain"
unset db_password
echo "src/.env: APP_ENV=$env, APP_URL=https://$domain"

# The server publishes to Reverb inside the compose network, whatever the public host is. artisan optimize caches
# these, and reverb and queue read the cached config.
set_env BROADCAST_CONNECTION reverb
set_env REVERB_HOST reverb
set_env REVERB_PORT 8080
set_env REVERB_SCHEME http
# The app id, key and secret are generated once and kept; the key is public in the Pusher protocol, the secret is
# not, and neither is printed (the workflow logs are public).
env_value() { { grep "^$1=" src/.env || true; } | tail -n 1 | cut -d= -f2-; }
generate_once() {
    [ -z "$(env_value "$1")" ] || return 0
    set_env "$1" "$2"
    echo "src/.env: $1 generated"
}
generate_once REVERB_APP_ID "$(( $(od -An -N4 -tu4 /dev/urandom) % 900000 + 100000 ))"
generate_once REVERB_APP_KEY "$(secret | tr '[:upper:]' '[:lower:]' | head -c 20)"
generate_once REVERB_APP_SECRET "$(secret | tr '[:upper:]' '[:lower:]' | head -c 20)"

step "Network and Traefik"
docker network inspect footy-knowledge >/dev/null 2>&1 || { docker network create --driver bridge footy-knowledge >/dev/null; echo "created network footy-knowledge"; }
traefik="$(docker ps --format '{{.Names}}' | grep '^traefik-reverse-proxy' | head -n 1 || true)"
[ -n "$traefik" ] || die "no running traefik-reverse-proxy container on this server."
# Captured first: no pipe into grep -q, whose early exit could fail the check on the writer's SIGPIPE.
networks="$(docker inspect "$traefik" --format '{{range $k, $v := .NetworkSettings.Networks}}{{$k}} {{end}}')" \
    || networks=""
if [[ " $networks " == *" footy-knowledge "* ]]; then
    echo "$traefik is on network footy-knowledge"
else
    docker network connect footy-knowledge "$traefik"
    echo "connected $traefik to network footy-knowledge"
fi

step "Images"
docker compose --profile tools build --quiet

step "Dependencies and frontend"
docker compose run --rm -T composer install --no-dev --optimize-autoloader --no-interaction --no-progress --no-ansi
docker compose run --rm -T npm ci --no-audit --no-fund
docker compose run --rm -T npm run build

step "App key, database, caches"
artisan() { docker compose run --rm -T artisan "$@"; }
# On a new volume the image initialises MySQL with a socket-only server first: the healthcheck (socket) passes
# before the real server listens on TCP. Wait for TCP.
docker compose up -d --wait mysql
for _ in $(seq 1 60); do
    docker compose exec -T mysql mysqladmin ping --protocol=tcp -h 127.0.0.1 --silent >/dev/null 2>&1 && break
    sleep 2
done
docker compose exec -T mysql mysqladmin ping --protocol=tcp -h 127.0.0.1 --silent >/dev/null 2>&1 \
    || die "MySQL does not accept TCP connections after 2 minutes."
# Not optimize:clear: it also clears the database cache store, whose table does not exist before the first migrate.
artisan config:clear
artisan route:clear
if [ -z "$(grep '^APP_KEY=' src/.env | cut -d= -f2-)" ]; then
    artisan key:generate --force
else
    echo "APP_KEY already set"
fi
artisan migrate --force
artisan db:seed --force
artisan optimize

step "Start"
docker compose up -d --remove-orphans
# php-fpm reads the code at start; the caches above were built by the artisan container, so restart php for them.
# reverb, queue and scheduler are long-running PHP processes: they hold the code and the cached config they started
# with.
docker compose restart php nginx reverb queue scheduler
docker compose up -d --wait reverb queue scheduler \
    || { docker compose logs --tail 40 reverb queue scheduler; die "reverb, queue or scheduler is not healthy."; }

step "Health"
code=""
for _ in $(seq 1 60); do
    code="$("${check[@]}" || true)"
    [ "$code" = 200 ] && break
    sleep 2
done
docker compose ps
[ "$code" = 200 ] || { docker compose logs --tail 40 php nginx; die "/up through Traefik for $domain answered $code, not 200."; }
echo "Traefik ($entrypoint) -> nginx -> php: /up 200 for $domain"

# The websocket handshake through this server's Traefik: 101 Switching Protocols, then the connection stays open until
# curl's --max-time ends it (curl exits non-zero then; only the printed code counts). --http1.1: over https curl would
# negotiate HTTP/2 with Traefik's websecure entrypoint, which has no Connection/Upgrade headers, so Reverb never
# answers 101. The app key goes into the URL and is never printed.
app_key="$(env_value REVERB_APP_KEY)"
if [ "$tls" = true ]; then
    handshake=(curl -sk --http1.1 --resolve "$domain:443:127.0.0.1" "https://$domain/app/$app_key?protocol=7&client=js&version=8.6.0")
else
    handshake=(curl -s --http1.1 -H "Host: $domain" "http://127.0.0.1/app/$app_key?protocol=7&client=js&version=8.6.0")
fi
handshake+=(-H 'Connection: Upgrade' -H 'Upgrade: websocket' -H 'Sec-WebSocket-Version: 13'
    -H 'Sec-WebSocket-Key: dGhlIHNhbXBsZSBub25jZQ==' --max-time 3 -o /dev/null -w '%{http_code}')
unset app_key
code=""
for _ in $(seq 1 30); do
    code="$("${handshake[@]}" || true)"
    [ "$code" = 101 ] && break
    sleep 2
done
[ "$code" = 101 ] || { docker compose logs --tail 40 reverb; die "websocket handshake through Traefik for $domain answered $code, not 101."; }
echo "websocket handshake through Traefik: 101 for $domain"
printf '\ndeployed %s (%s) to %s: https://%s\n' "$(git rev-parse HEAD)" "$(git describe --tags --always)" "$env" "$domain"
