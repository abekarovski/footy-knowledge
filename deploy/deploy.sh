#!/bin/bash
#
# Deploys Footy Knowledge to a server by hand, from the developer machine, over SSH: runs this checkout's
# deploy/server-deploy.sh on the server (the same script the deploy workflows' runners run there):
#
#   bash deploy/deploy.sh --env staging|production [--host H] [--ssh-user U] [--domain D] [--ref R] [--dir D]
#                         [--repo R] [--dry-run]
#
#   --env       staging:    home-server, https://footy-knowledge.tail19737d.ts.net (TLS ends at the Tailscale Service,
#                           Traefik routes plain HTTP on "web")
#               production: footy-live-server (deploy), https://footy-knowledge.com (Cloudflare, Full (strict); Traefik
#                           serves the origin certificate on "websecure", deploy/traefik-setup.sh)
#   --host      SSH alias of the server (staging: home-server, production: footy-live-server)
#   --ssh-user  log in as this user instead of the alias's
#   --domain    the name the app is served on; Traefik routes it, Laravel builds its URLs and cookies for it
#               (default: server-deploy.sh's for --env)
#   --ref       what the server checks out, detached: a tag, a branch of origin or a commit SHA
#               (staging default: main; production default: the commit already checked out, a redeploy; without a
#               checkout yet, production stops before the clone: the first production deploy needs --ref <tag>)
#   --dir       the checkout on the server, relative to the login user's home
#               (staging: Projects/footy-knowledge, production: footy-knowledge)
#   --repo      the git remote the server clones (staging: git@github.com:abekarovski/footy-knowledge.git,
#               production: https://github.com/abekarovski/footy-knowledge.git, public, no key on the server)
#   --dry-run   changes nothing on the server: prints the settings and the state (server-deploy.sh --dry-run)
#
# What it does: sends this machine's deploy/server-deploy.sh to a temp file on the server in one SSH session (no sudo)
# and runs it there with the options above. That copy checks the commit out and hands over to the commit's own
# deploy/server-deploy.sh, so one manual run also brings a server whose checkout predates it up to date. The steps
# are in deploy/server-deploy.sh. Exits with the server script's exit code. Safe to run again.
# Output is also written to ~/.local/state/claude-runs/deploy-<time>.log on this machine.

set -euo pipefail

die() { printf 'ERROR: %s\n' "$*" >&2; exit 1; }
usage() { sed -n '3,/^[^#]/p' "${BASH_SOURCE[0]}" | sed '$d' | sed 's/^# \{0,1\}//'; exit "${1:-1}"; }

env="" host="" ssh_user="" domain="" ref="" dir="" repo="" dry_run=false
while [ $# -gt 0 ]; do
    case "$1" in
        --env|--host|--ssh-user|--domain|--ref|--dir|--repo)
            [ $# -ge 2 ] || die "$1 needs a value"
            v="${1#--}"; declare "${v//-/_}=$2"; shift ;;
        --dry-run) dry_run=true ;;
        -h|--help) usage 0 ;;
        *) die "unknown argument: $1 (see --help)" ;;
    esac
    shift
done

case "$env" in
    staging)
        : "${host:=home-server}" "${dir:=Projects/footy-knowledge}" "${ref:=main}"
        : "${repo:=git@github.com:abekarovski/footy-knowledge.git}"
        shown_domain="${domain:-footy-knowledge.tail19737d.ts.net}" ;;
    production)
        : "${host:=footy-live-server}" "${dir:=footy-knowledge}"
        : "${repo:=https://github.com/abekarovski/footy-knowledge.git}"
        shown_domain="${domain:-footy-knowledge.com}" ;;
    *) die "--env staging|production is required (see --help)" ;;
esac
ssh_args=(-o BatchMode=yes)
[ -z "$ssh_user" ] || ssh_args+=(-l "$ssh_user")

SERVER_SCRIPT="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)/server-deploy.sh"
[ -f "$SERVER_SCRIPT" ] || die "missing $SERVER_SCRIPT"

log=~/.local/state/claude-runs/deploy-$(date +%Y%m%d-%H%M%S).log
mkdir -p "${log%/*}"
exec > >(tee -a "$log") 2>&1
trap 'printf "\nlog: %s\n" "$log"' EXIT

remote_args=(--env "$env")
[ -z "$ref" ] || remote_args+=(--ref "$ref")
remote_args+=(--dir "$dir" --repo "$repo")
[ -z "$domain" ] || remote_args+=(--domain "$domain")
[ "$dry_run" = false ] || remote_args+=(--dry-run)

mode=deploy
[ "$dry_run" = false ] || mode="dry run"
echo "$mode ($env): $repo (${ref:-the commit checked out}) -> ${ssh_user:+$ssh_user@}$host:~/$dir, served as https://$shown_domain"

# The script goes to a file first: commands inside it (docker compose run) would otherwise read the rest of it
# from stdin.
# shellcheck disable=SC2016 # expanded on the server
ssh "${ssh_args[@]}" "$host" 'f="$(mktemp)"; trap "rm -f \"$f\"" EXIT; cat > "$f"; bash "$f"'"$(printf ' %q' "${remote_args[@]}")"' </dev/null' \
    < "$SERVER_SCRIPT"

if [ "$dry_run" = true ]; then
    printf '\ndry run (%s) on %s: nothing changed\n' "$env" "$host"
else
    printf '\ndeployed (%s) to %s: https://%s\n' "$env" "$host" "$shown_domain"
fi
