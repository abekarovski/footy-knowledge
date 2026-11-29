#!/bin/bash
#
# Switches Laravel's maintenance mode on or off for one environment, or shows its state, from the developer machine:
#
#   bash deploy/maintenance.sh --env local|staging|production on|off|status [--host H] [--ssh-user U] [--domain D]
#                              [--dir D]
#
#   --env       local:      this checkout, https://local-footy-knowledge.com (no SSH)
#               staging:    home-server, https://footy-knowledge.tail19737d.ts.net
#               production: footy-live-server (deploy), https://footy-knowledge.com
#   on          artisan down --secret=<MAINTENANCE_SECRET>: pages answer 503 with the "coming soon" page, /api/*
#               503 JSON, /up stays 200; prints the bypass URL https://<domain>/<MAINTENANCE_SECRET>
#   off         artisan up: the app is back for everyone
#   status      on or off (from src/storage/framework/down), the bypass URL when on, the HTTP codes of / and /up
#   --host      SSH alias of the server (staging: home-server, production: footy-live-server); not for local
#   --ssh-user  log in as this user instead of the alias's; not for local
#   --domain    the name the app is served on (local: local-footy-knowledge.com)
#   --dir       the checkout, relative to the login user's home (staging: Projects/footy-knowledge,
#               production: footy-knowledge, local: this checkout)
#
# What it does on the machine that runs the app (staging and production in one SSH session, no sudo):
#   1. stops when the checkout has no docker-compose.yml (deploy first: deploy/deploy.sh, locally init.sh);
#   2. on: reads MAINTENANCE_SECRET from the git-ignored docker/env/maintenance.env, or creates the file (umask 077,
#      32 random letters and digits) on first use; the secret never leaves that machine except in the printed URL;
#      runs docker compose run --rm -T artisan down --secret=...; off: docker compose run --rm -T artisan up;
#   3. checks / and /up through the machine's Traefik: on needs / 503 and /up 200, off needs both 200.
# Safe to run again: on keeps the same secret (so the bypass URL stays), off on a running app changes nothing.
# Rotate the secret: delete docker/env/maintenance.env on that machine (or write a new 32-character value) and run
# on again; bypass cookies of the old secret stop working.

set -euo pipefail

USAGE_LINE='usage: bash deploy/maintenance.sh --env local|staging|production on|off|status [--host H] [--ssh-user U] [--domain D] [--dir D] (see --help)'
die() { printf 'ERROR: %s\n' "$*" >&2; exit 1; }
die_usage() { printf 'ERROR: %s\n%s\n' "$*" "$USAGE_LINE" >&2; exit 2; }
usage() { sed -n '3,/^[^#]/p' "${BASH_SOURCE[0]}" | sed '$d' | sed 's/^# \{0,1\}//'; exit 0; }

env="" action="" host="" ssh_user="" domain="" dir=""
while [ $# -gt 0 ]; do
    case "$1" in
        --env|--host|--ssh-user|--domain|--dir)
            [ $# -ge 2 ] || die_usage "$1 needs a value"
            v="${1#--}"; declare "${v//-/_}=$2"; shift ;;
        -h|--help) usage ;;
        on|off|status)
            [ -z "$action" ] || die_usage "one action only, got $action and $1"
            action="$1" ;;
        *) die_usage "unknown argument: $1" ;;
    esac
    shift
done

REPO_ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
case "$env" in
    local)
        if [ -n "$host" ] || [ -n "$ssh_user" ]; then die_usage "--host and --ssh-user do not apply to --env local"; fi
        : "${domain:=local-footy-knowledge.com}" "${dir:=$REPO_ROOT}"
        check=local ;;
    staging)
        : "${host:=home-server}" "${domain:=footy-knowledge.tail19737d.ts.net}" "${dir:=Projects/footy-knowledge}"
        check=http ;;
    production)
        : "${host:=footy-live-server}" "${domain:=footy-knowledge.com}" "${dir:=footy-knowledge}"
        check=https ;;
    *) die_usage "--env local|staging|production is required${env:+, not $env}" ;;
esac
[ -n "$action" ] || die_usage "the action on, off or status is required"

if [ "$env" = local ]; then
    echo "maintenance $action ($env): $dir, served as https://$domain"
else
    echo "maintenance $action ($env): ${ssh_user:+$ssh_user@}$host:~/$dir, served as https://$domain"
fi

remote_script() {
    printf 'ACTION=%q DIR=%q DOMAIN=%q CHECK=%q\n' "$action" "$dir" "$domain" "$check"
    cat <<'REMOTE'
set -euo pipefail
die() { printf 'ERROR: %s\n' "$*" >&2; exit 1; }

cd ~
cd "$DIR" 2>/dev/null || die "$DIR does not exist on this machine: deploy first."
[ -f docker-compose.yml ] || die "$PWD/docker-compose.yml is missing: deploy first (deploy/deploy.sh, locally init.sh)."

SECRET_FILE=docker/env/maintenance.env
DOWN_FILE=src/storage/framework/down

# Through this machine's Traefik, as the deploy Health step: production on "websecure" with the origin
# certificate (-k: only Cloudflare trusts it), staging on "web" (http); locally Traefik's default certificate.
code() {
    local path="$1"
    case "$CHECK" in
        https) curl -sk --max-time 15 --resolve "$DOMAIN:443:127.0.0.1" -o /dev/null -w '%{http_code}' "https://$DOMAIN$path" ;;
        http) curl -s --max-time 15 -H "Host: $DOMAIN" -o /dev/null -w '%{http_code}' "http://127.0.0.1$path" ;;
        local) curl -sk --max-time 15 -o /dev/null -w '%{http_code}' "https://$DOMAIN$path" ;;
    esac || true
}

# Prints the secret from the file, or nothing when the file has none; dies when the value is malformed.
read_secret() {
    [ -f "$SECRET_FILE" ] || return 0
    local value
    value="$(grep '^MAINTENANCE_SECRET=' "$SECRET_FILE" | tail -n 1 | cut -d= -f2- || true)"
    [ -n "$value" ] || return 0
    [[ "$value" =~ ^[A-Za-z0-9]{32}$ ]] \
        || die "MAINTENANCE_SECRET in $PWD/$SECRET_FILE is not 32 letters and digits: fix or delete the file."
    printf '%s' "$value"
}

status() {
    local state=off secret
    if [ -f "$DOWN_FILE" ]; then
        state=on
    fi
    echo "maintenance: $state"
    if [ "$state" = on ]; then
        secret="$(read_secret)"
        if [ -n "$secret" ]; then
            echo "bypass: https://$DOMAIN/$secret"
        else
            echo "bypass: no MAINTENANCE_SECRET in $SECRET_FILE"
        fi
    fi
    root="$(code /)" up="$(code /up)"
    echo "through this machine's Traefik for $DOMAIN:"
    echo "  GET / -> $root"
    echo "  GET /up -> $up"
}

# Waits up to 20 s for / and /up to answer the expected codes.
expect() {
    local want_root="$1" want_up="$2"
    for _ in $(seq 1 10); do
        root="$(code /)" up="$(code /up)"
        [ "$root" = "$want_root" ] && [ "$up" = "$want_up" ] && return 0
        sleep 2
    done
    die "after $ACTION: / answered $root (want $want_root), /up answered $up (want $want_up)."
}

artisan() { docker compose run --rm -T artisan "$@"; }

case "$ACTION" in
    on)
        secret="$(read_secret)"
        if [ -z "$secret" ]; then
            [ ! -f "$SECRET_FILE" ] || die "$PWD/$SECRET_FILE has no MAINTENANCE_SECRET line: fix or delete the file."
            secret="$(head -c 64 /dev/urandom | base64 -w0 | tr -dc 'A-Za-z0-9' | head -c 32)"
            [[ "$secret" =~ ^[A-Za-z0-9]{32}$ ]] || die "could not generate a 32-character secret."
            (umask 077; printf 'MAINTENANCE_SECRET=%s\n' "$secret" > "$SECRET_FILE")
            echo "created $SECRET_FILE (generated secret)"
        fi
        artisan down --secret="$secret"
        expect 503 200
        status
        ;;
    off)
        artisan up
        expect 200 200
        status
        ;;
    status)
        status
        ;;
esac
REMOTE
}

if [ "$env" = local ]; then
    f="$(mktemp)"
    trap 'rm -f "$f"' EXIT
    remote_script > "$f"
    bash "$f" </dev/null
else
    ssh_args=(-o BatchMode=yes)
    [ -z "$ssh_user" ] || ssh_args+=(-l "$ssh_user")
    # The script goes to a file first: commands inside it (docker compose run) would otherwise read the rest of it
    # from stdin.
    remote_script | ssh "${ssh_args[@]}" "$host" 'f="$(mktemp)"; trap "rm -f \"$f\"" EXIT; cat > "$f"; bash "$f" </dev/null'
fi
