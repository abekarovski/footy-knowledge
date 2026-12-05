#!/bin/bash
#
# One command to a working checkout:  bash init.sh [local|testing]   (default: local)
#
# Run it as your normal user, never with sudo: it calls sudo itself, only to add local-footy-knowledge.com to /etc/hosts
# and only when the line is missing.
#
# local:   env files, the realtime keys in src/.env, log directories, /etc/hosts, shell aliases, shared Traefik,
#          network (Traefik attached), ports, build, composer install, npm ci + build, app keys (only when empty),
#          migrations, seeding (idempotent), up (with the reverb, queue and scheduler services), health checks.
# testing: env files + images for running the test suite on its own network.
# Safe to run any number of times: existing env files, keys, data and volumes are never touched. The one change to
# an existing src/.env is deploy/env-keys.sh's: it adds the missing BROADCAST_CONNECTION and REVERB_* keys, generates
# the Reverb app id, key and secret when empty, and rewrites BROADCAST_CONNECTION=log (what src/.env.example had before
# Reverb) to reverb; it says so and prints no secret.

set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
MARKER="footy-knowledge"
DOMAIN="local-footy-knowledge.com"
# Overridable only to test install_hosts against a scratch file.
HOSTS_FILE="${HOSTS_FILE:-/etc/hosts}"
TRAEFIK_DIR="${TRAEFIK_DIR:-$HOME/Projects/traefik}"

LOG_ROOT="$SCRIPT_DIR/../logs/footy-knowledge"
LOG_DIRS=("$LOG_ROOT/php" "$LOG_ROOT/nginx" "$LOG_ROOT/mysql")

# Host ports published by docker-compose.local.yml, VAR:default. A value already in .env wins while it is usable.
PORT_VARS=(NGINX_HTTP_PORT:8090 MYSQL_PORT:3309)

log() { printf '\n==> %s\n' "$*"; }
warn() { printf '!!  %s\n' "$*" >&2; }
die() { printf 'ERROR: %s\n' "$*" >&2; exit 1; }

env="${1:-local}"
case "$env" in
    local|testing) ;;
    *) die "Invalid environment '$env'. Please choose one of: local or testing." ;;
esac

cd "$SCRIPT_DIR"

if [ "$(id -u)" -eq 0 ] && [ "$env" = local ]; then
    die "run this as your normal user, not root or via sudo (it asks for sudo itself where needed)."
fi

case "$env" in
    local) network_name="footy-knowledge" ;;
    testing) network_name="footy-knowledge-testing" ;;
esac

check_tools() {
    command -v docker >/dev/null || die "docker is not installed (https://docs.docker.com/engine/install/)."
    docker compose version >/dev/null 2>&1 || die "the docker compose plugin is missing."
    docker info >/dev/null 2>&1 || die "cannot talk to the Docker daemon: is it running, and is $(id -un) in the docker group?"
    if [ "$env" = local ]; then
        command -v curl >/dev/null || die "curl is not installed."
        command -v ss >/dev/null || die "ss (iproute2) is not installed."
    fi
}

as_root() {
    if [ "$(id -u)" -eq 0 ]; then
        "$@"
    else
        command -v sudo >/dev/null || die "sudo is not installed; run as root: $*"
        sudo "$@"
    fi
}

# Copy an example file unless the target exists: hand-made env files are never overwritten.
copy_example() {
    local src="$1" dst="$2"
    [ -f "$dst" ] && return 0
    [ -f "$src" ] || die "missing $src"
    cp "$src" "$dst"
    echo "created $dst"
}

ensure_env_files() {
    local pair
    for pair in \
        "docker/env/php.env.example:docker/env/php.env" \
        "docker/env/artisan.env.example:docker/env/artisan.env" \
        "docker/env/mysql.env.example:docker/env/mysql.env" \
        "docker/env/mysql.testing.env.example:docker/env/mysql.testing.env" \
        "docker/labels/traefik.labels.example:docker/labels/traefik.labels" \
        "docker/labels/traefik.reverb.labels.example:docker/labels/traefik.reverb.labels" \
        "src/.env.example:src/.env" \
        "src/.env.testing.example:src/.env.testing"; do
        copy_example "${pair%%:*}" "${pair##*:}"
    done
}

# docker-compose.yml is a generated copy (gitignored), safe to refresh every run.
select_compose_file() {
    cp "docker/compose/docker-compose.$env.yml" docker-compose.yml
}

ensure_directories() {
    mkdir -p "${LOG_DIRS[@]}"
    # The containers run as different users (laravel, nginx, mysql): let all of them write their logs. The mysql
    # container takes its folder over (uid 999) once it is 777, so only folders that are not 777 yet are changed.
    local dir
    for dir in "${LOG_DIRS[@]}"; do
        if [ "$(stat -c %a "$dir")" != 777 ]; then
            chmod 777 "$dir" || die "cannot make $dir writable for the containers (owner: $(stat -c %U "$dir"))."
        fi
    done
}

install_hosts() {
    local want="127.0.0.1 $DOMAIN" stale
    # A block this script wrote for an older domain (e.g. footy-knowledge.com, the public domain, before the local one
    # got its own name) is rewritten in place, so the old name stops pointing at this machine.
    stale="$(awk -v m="# $MARKER" -v want="$want" 'prev == m && $0 != want { print; exit } { prev = $0 }' "$HOSTS_FILE")"
    if [ -n "$stale" ]; then
        echo "sudo is needed to replace '$stale' with '$want' in $HOSTS_FILE"
        as_root sed -i "/^# ${MARKER}\$/{n;s/^.*\$/${want}/}" "$HOSTS_FILE" \
            || die "could not write $HOSTS_FILE. Replace '$stale' with '$want' yourself."
        echo "replaced in $HOSTS_FILE: '$stale' -> '$want'"
        return
    fi
    if grep -Eq "^[[:space:]]*127\.0\.0\.1[[:space:]]+([^#]*[[:space:]])?${DOMAIN//./\\.}([[:space:]]|$)" "$HOSTS_FILE"; then
        echo "$HOSTS_FILE already has $DOMAIN"
        return
    fi
    if grep -Eq "^[[:space:]]*[0-9a-fA-F:.]+[[:space:]]+([^#]*[[:space:]])?${DOMAIN//./\\.}([[:space:]]|$)" "$HOSTS_FILE"; then
        warn "$DOMAIN is already in $HOSTS_FILE with another address; leaving it (127.0.0.1 is what this project expects)."
        return
    fi
    echo "sudo is needed to add $DOMAIN to $HOSTS_FILE"
    printf '\n# %s\n%s\n' "$MARKER" "$want" | as_root tee -a "$HOSTS_FILE" >/dev/null \
        || die "could not write $HOSTS_FILE. Add this line yourself: $want"
    echo "added to $HOSTS_FILE: $want"
}

# ~/.bash_aliases gets one managed block that sources this repo's .bash_aliases (rewritten each run).
install_aliases() {
    local file="$HOME/.bash_aliases" begin="# >>> $MARKER >>>" end="# <<< $MARKER <<<"
    touch "$file"
    sed -i "/^$begin\$/,/^$end\$/d" "$file"
    {
        echo "$begin"
        echo "[ -f \"$SCRIPT_DIR/.bash_aliases\" ] && . \"$SCRIPT_DIR/.bash_aliases\""
        echo "$end"
    } >> "$file"
    if ! grep -qs "bash_aliases" "$HOME/.bashrc"; then
        printf '\n[ -f ~/.bash_aliases ] && . ~/.bash_aliases\n' >> "$HOME/.bashrc"
    fi
    echo "aliases installed in $file (d-footy, start-footy, artisan-footy, ...)"
}

traefik_container() { docker ps --format '{{.Names}}' | grep '^traefik-reverse-proxy' | head -n 1 || true; }

ensure_traefik() {
    if [ -n "$(traefik_container)" ]; then
        echo "traefik is running"
    elif [ -f "$TRAEFIK_DIR/init.sh" ]; then
        (cd "$TRAEFIK_DIR" && bash init.sh) \
            || warn "traefik failed to start; https://$DOMAIN will not work, http://localhost:<NGINX_HTTP_PORT> will."
    else
        warn "no traefik checkout at $TRAEFIK_DIR (set TRAEFIK_DIR); only http://localhost:<NGINX_HTTP_PORT> will work."
    fi
}

ensure_network() {
    if docker network inspect "$network_name" >/dev/null 2>&1; then
        echo "network $network_name already exists"
    else
        docker network create --driver bridge "$network_name" >/dev/null
        echo "created network $network_name"
    fi
}

# Traefik's own compose file does not list this network, so it is connected at runtime. A recreated Traefik
# container loses the connection: run this script (or start-footy) again.
attach_traefik() {
    local traefik
    traefik="$(traefik_container)"
    if [ -z "$traefik" ]; then
        warn "traefik is not running: https://$DOMAIN will not answer until it is."
        return 0
    fi
    if docker inspect "$traefik" --format '{{range $k, $v := .NetworkSettings.Networks}}{{$k}} {{end}}' | tr ' ' '\n' | grep -qx "$network_name"; then
        echo "traefik is already on network $network_name"
    else
        docker network connect "$network_name" "$traefik"
        echo "connected traefik to network $network_name"
    fi
}

port_busy() { [ -n "$(ss -Hltn "sport = :$1" 2>/dev/null)" ]; }

port_is_ours() {
    docker ps --filter "label=com.docker.compose.project=$MARKER" --format '{{.Ports}}' \
        | grep -Eq "(:|^|, )$1->"
}

port_usable() {
    local var="$1" port="$2"
    if port_busy "$port" && ! port_is_ours "$port"; then
        return 1
    fi
    if grep -v "^$var=" .env | grep -Eq "^[A-Za-z_]+=$port\$"; then
        return 1
    fi
    return 0
}

# Writes one free host port per variable to .env (docker compose reads it for ${VAR:-default}).
ensure_ports() {
    local pair var default port current
    touch .env
    for pair in "${PORT_VARS[@]}"; do
        var="${pair%%:*}"
        default="${pair##*:}"
        current="$({ grep "^$var=" .env || true; } | tail -1 | cut -d= -f2-)"
        if [ -n "$current" ] && port_usable "$var" "$current"; then
            continue
        fi
        port="$default"
        while ! port_usable "$var" "$port"; do port=$((port + 1)); done
        if [ -n "$current" ]; then
            sed -i "s/^$var=.*/$var=$port/" .env
            echo "port $current (from .env) is taken by another program; moved $var to $port"
        else
            printf '%s=%s\n' "$var" "$port" >> .env
            if [ "$port" != "$default" ]; then
                echo "port $default is taken by another program; using $port for $var"
            fi
        fi
    done
}

dotenv_value() { { grep "^$1=" "$2" || true; } | tail -1 | cut -d= -f2-; }

artisan() { docker compose run --rm -T artisan "$@"; }

bootstrap_app() {
    docker compose run --rm -T composer install
    docker compose run --rm -T npm ci
    docker compose run --rm -T npm run build

    # Keys are generated once; regenerating would log everybody out.
    if [ -z "$(dotenv_value APP_KEY src/.env)" ]; then
        artisan key:generate
    else
        echo "APP_KEY already set"
    fi
    if [ -z "$(dotenv_value APP_KEY src/.env.testing)" ]; then
        artisan key:generate --env=testing
    else
        echo "APP_KEY (testing) already set"
    fi

    artisan migrate --force

    # The seeders are idempotent: a re-run changes nothing (tests/Feature/Content/ContentSyncTest.php).
    artisan db:seed --force
}

http_code() { curl -s -o /dev/null -w '%{http_code}' "$@" 2>/dev/null || true; }

wait_for_site() {
    local url="$1"
    printf 'waiting for %s ' "$url"
    for _ in $(seq 1 60); do
        if [ "$(http_code "$url")" = 200 ]; then
            echo " up"
            return 0
        fi
        printf '.'
        sleep 2
    done
    echo
    docker compose ps >&2 || true
    docker compose logs --tail 40 php nginx >&2 || true
    die "the site did not answer within 2 minutes (see the log above)."
}

log "Checking tools"
check_tools

log "Environment files"
ensure_env_files
bash deploy/env-keys.sh src/.env

log "Compose file ($env)"
select_compose_file

log "Log directories"
ensure_directories

if [ "$env" = local ]; then
    log "Hosts file"
    install_hosts

    log "Shell aliases"
    install_aliases

    log "Traefik"
    ensure_traefik
fi

log "Docker network"
ensure_network
if [ "$env" = local ]; then
    attach_traefik
fi

if [ "$env" = local ]; then
    log "Ports"
    ensure_ports
    echo "web: $(dotenv_value NGINX_HTTP_PORT .env), db: $(dotenv_value MYSQL_PORT .env)"
fi

log "Building images"
docker compose build

if [ "$env" != local ]; then
    exit 0
fi

log "Dependencies, keys and database"
bootstrap_app

log "Starting the stack"
docker compose up -d

log "Health check"
WEB_PORT="$(dotenv_value NGINX_HTTP_PORT .env)"
wait_for_site "http://localhost:$WEB_PORT/up"
# -k: Traefik serves its default certificate, which does not cover local-footy-knowledge.com.
traefik_code="$(http_code -k "https://$DOMAIN/up")"
if [ "$traefik_code" = 200 ]; then
    via_traefik="ok"
else
    via_traefik="not reachable, HTTP $traefik_code (is Traefik up and $DOMAIN in /etc/hosts?)"
fi

cat <<MSG

Ready ($env):
  Site     https://$DOMAIN/   (via Traefik: $via_traefik; accept the certificate warning)
           http://localhost:$WEB_PORT/
  Logs     docker compose logs -f php
           docker compose logs -f reverb queue scheduler
  Aliases  open a new terminal (or: source ~/.bash_aliases), then d-footy | start-footy | artisan-footy ...
MSG
