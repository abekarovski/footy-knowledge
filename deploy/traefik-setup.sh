#!/bin/bash
#
# Starts (or updates) the production Traefik on the droplet, from the developer machine:
#
#   bash deploy/traefik-setup.sh [--host footy-prod] [--ssh-user deploy]
#
#   --host      SSH alias of the server (default: footy-prod)
#   --ssh-user  the user that owns ~/traefik and runs Docker (default: deploy)
#
# What it does on the server, in one SSH session, no sudo:
#   1. checks ~/traefik/certs/origin.crt and origin.key exist and belong together (the Cloudflare origin
#      certificate; the key is generated on the server, see README.md, "Deploy");
#   2. copies this machine's deploy/traefik/docker-compose.yml and dynamic.yml to ~/traefik, and writes
#      ~/traefik/.env with CLOUDFLARE_IPS fetched from https://www.cloudflare.com/ips-v4 and ips-v6;
#   3. creates the footy-knowledge network, then docker compose up -d and waits for the healthcheck;
#   4. checks that port 80 redirects to https and port 443 serves the origin certificate.
# Safe to run again: re-run it after changing deploy/traefik/ or to pick up new Cloudflare ranges.
# Output is also written to ~/.local/state/claude-runs/traefik-setup-<time>.log on this machine.

set -euo pipefail

die() { printf 'ERROR: %s\n' "$*" >&2; exit 1; }
usage() { sed -n '3,/^[^#]/p' "${BASH_SOURCE[0]}" | sed '$d' | sed 's/^# \{0,1\}//'; exit "${1:-1}"; }

host="footy-prod" ssh_user="deploy"
while [ $# -gt 0 ]; do
    case "$1" in
        --host) [ $# -ge 2 ] || die "--host needs a value"; host="$2"; shift ;;
        --ssh-user) [ $# -ge 2 ] || die "--ssh-user needs a value"; ssh_user="$2"; shift ;;
        -h|--help) usage 0 ;;
        *) die "unknown argument: $1 (see --help)" ;;
    esac
    shift
done

DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/traefik" && pwd)"
for f in docker-compose.yml dynamic.yml; do [ -f "$DIR/$f" ] || die "missing $DIR/$f"; done

log=~/.local/state/claude-runs/traefik-setup-$(date +%Y%m%d-%H%M%S).log
mkdir -p "${log%/*}"
exec > >(tee -a "$log") 2>&1
trap 'printf "\nlog: %s\n" "$log"' EXIT

ips="$( { curl -fsS https://www.cloudflare.com/ips-v4; echo; curl -fsS https://www.cloudflare.com/ips-v6; } | grep -E '^[0-9a-f:.]+/[0-9]+$' | paste -sd, -)"
[ "$(tr ',' '\n' <<<"$ips" | wc -l)" -ge 10 ] || die "could not read Cloudflare's IP ranges ($ips)."
echo "server: $ssh_user@$host, Cloudflare ranges: $(tr ',' '\n' <<<"$ips" | wc -l)"

{
    printf 'COMPOSE_B64=%q DYNAMIC_B64=%q CLOUDFLARE_IPS=%q\n' \
        "$(base64 -w0 "$DIR/docker-compose.yml")" "$(base64 -w0 "$DIR/dynamic.yml")" "$ips"
    cat <<'REMOTE'
set -euo pipefail
step() { printf '\n==> %s\n' "$*"; }
die() { printf 'ERROR: %s\n' "$*" >&2; exit 1; }

step "1/4 origin certificate"
cd ~/traefik 2>/dev/null || die "~/traefik does not exist."
[ -f certs/origin.crt ] && [ -f certs/origin.key ] || die "~/traefik/certs/origin.crt and origin.key are required."
[ "$(openssl x509 -in certs/origin.crt -noout -pubkey | sha256sum)" = "$(openssl pkey -in certs/origin.key -pubout | sha256sum)" ] \
    || die "origin.crt does not belong to origin.key."
openssl x509 -in certs/origin.crt -noout -enddate -ext subjectAltName | tr -s ' \n' ' '; echo

step "2/4 configuration"
printf '%s' "$COMPOSE_B64" | base64 -d > docker-compose.yml
printf '%s' "$DYNAMIC_B64" | base64 -d > dynamic.yml
printf 'CLOUDFLARE_IPS=%s\n' "$CLOUDFLARE_IPS" > .env
docker compose config --quiet
echo "~/traefik: docker-compose.yml, dynamic.yml, .env"

step "3/4 start"
docker network inspect footy-knowledge >/dev/null 2>&1 || { docker network create --driver bridge footy-knowledge >/dev/null; echo "created network footy-knowledge"; }
docker compose pull --quiet
docker compose up -d --wait --remove-orphans
docker compose ps

step "4/4 check"
code="$(curl -s -o /dev/null -w '%{http_code} %{redirect_url}' -H 'Host: footy-knowledge.com' http://127.0.0.1/)"
echo "http://  -> $code"
case "$code" in 30[178]\ https://*) ;; *) die "port 80 does not redirect to https ($code)." ;; esac
served="$(echo | openssl s_client -connect 127.0.0.1:443 -servername footy-knowledge.com 2>/dev/null | openssl x509 -noout -pubkey | sha256sum)"
[ "$served" = "$(openssl x509 -in certs/origin.crt -noout -pubkey | sha256sum)" ] || die "port 443 does not serve the origin certificate."
echo "https:// -> origin certificate"
REMOTE
} | ssh -o BatchMode=yes -l "$ssh_user" "$host" 'f="$(mktemp)"; trap "rm -f \"$f\"" EXIT; cat > "$f"; bash "$f" </dev/null'
