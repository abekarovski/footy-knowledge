#!/bin/bash
#
# Deploys Footy Knowledge to a server over SSH, from the developer machine:
#
#   bash deploy/deploy.sh --env staging|production [--host H] [--ssh-user U] [--domain D] [--branch B] [--dir D]
#                         [--repo R]
#
#   --env       staging:    home-server, https://footy-knowledge.tail19737d.ts.net (TLS ends at the Tailscale Service,
#                           Traefik routes plain HTTP on "web")
#               production: footy-live-server (deploy), https://footy-knowledge.com (Cloudflare, Full (strict); Traefik
#                           serves the origin certificate on "websecure", deploy/traefik-setup.sh)
#   --host      SSH alias of the server (staging: home-server, production: footy-live-server)
#   --ssh-user  log in as this user instead of the alias's
#   --domain    the name the app is served on; Traefik routes it, Laravel builds its URLs and cookies for it
#   --branch    the branch the server checks out (default: main)
#   --dir       the checkout on the server, relative to the login user's home
#               (staging: Projects/footy-knowledge, production: footy-knowledge)
#   --repo      the git remote the server clones (staging: git@github.com:abekarovski/footy-knowledge.git,
#               production: https://github.com/abekarovski/footy-knowledge.git, public, no key on the server)
#
# What it does on the server, in one SSH session, no sudo:
#   1. clones the repo, or fast-forwards the checkout to origin/<branch> (stops when the checkout has local changes);
#   2. writes docker-compose.yml from this machine's docker/compose/docker-compose.server.yml, .env (LOG_ROOT),
#      the Traefik labels for --domain, and creates the env files once (MySQL passwords generated on the server;
#      existing files and the database volume are never replaced). src/.env gets the environment's values every run;
#   3. creates the footy-knowledge network and connects the server's Traefik (traefik-reverse-proxy-*) to it;
#   4. builds the images, composer install --no-dev, npm ci, npm run build, APP_KEY once, migrate, db:seed, optimize;
#   5. docker compose up -d, then checks /up through the server's Traefik for --domain.
# Safe to run again: every re-run is the update.

set -euo pipefail

die() { printf 'ERROR: %s\n' "$*" >&2; exit 1; }
usage() { sed -n '3,/^[^#]/p' "${BASH_SOURCE[0]}" | sed '$d' | sed 's/^# \{0,1\}//'; exit "${1:-1}"; }

env="" host="" ssh_user="" domain="" branch="main" dir="" repo=""
while [ $# -gt 0 ]; do
    case "$1" in
        --env|--host|--ssh-user|--domain|--branch|--dir|--repo)
            [ $# -ge 2 ] || die "$1 needs a value"
            v="${1#--}"; declare "${v//-/_}=$2"; shift ;;
        -h|--help) usage 0 ;;
        *) die "unknown argument: $1 (see --help)" ;;
    esac
    shift
done

case "$env" in
    staging)
        : "${host:=home-server}" "${domain:=footy-knowledge.tail19737d.ts.net}" "${dir:=Projects/footy-knowledge}"
        : "${repo:=git@github.com:abekarovski/footy-knowledge.git}"
        entrypoint=web tls=false ;;
    production)
        : "${host:=footy-live-server}" "${domain:=footy-knowledge.com}" "${dir:=footy-knowledge}"
        : "${repo:=https://github.com/abekarovski/footy-knowledge.git}"
        entrypoint=websecure tls=true ;;
    *) die "--env staging|production is required (see --help)" ;;
esac
ssh_args=(-o BatchMode=yes)
[ -z "$ssh_user" ] || ssh_args+=(-l "$ssh_user")

REPO_ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
COMPOSE_FILE="$REPO_ROOT/docker/compose/docker-compose.server.yml"
[ -f "$COMPOSE_FILE" ] || die "missing $COMPOSE_FILE"

echo "deploy ($env): $repo ($branch) -> ${ssh_user:+$ssh_user@}$host:~/$dir, served as https://$domain"

{
    printf 'APP_ENV_NAME=%q DIR=%q BRANCH=%q REPO=%q DOMAIN=%q ENTRYPOINT=%q TLS=%q\n' \
        "$env" "$dir" "$branch" "$repo" "$domain" "$entrypoint" "$tls"
    printf 'COMPOSE_B64=%q\n' "$(base64 -w0 "$COMPOSE_FILE")"
    cat <<'REMOTE'
set -euo pipefail
step() { printf '\n==> %s\n' "$*"; }
die() { printf 'ERROR: %s\n' "$*" >&2; exit 1; }

step "Checkout"
cd ~
if [ -d "$DIR/.git" ]; then
    cd "$DIR"
    [ -z "$(git status --porcelain --untracked-files=no)" ] || { git status --short; die "~/$DIR has local changes: resolve them first."; }
    git fetch --quiet origin
    git checkout --quiet "$BRANCH"
    git merge --ff-only --quiet "origin/$BRANCH"
else
    git clone --quiet --branch "$BRANCH" "$REPO" "$DIR"
    cd "$DIR"
fi
echo "at $(git log -1 --format='%h %s')"

step "Configuration"
LOG_ROOT="$HOME/logs/footy-knowledge"
printf '%s' "$COMPOSE_B64" | base64 -d > docker-compose.yml
printf 'LOG_ROOT=%s\n' "$LOG_ROOT" > .env
mkdir -p "$LOG_ROOT/php" "$LOG_ROOT/nginx" "$LOG_ROOT/mysql"
# The containers run as different users; mysql takes its folder over once it is 777, so only change what isn't.
for d in "$LOG_ROOT/php" "$LOG_ROOT/nginx" "$LOG_ROOT/mysql"; do
    [ "$(stat -c %a "$d")" = 777 ] || chmod 777 "$d"
done

cat > docker/labels/traefik.labels <<LABELS
traefik.enable=true
traefik.http.routers.footy-knowledge.rule=Host(\`$DOMAIN\`)
traefik.http.routers.footy-knowledge.entrypoints=$ENTRYPOINT
traefik.http.routers.footy-knowledge.tls=$TLS
traefik.docker.network=footy-knowledge
traefik.http.services.footy-knowledge.loadbalancer.server.port=8080
LABELS

secret() { head -c 64 /dev/urandom | base64 -w0 | tr -dc 'A-Za-z0-9' | head -c 32; }
if [ ! -f docker/env/mysql.env ]; then
    docker volume inspect footy-knowledge-db >/dev/null 2>&1 \
        && die "volume footy-knowledge-db exists but docker/env/mysql.env does not: its passwords are unknown."
    umask 077
    printf 'MYSQL_DATABASE=footy_knowledge\nMYSQL_USER=footy\nMYSQL_PASSWORD=%s\nMYSQL_ROOT_PASSWORD=%s\n' \
        "$(secret)" "$(secret)" > docker/env/mysql.env
    umask 022
    echo "created docker/env/mysql.env (generated passwords)"
fi
[ -f docker/env/php.env ] || { printf 'XDEBUG_ENABLED=false\n' > docker/env/php.env; echo "created docker/env/php.env"; }
[ -f docker/env/artisan.env ] || { printf 'XDEBUG_ENABLED=false\n' > docker/env/artisan.env; echo "created docker/env/artisan.env"; }
if [ ! -f src/.env ]; then
    (umask 077; cp src/.env.example src/.env)
    echo "created src/.env from src/.env.example"
fi

# KEY=value in src/.env: replaced when present, appended when not.
set_env() {
    local key="$1" value="$2"
    if grep -q "^$key=" src/.env; then
        local tmp; tmp="$(mktemp)"
        awk -v k="$key" -v v="$value" 'index($0, k "=") == 1 { print k "=" v; next } { print }' src/.env > "$tmp"
        cat "$tmp" > src/.env && rm -f "$tmp"
    else
        printf '%s=%s\n' "$key" "$value" >> src/.env
    fi
}
db_password="$(grep '^MYSQL_PASSWORD=' docker/env/mysql.env | cut -d= -f2-)"
set_env APP_ENV "$APP_ENV_NAME"
set_env APP_DEBUG false
set_env APP_URL "https://$DOMAIN"
# Staging: Traefik passes X-Forwarded-Proto: http (the TLS ends before it), so asset URLs are pinned to https.
set_env ASSET_URL "https://$DOMAIN"
set_env LOG_LEVEL info
set_env DB_HOST mysql
set_env DB_DATABASE footy_knowledge
set_env DB_USERNAME footy
set_env DB_PASSWORD "$db_password"
set_env SESSION_DOMAIN "$DOMAIN"
set_env SESSION_SECURE_COOKIE true
set_env SANCTUM_STATEFUL_DOMAINS "$DOMAIN"
echo "src/.env: APP_ENV=$APP_ENV_NAME, APP_URL=https://$DOMAIN"

step "Network and Traefik"
docker network inspect footy-knowledge >/dev/null 2>&1 || { docker network create --driver bridge footy-knowledge >/dev/null; echo "created network footy-knowledge"; }
traefik="$(docker ps --format '{{.Names}}' | grep '^traefik-reverse-proxy' | head -n 1 || true)"
[ -n "$traefik" ] || die "no running traefik-reverse-proxy container on this server."
if docker inspect "$traefik" --format '{{range $k, $v := .NetworkSettings.Networks}}{{$k}} {{end}}' | tr ' ' '\n' | grep -qx footy-knowledge; then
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
docker compose restart php nginx

step "Health"
# Through this server's Traefik, not the public name: staging on "web" (http), production on "websecure" with
# the origin certificate (-k: only Cloudflare trusts it).
if [ "$TLS" = true ]; then
    check=(curl -sk --resolve "$DOMAIN:443:127.0.0.1" -o /dev/null -w '%{http_code}' "https://$DOMAIN/up")
else
    check=(curl -s -H "Host: $DOMAIN" -o /dev/null -w '%{http_code}' http://127.0.0.1/up)
fi
code=""
for _ in $(seq 1 60); do
    code="$("${check[@]}" || true)"
    [ "$code" = 200 ] && break
    sleep 2
done
docker compose ps
[ "$code" = 200 ] || { docker compose logs --tail 40 php nginx; die "/up through Traefik for $DOMAIN answered $code, not 200."; }
echo "Traefik ($ENTRYPOINT) -> nginx -> php: /up 200 for $DOMAIN"
REMOTE
# The script goes to a file first: commands inside it (docker compose run) would otherwise read the rest of it
# from stdin.
} | ssh "${ssh_args[@]}" "$host" 'f="$(mktemp)"; trap "rm -f \"$f\"" EXIT; cat > "$f"; bash "$f" </dev/null'

printf '\ndeployed (%s) to %s: https://%s\n' "$env" "$host" "$domain"
