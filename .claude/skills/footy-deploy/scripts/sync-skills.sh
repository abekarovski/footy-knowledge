#!/usr/bin/env bash
#
# sync-skills.sh: the post-deploy step on this machine. When a deploy ships changed skills or agents, brings the main
# checkout up to date with origin/main and reinstalls them. deploy.sh runs it after a verified deploy.
#
# Usage: bash .claude/skills/footy-deploy/scripts/sync-skills.sh [<deployed-sha>]
#
#   <deployed-sha>  the merge commit that was deployed (7 to 40 hex): its changes against its first parent count,
#                   also when the main checkout already has it
#
# A change counts when it is under .claude/skills/ or .claude/agents/: in <deployed-sha>, or on origin/main and not yet
# in the main checkout. A run that could not fetch, or found one and did not finish, leaves the marker
# <git common dir>/footy-sync-pending: every later run then installs again, until one passes. Without a change or marker
# it prints "skills  unchanged: ..." and touches nothing.
#
# With one: the main checkout (of this script's repository, also from a worktree) is fast-forwarded to origin/main,
# then .claude/skills/install.sh and install.sh --check run there. Fast-forward only: it never stashes, checks out,
# resets or makes a merge commit (merge.autoStash is overridden). A checkout that is not on main or cannot be
# fast-forwarded (diverged, local changes or ignored files in the way) is left as it is. The fast-forward moves all of
# main: when it changed files outside .claude/, a "skills  note:" line says that the local app stack was not rebuilt or
# migrated.
# It holds full-suite.sh's release-gate lock while it works: with a release suite running (it uses the main checkout's
# scripts) nothing is pulled. Two syncs run one after the other (<git common dir>/footy-sync.lock, 120 s wait).
#
# Last "skills  " line: unchanged, done or FAIL. Exit 0 (unchanged, done), 1 (FAIL), 2 (usage). Every run ends with
# the log path.
# Log: ~/.local/state/claude-runs/footy-sync-skills-<timestamp>.log

set -euo pipefail
log=~/.local/state/claude-runs/footy-sync-skills-$(date +%Y%m%d-%H%M%S).log; mkdir -p "${log%/*}"; exec > >(tee -a "$log") 2>&1

say()  { printf 'skills  %s\n' "$*"; }
verdict=0
fail() { say "FAIL: $*"; verdict=1; exit 1; }
on_exit() {
    local rc=$?
    [ "$verdict" = 1 ] || [ "$rc" = 0 ] || [ "$rc" = 2 ] || say "FAIL: sync-skills.sh stopped unexpectedly (exit $rc)"
    printf 'log: %s\n' "$log"
}
trap on_exit EXIT

sha="${1:-}"
if [ $# -gt 1 ] || { [ $# -eq 1 ] && ! [[ "$sha" =~ ^[0-9a-f]{7,40}$ ]]; }; then
    echo "usage: sync-skills.sh [<deployed-sha>]" >&2
    exit 2
fi

here="$(cd "$(dirname "$(readlink -f "${BASH_SOURCE[0]}")")" && pwd -P)"
common="$(git -C "$here" rev-parse --path-format=absolute --git-common-dir)"
root="$(dirname "$common")"
pending="$common/footy-sync-pending"
paths=(.claude/skills .claude/agents)

exec 8>>"$common/footy-sync.lock"
flock -w 120 8 || fail "another sync-skills.sh run holds $common/footy-sync.lock: nothing was pulled or installed"

# A failed fetch leaves it open whether skills changed: the marker makes the next run install.
git -C "$root" fetch -q origin main || { touch "$pending"; fail "could not fetch origin/main"; }
changed="$(git -C "$root" diff --name-only HEAD...origin/main -- "${paths[@]}")" \
    || fail "could not compare the main checkout with origin/main"
if [ -n "$sha" ]; then
    shipped="$(git -C "$root" diff --name-only "$sha^1" "$sha" -- "${paths[@]}")" \
        || fail "could not read the changes of ${sha:0:12}"
    changed+="$shipped"
fi
if [ -z "$changed" ] && [ ! -e "$pending" ]; then
    say "unchanged: nothing to pull or reinstall"
    exit 0
fi
touch "$pending"

gate="$(dirname "$root")/$(basename "$root")-worktrees/.stacks/release-gate.lock"
mkdir -p "${gate%/*}"
exec 9>>"$gate"
flock -n 9 || fail "a release suite is running (it holds $gate): nothing was pulled or installed"

branch="$(git -C "$root" symbolic-ref -q --short HEAD || true)"
[ "$branch" = main ] || fail "$root is on ${branch:-a detached HEAD}, not main: nothing was pulled or installed"
before="$(git -C "$root" rev-parse HEAD)"
git -C "$root" -c merge.autoStash=false merge --no-autostash --no-overwrite-ignore --ff-only -q origin/main \
    || fail "$root cannot be fast-forwarded to origin/main: nothing was installed"
head="$(git -C "$root" rev-parse HEAD)"
other="$(git -C "$root" diff --name-only "$before" "$head" -- . ':(exclude).claude' | wc -l)"
[ "$other" -eq 0 ] || say "note: the pull also changed $other file(s) outside .claude/; the local app stack was not rebuilt or migrated"

# install.sh exits 1 on any problem; --check right after it is the verdict.
bash "$root/.claude/skills/install.sh" || true
bash "$root/.claude/skills/install.sh" --check || fail "install.sh --check failed; main at ${head:0:12}"
rm -f "$pending"
say "done: main at ${head:0:12}, skills installed and checked; running sessions keep the old skill text until restarted, the scripts changed at once"
