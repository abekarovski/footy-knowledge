#!/bin/bash
#
# Puts a server's Traefik behind a Tailscale Service, once per server, from the developer machine:
#
#   bash deploy/staging-tailscale.sh [--host home-server] [--service svc:footy-knowledge]
#                                    [--target http://127.0.0.1:80] [--advertise svc:<name>]...
#
#   --host       SSH alias of the server (default: home-server)
#   --service    the Tailscale Service, created in the admin console first (default: svc:footy-knowledge)
#   --target     what the service's tcp:443 endpoint proxies to (default: http://127.0.0.1:80, the server's Traefik)
#   --advertise  another service already configured on the server to advertise again (repeatable), e.g. after a
#                `tailscale up` reset the advertised services
#
# What it does on the server, in one SSH session (sudo asks for the password once):
#   1. sudo tailscale set --operator=<ssh user>: later serve changes (and deploy checks) work without sudo;
#   2. sudo tailscale serve --service=<service> --https=443 <target>: HTTPS with the tailnet certificate, then
#      plain HTTP to Traefik, which routes by Host (every staging deploy, deploy/server-deploy.sh, sets the router);
#   3. sudo tailscale serve advertise <name> for every --advertise;
#   4. prints the serve config and status.
# Output is also written to ~/.local/state/claude-runs/staging-tailscale-<time>.log on this machine.
# Run it in a terminal: it needs the sudo password, so not through a `!` line.

set -euo pipefail

die() { printf 'ERROR: %s\n' "$*" >&2; exit 1; }
usage() { sed -n '3,/^[^#]/p' "${BASH_SOURCE[0]}" | sed '$d' | sed 's/^# \{0,1\}//'; exit "${1:-1}"; }

host="home-server" service="svc:footy-knowledge" target="http://127.0.0.1:80"
advertise=()
while [ $# -gt 0 ]; do
    case "$1" in
        --host) [ $# -ge 2 ] || die "--host needs a value"; host="$2"; shift ;;
        --service) [ $# -ge 2 ] || die "--service needs a value"; service="$2"; shift ;;
        --target) [ $# -ge 2 ] || die "--target needs a value"; target="$2"; shift ;;
        --advertise) [ $# -ge 2 ] || die "--advertise needs a value"; advertise+=("$2"); shift ;;
        -h|--help) usage 0 ;;
        *) die "unknown argument: $1 (see --help)" ;;
    esac
    shift
done
case "$service" in svc:*) ;; *) die "--service must start with svc: ($service)" ;; esac

log=~/.local/state/claude-runs/staging-tailscale-$(date +%Y%m%d-%H%M%S).log
mkdir -p "${log%/*}"
exec > >(tee -a "$log") 2>&1
trap 'printf "\nlog: %s\n" "$log"' EXIT

remote="set -e
echo '==> 1/4 operator'
sudo tailscale set --operator=\"\$(id -un)\"
echo \"operator: \$(id -un)\"
echo '==> 2/4 serve $service -> $target'
sudo tailscale serve --service=$(printf %q "$service") --https=443 $(printf %q "$target")
echo '==> 3/4 advertise'"
for name in "${advertise[@]}"; do
    remote+="
sudo tailscale serve advertise $(printf %q "$name") && echo 'advertised $name'"
done
remote+="
echo '==> 4/4 result'
tailscale serve get-config --all
tailscale serve status"

echo "server: $host"
ssh -t "$host" "bash -c $(printf %q "$remote")"
