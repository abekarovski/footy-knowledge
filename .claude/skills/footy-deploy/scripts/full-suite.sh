#!/usr/bin/env bash
#
# full-suite.sh — the production gate: Pest, the static checks (Pint, Larastan, vue-tsc, the Vite build) and the
# browser smoke set with the bundle budget checks, on one commit, in a throwaway worktree and Docker stack.
#
# Usage:
#   full-suite.sh <sha>
#       <sha> is a commit (7 to 40 hex characters) of this repository. Runs on the machine that runs it, which needs
#       Docker and a main checkout that init.sh has set up (issue-stack.sh copies its env files). Steps:
#         1. git fetch origin (refs only; the main checkout's branch and working tree are never touched);
#         2. takes an exclusive lock on <root>-worktrees/.stacks/release-gate.lock (one run at a time: the worktree,
#            the stack project and port 30000 are the same for every run), then clears a leftover run:
#            issue-stack.sh down when the worktree below or the stack's state directory
#            <root>-worktrees/.stacks/footy-30000 exists, and git worktree remove of the worktree;
#         3. git worktree add --detach <root>-worktrees/release-gate <sha>;
#         4. issue-stack.sh up, checks (Pest, Pint, Larastan, vue-tsc, build), then e2e without spec files (the smoke
#            set and the budget checks, chromium), on that worktree, port 30000 (websocket 60000); no e2e when
#            checks failed; a start and an end time is printed for each step; no timeout;
#         5. issue-stack.sh down (containers, database and images), pass or fail; a failing down is a WARN, the run
#            goes on. Pass: git worktree remove too. Failure: the worktree is kept, so the Playwright report
#            (<worktree>/src/storage/e2e/report/index.html) can be read, and the command that removes it is printed;
#            the next run clears it first (step 2). The suite log keeps the Pest and check output.
#       INT or TERM during a run (Ctrl-C, kill): the running step is stopped, issue-stack.sh down runs, the worktree is
#       kept, the line `suite   interrupted: stack stopped, worktree kept: <worktree>` is printed, exit 130. The lock
#       is released when the script exits.
#       release-gate matches neither <id>-* nor qa-<id>, so cleanup-issue.sh never touches it. Port 30000 is
#       outside the 10000 + <id> and 20000 + <id> of the issue skills.
#       The last line is `suite   pass <sha12>` or `suite   FAIL <sha12>: <up|checks|e2e> failed`.
#   -h or --help anywhere prints this header (exit 0).
#
# Exit codes: 0 pass, 1 a step failed, 2 usage or setup error (no such commit, no issue-stack.sh, the worktree could
#             not be made) or another full-suite.sh run holds the lock (`suite   another full-suite.sh run holds
#             <lock path>; nothing started`); nothing is started in that case, a run that holds the lock is not
#             touched. 130 interrupted by INT or TERM.
# Log:        ~/.local/state/claude-runs/footy-suite-<timestamp>.log, its path the first line printed. deploy.sh
#             production runs this script; its own log holds the same output.
#
# Needs git, flock and docker (through issue-stack.sh).

set -euo pipefail

PORT=30000

usage() { sed -n '2,/^$/p' "${BASH_SOURCE[0]}" | sed 's/^# \{0,1\}//'; exit "$1"; }
say()  { printf '%s\n' "$*"; }
warn() { printf 'WARN    %s\n' "$*"; }
setup_error() { say "suite   setup error: $*"; exit 2; }

for a in "$@"; do
  case "$a" in -h|--help) usage 0 ;; esac
done
if [ $# -ne 1 ]; then echo "usage: full-suite.sh <sha>" >&2; exit 2; fi
arg="$1"
if ! [[ "$arg" =~ ^[0-9a-f]{7,40}$ ]]; then echo "not a commit sha (7 to 40 hex characters): $arg" >&2; exit 2; fi

log=~/.local/state/claude-runs/footy-suite-$(date +%Y%m%d-%H%M%S).log; mkdir -p "${log%/*}"; exec > >(tee -a "$log") 2>&1
say "log     $log"

here="$(cd "$(dirname "$(readlink -f "${BASH_SOURCE[0]}")")" && pwd -P)"
common="$(git -C "$here" rev-parse --path-format=absolute --git-common-dir)" \
  || setup_error "$here is not inside a git checkout"
root="$(dirname "$common")"
worktrees="$(dirname "$root")/$(basename "$root")-worktrees"
wt="$worktrees/release-gate"
stack="$(cd "$here/../../_shared" 2>/dev/null && pwd -P)/issue-stack.sh"
[ -f "$stack" ] || setup_error "no issue-stack.sh at $stack"

git -C "$root" fetch -q origin || warn "git fetch origin failed; using the commits $root has"
full="$(git -C "$root" rev-parse --verify --quiet "$arg^{commit}")" \
  || setup_error "commit $arg is not in $root, even after fetching origin"
sha12="${full:0:12}"
say "suite   $sha12 ($full) in $wt, port $PORT"

# One run at a time: the worktree, the stack project (footy-30000) and the port are the same for every run, so a
# second run would tear down the live one in the step below. The lock is held until this script exits.
lock="$worktrees/.stacks/release-gate.lock"
mkdir -p "${lock%/*}" || setup_error "could not create ${lock%/*}"
exec 8>"$lock" || setup_error "could not open $lock"
flock -n 8 || { say "suite   another full-suite.sh run holds $lock; nothing started"; exit 2; }

# A leftover of an earlier run (kept after a failure, or an interrupted one): its worktree or its stack's state
# directory. issue-stack.sh needs the worktree directory to stop a stack, so a state directory without one gets
# the worktree back first.
if [ ! -d "$wt" ] && [ -d "$worktrees/.stacks/footy-$PORT" ]; then
  git -C "$root" worktree prune
  git -C "$root" worktree add -q --detach "$wt" "$full" 2>/dev/null \
    || warn "could not recreate the worktree for the leftover stack in $worktrees/.stacks/footy-$PORT"
fi
if [ -d "$wt" ] || [ -d "$worktrees/.stacks/footy-$PORT" ]; then
  bash "$stack" down "$wt" "$PORT" || warn "issue-stack.sh down of the leftover stack failed"
fi
git -C "$root" worktree remove --force "$wt" 2>/dev/null || true
rm -rf "$wt"
git -C "$root" worktree prune
git -C "$root" worktree add -q --detach "$wt" "$full" || setup_error "could not create the worktree $wt"

# INT and TERM: stop the running step, stop the stack, keep the worktree (its report and logs), exit 130. The step
# runs in the background and the script waits for it, so the trap runs at once and not after the step.
child=""
interrupted() {
  trap '' INT TERM
  if [ -n "$child" ]; then kill -TERM "$child" 2>/dev/null || true; wait "$child" 2>/dev/null || true; fi
  bash "$stack" down "$wt" "$PORT" || warn "issue-stack.sh down failed; remove the stack by hand: bash $stack down $wt $PORT"
  say "suite   interrupted: stack stopped, worktree kept: $wt"
  exit 130
}
trap interrupted INT TERM

# step <name> <command...>: runs the command, prints its start and end time and returns its exit code.
step() {
  local name="$1" rc=0
  shift
  say "step    $name start $(date -Is)"
  "$@" &
  child=$!
  wait "$child" || rc=$?
  child=""
  say "step    $name end $(date -Is) exit=$rc"
  return "$rc"
}

failed=""
step up bash "$stack" up "$wt" "$PORT" || failed=up
if [ -z "$failed" ]; then step checks bash "$stack" checks "$wt" "$PORT" || failed=checks; fi
if [ -z "$failed" ]; then
  step e2e bash "$stack" e2e "$wt" "$PORT" || failed=e2e
elif [ "$failed" = checks ]; then
  say "suite   e2e not run: checks failed"
else
  say "suite   checks and e2e not run: up failed"
fi

bash "$stack" down "$wt" "$PORT" || warn "issue-stack.sh down failed; remove the stack by hand: bash $stack down $wt $PORT"

if [ -n "$failed" ]; then
  say "suite   worktree kept: $wt"
  [ "$failed" != e2e ] || say "suite   Playwright report: $wt/src/storage/e2e/report/index.html"
  say "suite   remove it with:"
  say "  git -C $root worktree remove --force $wt"
  say "suite   FAIL $sha12: $failed failed"
  exit 1
fi

git -C "$root" worktree remove --force "$wt" \
  || warn "could not remove the worktree; remove it by hand: git -C $root worktree remove --force $wt"
say "suite   pass $sha12"
