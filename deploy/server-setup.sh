#!/bin/bash
#
# Prepares a fresh Ubuntu server (e.g. a DigitalOcean droplet) for deploys, from the developer machine:
#
#   bash deploy/server-setup.sh [--host footy-prod] [--user deploy] [--swap 2G] [--dry-run]
#
#   --host     SSH alias of the server, logging in as root (default: footy-prod)
#   --user     the account deploys run as: docker group, no sudo, root's authorized keys (default: deploy)
#   --swap     swap file size when the server has no swap; 0 for none (default: 2G)
#   --dry-run  only show what the server has and what would change
#
# What it does on the server, in one SSH session as root:
#   1. waits for cloud-init, then apt full-upgrade (kernel updates included) (security updates keep running through unattended-upgrades);
#   2. a swap file when there is none (builds need more than 2 GB of RAM), vm.swappiness=10;
#   3. SSH: keys only, root only with a key (/etc/ssh/sshd_config.d/10-footy-hardening.conf, checked by sshd -t);
#   4. Docker Engine and the compose plugin from download.docker.com, container logs capped at 3 x 10 MB;
#   5. the deploy user with root's authorized keys, in the docker group;
#   6. ufw: only 22, 80 and 443 in;
#   7. prints the versions and whether the server wants a reboot.
# Safe to run again: every step checks first and skips what is already done.
# Output is also written to ~/.local/state/claude-runs/server-setup-<time>.log on this machine.

set -euo pipefail

die() { printf 'ERROR: %s\n' "$*" >&2; exit 1; }
usage() { sed -n '3,/^[^#]/p' "${BASH_SOURCE[0]}" | sed '$d' | sed 's/^# \{0,1\}//'; exit "${1:-1}"; }

host="footy-prod" user="deploy" swap="2G" dry_run=no
while [ $# -gt 0 ]; do
    case "$1" in
        --host) [ $# -ge 2 ] || die "--host needs a value"; host="$2"; shift ;;
        --user) [ $# -ge 2 ] || die "--user needs a value"; user="$2"; shift ;;
        --swap) [ $# -ge 2 ] || die "--swap needs a value"; swap="$2"; shift ;;
        --dry-run) dry_run=yes ;;
        -h|--help) usage 0 ;;
        *) die "unknown argument: $1 (see --help)" ;;
    esac
    shift
done
[[ "$user" =~ ^[a-z][a-z0-9-]*$ ]] || die "--user must be a plain lowercase name ($user)"
[[ "$swap" =~ ^([0-9]+[MG]|0)$ ]] || die "--swap must look like 2G, 512M or 0 ($swap)"

log=~/.local/state/claude-runs/server-setup-$(date +%Y%m%d-%H%M%S).log
mkdir -p "${log%/*}"
exec > >(tee -a "$log") 2>&1
trap 'printf "\nlog: %s\n" "$log"' EXIT

echo "server: $host (as root), deploy user: $user, swap: $swap, dry run: $dry_run"

{
    printf 'DEPLOY_USER=%q SWAP=%q DRY_RUN=%q\n' "$user" "$swap" "$dry_run"
    cat <<'REMOTE'
set -euo pipefail
export DEBIAN_FRONTEND=noninteractive
step() { printf '\n==> %s\n' "$*"; }
die() { printf 'ERROR: %s\n' "$*" >&2; exit 1; }
run() { if [ "$DRY_RUN" = yes ]; then echo "would run: $*"; else "$@"; fi; }

[ "$(id -u)" = 0 ] || die "log in as root (this is a fresh-server setup)."
. /etc/os-release
[ "$ID" = ubuntu ] || die "Ubuntu only, this is $PRETTY_NAME."
echo "$PRETTY_NAME, $(nproc) CPU, $(free -h | awk '/^Mem:/ {print $2}') RAM"

step "1/7 packages"
cloud-init status --wait >/dev/null 2>&1 || true
echo "cloud-init: $(cloud-init status 2>/dev/null | awk '{print $2}')"
run apt-get update -q
run apt-get -y -q -o Dpkg::Options::=--force-confold full-upgrade
run apt-get -y -q install ca-certificates curl ufw
echo "unattended-upgrades: $(systemctl is-enabled unattended-upgrades 2>/dev/null || echo missing)"

step "2/7 swap"
if [ -n "$(swapon --show --noheadings)" ]; then
    swapon --show
elif [ "$SWAP" = 0 ]; then
    echo "no swap (--swap 0)"
else
    run fallocate -l "$SWAP" /swapfile
    run chmod 600 /swapfile
    run mkswap /swapfile
    run swapon /swapfile
    grep -q '^/swapfile ' /etc/fstab || run sh -c 'echo "/swapfile none swap sw 0 0" >> /etc/fstab'
    echo "swap: /swapfile $SWAP"
fi
if [ "$(sysctl -n vm.swappiness)" != 10 ]; then
    run sh -c 'echo "vm.swappiness=10" > /etc/sysctl.d/90-swappiness.conf'
    run sysctl -q -p /etc/sysctl.d/90-swappiness.conf
fi
echo "vm.swappiness: $(sysctl -n vm.swappiness)"

step "3/7 ssh"
conf=/etc/ssh/sshd_config.d/10-footy-hardening.conf
want='PasswordAuthentication no
KbdInteractiveAuthentication no
PermitRootLogin prohibit-password'
if [ "$(cat "$conf" 2>/dev/null)" != "$want" ]; then
    run sh -c "printf '%s\n' '$want' > $conf"
    if [ "$DRY_RUN" = no ]; then
        sshd -t || { rm -f "$conf"; die "sshd -t rejected the config; removed $conf."; }
        systemctl reload ssh
    fi
fi
sshd -T 2>/dev/null | grep -E '^(permitrootlogin|passwordauthentication|kbdinteractiveauthentication) '

step "4/7 docker"
if ! command -v docker >/dev/null; then
    run install -m 0755 -d /etc/apt/keyrings
    run curl -fsSL https://download.docker.com/linux/ubuntu/gpg -o /etc/apt/keyrings/docker.asc
    run chmod a+r /etc/apt/keyrings/docker.asc
    run sh -c "echo 'deb [arch=$(dpkg --print-architecture) signed-by=/etc/apt/keyrings/docker.asc] https://download.docker.com/linux/ubuntu $VERSION_CODENAME stable' > /etc/apt/sources.list.d/docker.list"
    run apt-get update -q
    run apt-get -y -q install docker-ce docker-ce-cli containerd.io docker-buildx-plugin docker-compose-plugin
fi
daemon='{
  "log-driver": "json-file",
  "log-opts": { "max-size": "10m", "max-file": "3" }
}'
if [ "$(cat /etc/docker/daemon.json 2>/dev/null)" != "$daemon" ]; then
    run mkdir -p /etc/docker
    run sh -c "printf '%s\n' '$daemon' > /etc/docker/daemon.json"
    command -v docker >/dev/null && run systemctl restart docker
fi
run systemctl enable --now docker containerd >/dev/null 2>&1 || true

step "5/7 deploy user: $DEPLOY_USER"
if id "$DEPLOY_USER" >/dev/null 2>&1; then
    echo "$DEPLOY_USER exists"
else
    run useradd --create-home --shell /bin/bash "$DEPLOY_USER"
fi
if getent group docker >/dev/null && ! id -nG "$DEPLOY_USER" 2>/dev/null | tr ' ' '\n' | grep -qx docker; then
    run usermod -aG docker "$DEPLOY_USER"
fi
home="$(getent passwd "$DEPLOY_USER" | cut -d: -f6 || true)"
if [ -n "$home" ] && ! cmp -s /root/.ssh/authorized_keys "$home/.ssh/authorized_keys"; then
    run install -d -m 700 -o "$DEPLOY_USER" -g "$DEPLOY_USER" "$home/.ssh"
    run install -m 600 -o "$DEPLOY_USER" -g "$DEPLOY_USER" /root/.ssh/authorized_keys "$home/.ssh/authorized_keys"
fi
id "$DEPLOY_USER" 2>/dev/null || true

step "6/7 firewall (ufw)"
for rule in OpenSSH 80/tcp 443/tcp; do run ufw allow "$rule" >/dev/null; done
ufw status | grep -q '^Status: active' || run ufw --force enable
ufw status verbose | sed -n '1,20p'

step "7/7 result"
command -v docker >/dev/null && { docker --version; docker compose version; }
free -h | sed -n '1,3p'
if [ -f /var/run/reboot-required ]; then echo "REBOOT REQUIRED: $(tr '\n' ' ' < /var/run/reboot-required.pkgs 2>/dev/null)"; else echo "no reboot required"; fi
REMOTE
} | ssh -o BatchMode=yes -l root "$host" 'f="$(mktemp)"; trap "rm -f \"$f\"" EXIT; cat > "$f"; bash "$f" </dev/null'
