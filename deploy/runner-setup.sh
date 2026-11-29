#!/bin/bash
#
# Registers a self-hosted GitHub Actions runner for abekarovski/footy-knowledge on a server and runs it as a
# systemd service, once per server, from the developer machine:
#
#   bash deploy/runner-setup.sh --env staging|production [--host H] [--admin-user U] [--user U] [--checkout D] [--name N] [--dry-run]
#
#   --env         staging or production; also the runner's label (the deploy workflows run on [self-hosted, <env>])
#   --host        SSH alias of the server (default: footy-prod for production, home-server for staging)
#   --admin-user  the SSH login that runs the setup: root, or a user with sudo (default: root for production; for
#                 staging the alias's own user, with sudo)
#   --user        the account the runner runs as: owns the checkout, in the docker group, not root (default: deploy
#                 for production; for staging the owner of the checkout)
#   --checkout    the server's checkout, absolute or relative to the home of --user (production, or when --user is
#                 given) or of the SSH login (staging) (default: footy-knowledge for production,
#                 Projects/footy-knowledge for staging); the runner's .env gets FOOTY_CHECKOUT=<absolute path>
#   --name        the runner's name on GitHub (default: footy-knowledge-<env>)
#   --dry-run     only the preflight report: no registration token, no download, no change, no sudo prompt
#
# On this machine (gh logged in as an admin of the repository):
#   1. reads the server's `uname -m` and picks actions-runner-linux-<x64|arm64>-*.tar.gz from the latest
#      actions/runner release, with its sha256 digest (no version is pinned: the runner updates itself);
#   2. checks that workflow runs of fork pull requests from all outside contributors need approval; a real run
#      stops unless the policy is all_external_contributors (set it with: gh api -X PUT
#      repos/abekarovski/footy-knowledge/actions/permissions/fork-pr-contributor-approval
#      -f approval_policy=all_external_contributors);
#   3. a real run asks GitHub for a registration token (valid for one hour), uploads the server part with the token
#      to a mode-600 temp file over a non-tty SSH session, and runs it as root in a second session with a tty
#      (staging: sudo asks for the password once); the file is deleted afterwards, and when that session fails
#      (no connection, Ctrl-C at the sudo prompt) a non-tty session deletes it on exit. The token is never in a
#      command line, the output or the log;
#   4. waits until GitHub lists the runner online with its label (150 s; a failing listing is retried, and when it
#      still fails at the end the run stops with gh's error).
# On the server, as root; every step checks first and skips what is already done:
#   1. preflight: OS, architecture, systemd, the runner user (uid 1000: the tool containers write into the checkout
#      as uid 1000) and its groups, `docker compose version` and `git ls-remote origin HEAD` (no SSH agent,
#      BatchMode=yes) as that user, the checkout's owner and state,
#      existing actions.runner.* units, `sudo -l` of the runner user; any problem stops the run before a change;
#   2. ~<user>/actions-runner-footy-knowledge: download as the user, sha256sum -c, extract;
#   3. bin/installdependencies.sh, only when the library checks config.sh makes fail;
#   4. config.sh --unattended --url <repo> --name <name> --labels <env> --work _work --replace as the user, the
#      token in ACTIONS_RUNNER_INPUT_TOKEN (skipped when .runner exists);
#   5. FOOTY_CHECKOUT=<checkout> in the runner's .env (loaded by the runner at start), its other lines kept;
#   6. ./svc.sh install <user> when .service is missing; a restart when anything changed or it isn't active;
#   7. prints systemctl is-enabled and is-active of the service.
# Output is also written to ~/.local/state/claude-runs/runner-setup-<time>.log on this machine.
# Run it in a terminal: staging needs the sudo password, so not through a `!` line.

set -euo pipefail

die() { printf 'ERROR: %s\n' "$*" >&2; exit 1; }
usage() { sed -n '3,/^[^#]/p' "${BASH_SOURCE[0]}" | sed '$d' | sed 's/^# \{0,1\}//'; exit "${1:-1}"; }

repo="abekarovski/footy-knowledge"
env="" host="" admin_user="" admin_given=no user="" user_given=no checkout="" name="" dry_run=no
while [ $# -gt 0 ]; do
    case "$1" in
        --env) [ $# -ge 2 ] || die "--env needs a value"; env="$2"; shift ;;
        --host) [ $# -ge 2 ] || die "--host needs a value"; host="$2"; shift ;;
        --admin-user) [ $# -ge 2 ] || die "--admin-user needs a value"; admin_user="$2"; admin_given=yes; shift ;;
        --user) [ $# -ge 2 ] || die "--user needs a value"; user="$2"; user_given=yes; shift ;;
        --checkout) [ $# -ge 2 ] || die "--checkout needs a value"; checkout="$2"; shift ;;
        --name) [ $# -ge 2 ] || die "--name needs a value"; name="$2"; shift ;;
        --dry-run) dry_run=yes ;;
        -h|--help) usage 0 ;;
        *) die "unknown argument: $1 (see --help)" ;;
    esac
    shift
done

case "$env" in
    production)
        host="${host:-footy-prod}"
        [ "$admin_given" = yes ] || admin_user=root
        [ "$user_given" = yes ] || user=deploy
        checkout="${checkout:-footy-knowledge}"
        ;;
    staging)
        host="${host:-home-server}"
        checkout="${checkout:-Projects/footy-knowledge}"
        ;;
    "") die "--env is required: staging or production (see --help)" ;;
    *) die "--env must be staging or production ($env)" ;;
esac
name="${name:-footy-knowledge-$env}"

[[ "$host" =~ ^[A-Za-z0-9][A-Za-z0-9._-]*$ ]] || die "--host must be an SSH alias or host name ($host)"
[ "$admin_given" = no ] || [[ "$admin_user" =~ ^[a-z_][a-z0-9_-]*$ ]] || die "--admin-user must be a plain lowercase name ($admin_user)"
if [ "$user_given" = yes ]; then
    [[ "$user" =~ ^[a-z][a-z0-9-]*$ ]] || die "--user must be a plain lowercase name ($user)"
    [ "$user" != root ] || die "--user must not be root: the runner runs the jobs as that user"
fi
[[ "$checkout" =~ ^[A-Za-z0-9._/][A-Za-z0-9._/-]*$ ]] || die "--checkout must be a plain path ($checkout)"
[[ "$name" =~ ^[A-Za-z0-9][A-Za-z0-9._-]*$ ]] || die "--name must be letters, digits, dots, dashes, underscores ($name)"

log=~/.local/state/claude-runs/runner-setup-$(date +%Y%m%d-%H%M%S).log
mkdir -p "${log%/*}"
exec > >(tee -a "$log") 2>&1
uploaded="" gh_err_file=""
# On every exit, keeping the exit code: removes the uploaded server part (it holds the registration token) in case
# the session that runs it never did (no connection, Ctrl-C at the sudo prompt), best effort, then prints the log.
# Called only by the trap below.
# shellcheck disable=SC2317
on_exit() {
    local rc=$?
    if [ -n "$uploaded" ]; then
        ssh -o BatchMode=yes -o ConnectTimeout=15 "${ssh_login[@]}" "$host" rm -f -- "$uploaded" \
            </dev/null >/dev/null 2>&1 \
            || printf 'WARNING: could not remove %s on %s (the server part with the registration token): remove it by hand\n' \
                "$uploaded" "$host" >&2
    fi
    [ -z "$gh_err_file" ] || rm -f -- "$gh_err_file"
    printf '\nlog: %s\n' "$log"
    exit "$rc"
}
trap on_exit EXIT

ssh_login=()
[ -z "$admin_user" ] || ssh_login=(-l "$admin_user")
echo "server: $host (as ${admin_user:-the alias user, with sudo}), env: $env, runner: $name, user: ${user:-the checkout owner}, checkout: $checkout, dry run: $dry_run"

printf '\n==> this machine\n'
arch="$(ssh -o BatchMode=yes "${ssh_login[@]}" "$host" uname -m </dev/null)" || die "could not reach $host over SSH"
arch="${arch//[[:space:]]/}"
case "$arch" in
    x86_64) runner_arch=x64 ;;
    aarch64|arm64) runner_arch=arm64 ;;
    *) die "unsupported architecture: $arch (the runner ships for x64 and arm64)" ;;
esac
echo "server architecture: $arch"

# $t is a jq variable, not a shell one.
# shellcheck disable=SC2016
assets="$(gh api repos/actions/runner/releases/latest \
    --jq '.tag_name as $t | .assets[] | [$t, .name, .browser_download_url, (.digest // "")] | @tsv')" \
    || die "could not read the latest actions/runner release"
tag="" asset="" url="" digest=""
asset_re="^actions-runner-linux-$runner_arch-[0-9.]+\.tar\.gz$"
while IFS=$'\t' read -r t n u d; do
    if [[ "$n" =~ $asset_re ]]; then tag="$t" asset="$n" url="$u" digest="$d"; fi
done <<< "$assets"
[ -n "$asset" ] || die "the latest actions/runner release has no actions-runner-linux-$runner_arch-*.tar.gz"
[ "$url" = "https://github.com/actions/runner/releases/download/$tag/$asset" ] || die "unexpected download URL for $asset: $url"
[[ "$digest" =~ ^sha256:[0-9a-f]{64}$ ]] || die "$asset has no sha256 digest in the release (got: '$digest')"
echo "release: $tag $asset ($digest)"

policy="$(gh api "repos/$repo/actions/permissions/fork-pr-contributor-approval" --jq .approval_policy)" \
    || die "could not read the fork pull request approval policy"
echo "fork pull request approval policy: $policy"
if [ "$policy" != all_external_contributors ]; then
    fix="gh api -X PUT repos/$repo/actions/permissions/fork-pr-contributor-approval -f approval_policy=all_external_contributors"
    [ "$dry_run" = yes ] || die "a fork pull request could run its own workflow on the runner without approval. Set the policy to all_external_contributors first: $fix"
    echo "a real run stops here until the policy is all_external_contributors: $fix"
fi

runners="$(gh api "repos/$repo/actions/runners" --jq '.runners[] | [.name, .status, ([.labels[].name] | join(","))] | @tsv' --paginate)" \
    || die "could not list the repository's runners"
echo "runners on GitHub (name, status, labels):"
if [ -n "$runners" ]; then printf '%s\n' "$runners" | sed 's/^/  /'; else echo "  none"; fi

token=""
if [ "$dry_run" = no ]; then
    token="$(gh api -X POST "repos/$repo/actions/runners/registration-token" --jq .token)" \
        || die "could not get a registration token (gh must be logged in as an admin of $repo)"
    [ -n "$token" ] || die "GitHub returned an empty registration token"
fi

# The server part: the values, then the script. Only ever written to ssh's stdin.
payload() {
    printf '%s=%q\n' \
        RUNNER_ENV "$env" RUNNER_USER "$user" CHECKOUT "$checkout" RUNNER_NAME "$name" RUNNER_LABEL "$env" \
        REPO_URL "https://github.com/$repo" RUNNER_TAG "$tag" ASSET "$asset" ASSET_URL "$url" \
        SHA256 "${digest#sha256:}" DRY_RUN "$dry_run" TOKEN "$token"
    cat <<'REMOTE'
set -euo pipefail
trap 'rm -f -- "$0"' EXIT
step() { printf '\n==> %s\n' "$*"; }
die() { printf 'ERROR: %s\n' "$*" >&2; exit 1; }
problems=()
problem() { problems+=("$*"); printf 'PROBLEM: %s\n' "$*"; }
home_of() { getent passwd "$1" | cut -d: -f6; }

me="$(id -un)"
is_root=no
[ "$(id -u)" != 0 ] || is_root=yes
[ "$DRY_RUN" = yes ] || [ "$is_root" = yes ] || die "the setup needs root (sudo bash <file>)"
login="${SUDO_USER:-$me}"

step "1/7 preflight ($RUNNER_ENV)"
# shellcheck source=/dev/null
echo "os: $( (. /etc/os-release && echo "$PRETTY_NAME") 2>/dev/null || echo unknown), $(uname -m), running as $me (login $login)"
has_systemd=no
if [ -d /run/systemd/system ] && command -v systemctl >/dev/null; then
    has_systemd=yes
    echo "systemd: $(systemctl --version | sed -n 1p)"
else
    problem "no systemd: the runner service needs it"
fi
for t in curl tar sha256sum git ldd runuser; do
    command -v "$t" >/dev/null || problem "missing command: $t"
done

if [ -n "$RUNNER_USER" ]; then base_user="$RUNNER_USER"; else base_user="$login"; fi
case "$CHECKOUT" in
    /*) checkout="$CHECKOUT" ;;
    *) base_home="$(home_of "$base_user" || true)"
       [ -n "$base_home" ] || die "no home directory for $base_user"
       checkout="$base_home/$CHECKOUT" ;;
esac
echo "checkout: $checkout"
owner=""
if [ -d "$checkout/.git" ]; then
    owner="$(stat -c %U "$checkout")"
else
    problem "no git checkout at $checkout"
fi
user="${RUNNER_USER:-$owner}"
[ -n "$user" ] || die "no runner user: the checkout is missing and --user was not given"
[ "$user" != root ] || die "the runner must not run as root ($checkout is owned by root; give --user)"
id "$user" >/dev/null 2>&1 || die "no such user: $user"
echo "runner user: $user ($(id "$user"))"
uid="$(id -u "$user")"
[ "$uid" = 1000 ] || problem "$user has uid $uid, not 1000: the tool containers (php, composer, npm) write into the checkout as uid 1000, so every deploy would fail"
[ -z "$owner" ] || [ "$owner" = "$user" ] || problem "$checkout is owned by $owner, not by the runner user $user"
group="$(id -gn "$user")"
user_home="$(home_of "$user")"
# No pipe into grep: a reader that stops at its first match can kill the writer with SIGPIPE, failing the check
# under pipefail.
groups=" $(id -nG "$user") "
[[ "$groups" == *" docker "* ]] || problem "$user is not in the docker group"

can_run_as_user=no
if [ "$is_root" = yes ] || [ "$me" = "$user" ]; then can_run_as_user=yes; fi
as_user() { if [ "$is_root" = yes ]; then runuser -u "$user" -- "$@"; else "$@"; fi; }

if [ "$can_run_as_user" = yes ]; then
    if out="$(as_user docker compose version 2>&1)"; then
        echo "docker as $user: $out"
    else
        problem "$user cannot run docker compose: $out"
    fi
    if [ -n "$owner" ]; then
        echo "HEAD: $(as_user git -C "$checkout" log -1 --format='%h %s' 2>&1 || true)"
        echo "origin: $(as_user git -C "$checkout" remote get-url origin 2>&1 || true)"
        if st="$(as_user git -C "$checkout" status --porcelain 2>&1)"; then
            if [ -z "$st" ]; then echo "working tree: clean"; else echo "working tree: local changes (a deploy stops on them)"; fi
        else
            problem "git status fails in $checkout as $user: $st"
        fi
        if out="$(as_user env -u SSH_AUTH_SOCK GIT_TERMINAL_PROMPT=0 \
                GIT_SSH_COMMAND='ssh -o BatchMode=yes -o ConnectTimeout=15' \
                git -C "$checkout" ls-remote origin HEAD 2>&1)"; then
            echo "git ls-remote origin HEAD as $user, no SSH agent: ${out%%[[:space:]]*}"
        else
            problem "git ls-remote origin HEAD fails as $user without an SSH agent (the runner fetches that way): $out"
        fi
    fi
else
    echo "docker, git: not checked (a dry run as $me cannot run commands as $user without sudo)"
fi

if [ "$has_systemd" = yes ]; then
    units="$(systemctl list-unit-files --no-legend 'actions.runner.*' 2>/dev/null || true)"
    echo "actions.runner.* units: ${units:-none}"
fi
if ! command -v sudo >/dev/null; then
    echo "sudo -l for $user: sudo is not installed"
elif [ "$is_root" = yes ]; then
    echo "sudo -l for $user:"; sudo -l -U "$user" 2>&1 | sed 's/^/  /' || true
elif [ "$me" = "$user" ]; then
    echo "sudo -n -l for $user:"; sudo -n -l 2>&1 | sed 's/^/  /' || true
fi

dir="$user_home/actions-runner-footy-knowledge"
echo "runner dir: $dir"
echo "release: $RUNNER_TAG $ASSET (sha256 $SHA256)"
if [ -e "$dir" ]; then
    [ "$(stat -c %U "$dir")" = "$user" ] || problem "$dir is owned by $(stat -c %U "$dir"), not by $user"
    if [ -x "$dir/bin/Runner.Listener" ]; then echo "  extracted: yes"; else echo "  extracted: no"; fi
    if [ -f "$dir/.runner" ]; then
        echo "  registered: $(grep -io '"agentname": *"[^"]*"' "$dir/.runner" 2>/dev/null || echo yes)"
    else
        echo "  registered: no"
    fi
    echo "  $(grep '^FOOTY_CHECKOUT=' "$dir/.env" 2>/dev/null || echo 'FOOTY_CHECKOUT: not set')"
    if [ -f "$dir/.service" ] && [ "$has_systemd" = yes ]; then
        svc="$(cat "$dir/.service")"
        echo "  service: $svc, $(systemctl is-enabled "$svc" 2>&1 || true), $(systemctl is-active "$svc" 2>&1 || true)"
    else
        echo "  service: not installed"
    fi
else
    echo "  not there yet"
fi

if [ ${#problems[@]} -gt 0 ]; then
    printf '\n%s problem(s):\n' "${#problems[@]}"
    printf '  - %s\n' "${problems[@]}"
    if [ "$DRY_RUN" = yes ]; then
        printf '\ndry run: a real run would stop here, before any change.\n'
        exit 1
    fi
    die "stopped before any change."
fi
if [ "$DRY_RUN" = yes ]; then
    printf '\ndry run: nothing changed.\n'
    exit 0
fi

step "2/7 download $ASSET"
if [ -x "$dir/bin/Runner.Listener" ] && [ -x "$dir/config.sh" ]; then
    echo "already extracted"
else
    [ -d "$dir" ] || install -d -m 755 -o "$user" -g "$group" "$dir"
    tarball="$dir/$ASSET"
    as_user curl -fsSL --proto '=https' --retry 3 -o "$tarball" "$ASSET_URL"
    if ! printf '%s  %s\n' "$SHA256" "$tarball" | sha256sum -c -; then
        rm -f "$tarball"
        die "the download does not match the release digest"
    fi
    as_user tar -xzf "$tarball" -C "$dir"
    rm -f "$tarball"
fi

step "3/7 dependencies"
# The checks config.sh makes before it configures. Each output is captured before grep reads it: under pipefail a
# grep that stops at its first match could fail the check on the writer's SIGPIPE.
deps_ok() {
    local lib out
    for lib in libcoreclr.so libSystem.Security.Cryptography.Native.OpenSsl.so libSystem.IO.Compression.Native.so; do
        out="$(ldd "$dir/bin/$lib" 2>&1 || true)"
        if grep -q 'not found' <<<"$out"; then return 1; fi
    done
    out="$(ldconfig -NXv 2>&1 || true)"
    grep -q libicu <<<"$out"
}
if deps_ok; then
    echo "present"
else
    (cd "$dir" && ./bin/installdependencies.sh)
    deps_ok || die "dependencies still missing after bin/installdependencies.sh"
fi

step "4/7 register $RUNNER_NAME (label $RUNNER_LABEL)"
if [ -f "$dir/.runner" ]; then
    echo "already registered: $(grep -io '"agentname": *"[^"]*"' "$dir/.runner" 2>/dev/null || echo yes)"
else
    [ -n "$TOKEN" ] || die "no registration token"
    (cd "$dir" && ACTIONS_RUNNER_INPUT_TOKEN="$TOKEN" runuser -u "$user" -- ./config.sh --unattended \
        --url "$REPO_URL" --name "$RUNNER_NAME" --labels "$RUNNER_LABEL" --work _work --replace)
fi
TOKEN=""

step "5/7 FOOTY_CHECKOUT in $dir/.env"
env_file="$dir/.env"
want="FOOTY_CHECKOUT=$checkout"
env_changed=no
if [ -f "$env_file" ] && grep -qxF "$want" "$env_file" && [ "$(grep -c '^FOOTY_CHECKOUT=' "$env_file")" = 1 ]; then
    echo "unchanged: $want"
else
    tmp="$(mktemp "$dir/.env.XXXXXX")"
    { grep -v '^FOOTY_CHECKOUT=' "$env_file" 2>/dev/null || true; printf '%s\n' "$want"; } > "$tmp"
    chown "$user:$group" "$tmp"
    chmod 644 "$tmp"
    mv "$tmp" "$env_file"
    env_changed=yes
    echo "set: $want"
fi

step "6/7 service"
installed=no
if [ -f "$dir/.service" ]; then
    echo "installed: $(cat "$dir/.service")"
else
    (cd "$dir" && ./svc.sh install "$user")
    installed=yes
fi
svc="$(cat "$dir/.service")"
if [ "$installed" = yes ] || [ "$env_changed" = yes ] || ! systemctl is-active --quiet "$svc"; then
    systemctl restart "$svc"
    echo "restarted $svc"
else
    echo "$svc is active and nothing changed: not restarted"
fi

step "7/7 result"
enabled="$(systemctl is-enabled "$svc" 2>&1 || true)"
active="$(systemctl is-active "$svc" 2>&1 || true)"
echo "systemctl is-enabled $svc: $enabled"
echo "systemctl is-active $svc: $active"
if [ "$enabled" != enabled ] || [ "$active" != active ]; then die "$svc is not enabled and active"; fi
REMOTE
}

printf '\n==> server\n'
if [ "$dry_run" = yes ]; then
    payload | ssh -o BatchMode=yes "${ssh_login[@]}" "$host" \
        'f="$(mktemp)"; trap "rm -f \"$f\"" EXIT; cat > "$f"; bash "$f" </dev/null'
    exit 0
fi

file="$(payload | ssh -o BatchMode=yes "${ssh_login[@]}" "$host" 'f="$(mktemp)"; cat > "$f"; printf "%s\n" "$f"')" \
    || die "could not upload the server part to $host"
token=""
file="${file//[[:space:]]/}"
[[ "$file" =~ ^/[A-Za-z0-9._/-]+$ ]] || die "unexpected temp file name from $host: $file"
uploaded="$file"
if [ "$admin_user" = root ]; then run="bash $file"; else run="sudo bash $file"; fi
rc=0
ssh -t "${ssh_login[@]}" "$host" "$run; rc=\$?; rm -f $file; exit \$rc" || rc=$?
# 0: the session ran to its end, including the rm, so there is nothing left for on_exit to remove.
[ "$rc" -ne 0 ] || uploaded=""
[ "$rc" -eq 0 ] || { printf 'ERROR: the server part failed on %s (exit %s)\n' "$host" "$rc" >&2; exit "$rc"; }

printf '\n==> waiting for %s to be online\n' "$name"
# gh's stderr of the last listing: a failing listing is retried, and only reported when it still fails at the end.
gh_err_file="$(mktemp)"
gh_err="" status=""
for i in $(seq 1 30); do
    gh_rc=0
    runners="$(gh api "repos/$repo/actions/runners" --jq '.runners[] | [.name, .status, ([.labels[].name] | join(","))] | @tsv' --paginate 2>"$gh_err_file")" \
        || gh_rc=$?
    if [ "$gh_rc" -ne 0 ]; then
        gh_err="$(tr -s '\n' ' ' < "$gh_err_file")"
        gh_err="${gh_err% }"
        [ -n "$gh_err" ] || gh_err="gh api exited $gh_rc"
        printf 'listing the runners failed (try %s of 30): %s\n' "$i" "$gh_err"
        sleep 5
        continue
    fi
    gh_err=""
    line="$(awk -F'\t' -v n="$name" '$1 == n' <<< "$runners")"
    status="$(cut -f2 <<< "$line")"
    labels="$(cut -f3 <<< "$line")"
    if [ "$status" = online ]; then
        [[ ",$labels," == *",$env,"* ]] || die "$name is online but has no label $env (labels: $labels)"
        echo "$name: online (labels: $labels)"
        exit 0
    fi
    sleep 5
done
[ -z "$gh_err" ] || die "could not list the runners: $gh_err"
die "$name is not online on GitHub after 150 s (status: ${status:-not listed})"
