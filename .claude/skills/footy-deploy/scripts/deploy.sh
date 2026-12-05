#!/usr/bin/env bash
#
# deploy.sh — merge a footy-knowledge issue's PR and follow its deploy, or release main to production.
#
# Usage:
#   deploy.sh check <issue-id> [--pr <n>] [--force]
#       The issue's PR and whether it can be merged now. Changes nothing. The issue's Status on
#       board 4 decides whether it is "Ready for merge"; only when it is not on board 4 or its item
#       there has no Status, the label status:ready-for-merge counts (the fallback of
#       _shared/issue-status-mapping.md). The PR is the open one; without one, the last merged one.
#       A merged PR of an open issue that was reopened after the merge belongs to the earlier work:
#       DECIDE (exit 3) unless --pr names it; then staging follows its deploy but leaves the issue
#       open, its board status and labels as they are, and runs no cleanup. Any staging runner with
#       the label online passes.
#   deploy.sh staging <issue-id> [--pr <n>] [--force] [--dry-run]
#       Merges the PR (merge commit, only at the head commit that was checked; a refused merge is a
#       FAIL with nothing merged), follows the "Deploy to staging" run of the merge commit, checks
#       the run's "deployed <sha>" line and /up on staging, closes the issue and sets Done on board 4
#       itself (no board workflow does it; also after a failed close; on a failed board move the
#       label fallback status:done),
#       comments the result on the issue and runs _shared/cleanup-issue.sh <issue-id> (not after a
#       failure or --dry-run; a failed cleanup only warns; skipped with a WARN when the current
#       directory is inside the issue's worktree, or when the branch of an <issue-id>-* or
#       qa-<issue-id> worktree has commits not in its merged PR(s), or that can't be checked; a
#       missing PR head is fetched from origin pull/<n>/head). A PR that is already merged is not
#       merged again: its run is followed. The gate warns when the branch is behind main. The job logs
#       (jobs API, not `gh run view --log`) are read up to 6 times and /up up to 3 times (re-reads,
#       never a rerun). The merge commit is read up to 6 times; still unread is FAILED (the PR is
#       merged; follow its staging deploy by hand). A run cancelled for a newer one is followed to
#       the newer run whose commit contains the merge commit (from the newest 100 runs).
#       --force merges although the issue is not "Ready for merge" on the board.
#       --pr must be a PR of the issue's branch (<issue-id>-*) in this repository; a PR from a fork is
#       never merged (and never picked without --pr).
#   deploy.sh production [--tag vX.Y.Z] [--issue <id>] [--dry-run]
#       Publishes a release of main's head (default tag: the patch + 1 of GitHub's latest release,
#       repos/<repo>/releases/latest; a 404 there means no release yet, then --tag is needed), follows
#       the "Deploy to production" run and checks /up on production. Refuses when main's head has
#       not deployed to staging successfully; a refused release is a FAIL with nothing released.
#       Before the release it runs the full suite on main's head (full-suite.sh next to this script, on this
#       machine: Pest, the static checks and the browser smoke set with the bundle budget checks), after the
#       staging-run and runner checks: a failing suite is the
#       FAIL line "full suite failed on <sha12>: nothing was released", exit 1, no issue comment. After a pass the
#       production runner, main's head and the tag are read again; a runner that went offline is a FAIL, a tag
#       that was taken meanwhile is the FAIL line "tag <tag> was taken while the suite ran: nothing was
#       released" (exit 1, no issue comment; another error than a 404 on that read: "could not read tag <tag>
#       after the suite: nothing was released"), a main that
#       moved on is the WARN line "main moved to <sha12> during the suite; releasing the tested <sha12>" and the
#       release is still the tested commit. The suite does not run when main is already the latest release,
#       and never for check or staging. --dry-run prints `dry-run: would run the full suite on <sha12>` and
#       runs nothing.
#       When main is already the latest release, its production run decides: succeeded -> NOTHING
#       (exit 0); still going -> followed and verified (in both, a --tag other than that release: FAIL);
#       failed, cancelled or none after RUN_APPEAR_WAIT -> FAIL (exit 1; none with --dry-run: a
#       dry-run line, exit 0). A latest release tag that
#       is not vX.Y.Z needs --tag (FAIL, exit 1). A failed read before the release is a FAIL with
#       nothing released; the tag is free only on a 404. The staging run of main's head may take
#       RUN_APPEAR_WAIT to show up. --dry-run never waits: not for a run to appear, nor for one to
#       finish. --issue comments the result on that issue.
#   After a verified deploy (staging after the cleanup, production after DONE or NOTHING) it runs sync-skills.sh next to this
#   script (staging passes the merge commit): when the deploy shipped changed skills or agents, the main checkout is
#   fast-forwarded to origin/main and they are reinstalled. A failure there is a WARN line; the deploy still counts.
#   A deploy run (or the staging run production waits for) still going after 70 min is PENDING
#   (exit 4), not a failure: nothing is commented, closed or cleaned up; run the skill again.
#   No answer is a FAIL (exit 1) with no failure comment, no close and no cleanup, since the deploy
#   may be fine: no run listed within RUN_APPEAR_WAIT after the merge or the release, 3 failed
#   reads in a row of the run list or the run, a failed compare that leaves
#   open whether a newer run contains the commit, job logs still unreadable on the 6th read, or
#   /up giving no HTTP answer on its last try with no 200 before (curl 000, e.g. this machine off
#   the tailnet). Waits are measured against the clock.
#   The failure comments fence the failed log lines with more backticks than any run in them.
#
# Options: --pr and --force only for check and staging; --issue and --tag only for production,
#          which takes no positional issue id. -h or --help anywhere prints this header (exit 0).
#          Anything else is a usage error (exit 2).
# Exit codes: 0 done (or ready, for check and --dry-run; --help), 1 failed or not mergeable,
#             2 usage, 3 needs the developer's decision (board status, several PRs, an issue
#             reopened after its PR was merged), 4 PENDING (a run still going after 70 min).
# Log:        ~/.local/state/claude-runs/footy-deploy-<first argument>-<timestamp>.log for every run,
#             --help and argument errors included (<first argument> only when it is [a-z-], else
#             none); every exit prints its path.
#
# Needs gh, jq, curl, git and python3. gh logged in with the `repo` and `project` scopes, as an admin
# of the repository (the runner list). `production` also needs Docker and an init.sh'd main checkout (full-suite.sh).

# shellcheck disable=SC2016  # the ``` fences in the issue comments are literal
set -euo pipefail
lname="${1:-none}"; [[ "$lname" =~ ^[a-z-]+$ ]] || lname=none
log=~/.local/state/claude-runs/footy-deploy-$lname-$(date +%Y%m%d-%H%M%S).log; mkdir -p "${log%/*}"; exec > >(tee -a "$log") 2>&1
tmp=""
say()  { printf '%s\n' "$*"; }
ok()   { printf 'ok      %s\n' "$*"; }
warn() { printf 'WARN    %s\n' "$*"; }
bad()  { printf 'FAIL    %s\n' "$*"; }
done_log() { say; say "log: $log"; }
trap '[ -z "$tmp" ] || rm -rf "$tmp"; done_log' EXIT

usage() { sed -n '2,/^$/p' "${BASH_SOURCE[0]}" | sed 's/^# \{0,1\}//'; exit "$1"; }

cmd="${1:-}"; [ $# -gt 0 ] && shift
case "$cmd" in
  check|staging|production) ;;
  -h|--help) usage 0 ;;
  "") usage 2 ;;
  *) echo "unknown command: $cmd (check, staging, production)" >&2; exit 2 ;;
esac

here="$(cd "$(dirname "$(readlink -f "${BASH_SOURCE[0]}")")" && pwd -P)"
config="$here/../../_shared/github-project-config.json"
cfg="$(python3 -I -c 'import json,sys; c=json.load(open(sys.argv[1])); print(c["repo"], c["project_id"])' "$config")"
read -r REPO PROJECT_ID <<<"$cfg"
STAGING_URL=https://footy-knowledge.tail19737d.ts.net
PRODUCTION_URL=https://footy-knowledge.com
RUN_APPEAR_WAIT=180       # seconds for the workflow run of a new commit or release to show up
# 70 min: up to 30 min queued behind another run of the same concurrency group (cancel-in-progress: false), then up
# to 30 min of job (timeout-minutes: 30; server-deploy.sh's 15 min lock wait runs inside it), plus 10 min slack.
RUN_FINISH_WAIT=4200
POLL=15

pos=""; issue_opt=""; pr=""; force=0; dry=0; tag=""
while [ $# -gt 0 ]; do
  case "$1" in
    --pr|--issue|--tag)
      if [ $# -lt 2 ] || [ -z "$2" ]; then echo "$1 needs a value" >&2; exit 2; fi
      case "$1" in --pr) pr="$2" ;; --issue) issue_opt="$2" ;; --tag) tag="$2" ;; esac
      shift 2 ;;
    --force) force=1; shift ;;
    --dry-run) dry=1; shift ;;
    -h|--help) usage 0 ;;
    -*) echo "unknown option: $1" >&2; exit 2 ;;
    *) [ -z "$pos" ] || { echo "one issue only" >&2; exit 2; }; pos="$1"; shift ;;
  esac
done
# Each option belongs to its command: one in the wrong place would be ignored silently.
if [ "$cmd" = production ]; then
  [ -z "$pos" ] || { echo "production takes no issue id; use --issue <id>" >&2; exit 2; }
  [ -z "$pr" ] || { echo "--pr is only for check and staging" >&2; exit 2; }
  [ "$force" = 0 ] || { echo "--force is only for check and staging" >&2; exit 2; }
  issue="$issue_opt"
else
  [ -z "$issue_opt" ] || { echo "--issue is only for production (check and staging take the issue id)" >&2; exit 2; }
  [ -z "$tag" ] || { echo "--tag is only for production" >&2; exit 2; }
  issue="$pos"
fi
for n in "$issue" "$pr"; do
  [ -z "$n" ] || [[ "$n" =~ ^[0-9]+$ ]] || { echo "not a number: $n" >&2; exit 2; }
done
if [ "$cmd" != production ] && [ -z "$issue" ]; then echo "usage: deploy.sh $cmd <issue-id>" >&2; exit 2; fi
if [ -n "$tag" ] && ! [[ "$tag" =~ ^v[0-9]+\.[0-9]+\.[0-9]+$ ]]; then echo "tag $tag is not vX.Y.Z" >&2; exit 2; fi

tmp="$(mktemp -d)"

# runner_online <label>: a self-hosted runner of the repository with that label is online. Any one will do: a stale
# offline registration next to the live runner must not block the deploy. Without one, the first status is reported.
runner_online() {
  local label="$1" statuses
  if ! statuses="$(gh api "repos/$REPO/actions/runners" \
    --jq ".runners[] | select(any(.labels[]; .name == \"$label\")) | .status")"; then
    bad "could not read the runners of $REPO"; return 1
  fi
  if grep -qx online <<<"$statuses"; then ok "runner $label online"; return 0; fi
  bad "runner $label is $(head -1 <<<"$statuses" | sed 's/^$/not registered/'): a deploy run would wait in the queue"
  return 1
}

# find_pr: sets PR_* for the issue's PR (branch <issue>-*, head in this repository): the open one, else the last
# merged one. Rows: number, branch, state, mergedAt, isCrossRepository. The repository is public: anyone can open a
# PR from a fork on a branch named <issue>-*, so a fork PR is never a candidate and --pr of one fails.
find_pr() {
  local rows count
  if [ -n "$pr" ]; then
    rows="$(gh pr view "$pr" -R "$REPO" --json number,headRefName,state,mergedAt,isCrossRepository \
      --jq '[.number, .headRefName, .state, (.mergedAt // ""), .isCrossRepository] | @tsv')" \
      || { bad "could not read PR #$pr"; exit 1; }
    if [ "$(awk -F'\t' '{print $5}' <<<"$rows")" != false ]; then
      bad "PR #$pr is from a fork (its head is not in $REPO): never merged by this script"; exit 1
    fi
  else
    rows="$(gh pr list -R "$REPO" --state all --search "head:$issue-" --limit 50 \
      --json number,headRefName,state,mergedAt,isCrossRepository \
      --jq ".[] | select(.headRefName | startswith(\"$issue-\")) | [.number, .headRefName, .state, (.mergedAt // \"\"), .isCrossRepository] | @tsv")" \
      || { bad "could not list the PRs of issue #$issue"; exit 1; }
    awk -F'\t' 'NF && $5 != "false" { printf "WARN    PR #%s %s (%s) is from a fork: never a candidate\n", $1, $2, $3 }' <<<"$rows"
    rows="$(awk -F'\t' '$5 == "false"' <<<"$rows")"
    local open; open="$(awk -F'\t' '$3 == "OPEN"' <<<"$rows")"
    count="$(grep -c . <<<"$open" || true)"
    if [ "$count" -gt 1 ]; then
      bad "issue #$issue has $count open PRs; pick one with --pr:"; say "$open"; exit 3
    elif [ "$count" = 1 ]; then
      rows="$open"
    else
      rows="$(awk -F'\t' '$3 == "MERGED"' <<<"$rows" | sort -t$'\t' -k4 -r | sed -n 1p)"
    fi
  fi
  [ -n "$rows" ] || { bad "issue #$issue has no open or merged PR (branch $issue-*)"; exit 1; }
  # Tab is IFS whitespace: an empty mergedAt (an open PR) collapses, so PR_MERGED_AT counts only for a merged one.
  IFS=$'\t' read -r PR_NUMBER PR_BRANCH PR_STATE PR_MERGED_AT _ <<<"$rows"
  [ "$PR_STATE" = MERGED ] || PR_MERGED_AT=""
  PR_URL="https://github.com/$REPO/pull/$PR_NUMBER"
  say "PR      #$PR_NUMBER $PR_BRANCH ($PR_STATE) $PR_URL"
  # --pr names any PR: merging one of another issue would close this issue for nothing.
  if [[ "$PR_BRANCH" != "$issue-"* ]]; then
    bad "PR #$PR_NUMBER is on branch $PR_BRANCH, not $issue-*: not a PR of issue #$issue"; exit 1
  fi
  # A merged PR of an issue reopened after the merge belongs to the earlier work, not to the follow-up: without --pr it
  # is DECIDE; with --pr its deploy is followed, but the issue stays open (PR_BEFORE_REOPEN=1). A merged PR of an open
  # issue never reopened since (a re-run after PENDING or after a failed close) is this work: followed and closed.
  PR_BEFORE_REOPEN=0
  if [ "$PR_STATE" = MERGED ] && merged_before_reopen; then
    PR_BEFORE_REOPEN=1
    if [ -z "$pr" ]; then
      say "DECIDE  issue #$issue is open and has no open PR; its last merged PR #$PR_NUMBER was merged at $PR_MERGED_AT, before the issue was reopened at $REOPENED_AT. Pass --pr $PR_NUMBER to follow that deploy."
      exit 3
    fi
  fi
}

# merged_before_reopen: issue $issue is open and its latest "reopened" timeline event is later than PR_MERGED_AT
# (both ISO 8601 UTC, so they compare as strings). Sets REOPENED_AT. A failed read stops the script.
merged_before_reopen() {
  local state
  REOPENED_AT=""
  state="$(gh issue view "$issue" -R "$REPO" --json state --jq .state)" \
    || { bad "could not read the state of issue #$issue"; exit 1; }
  [ "$state" = OPEN ] || return 1
  REOPENED_AT="$(gh api "repos/$REPO/issues/$issue/timeline" --paginate --jq '.[] | select(.event == "reopened") | .created_at')" \
    || { bad "could not read the timeline of issue #$issue"; exit 1; }
  REOPENED_AT="$(sort <<<"$REOPENED_AT" | tail -1)"
  [ -n "$REOPENED_AT" ] && [[ "$REOPENED_AT" > "$PR_MERGED_AT" ]]
}

# board_status <issue>: the issue's Status on the project board (PROJECT_ID), empty when it is not on it or has none.
# GraphQL, not `gh issue view --json projectItems`: that gives each item's project only by its title.
board_status() {
  gh api graphql -F owner="${REPO%/*}" -F repo="${REPO#*/}" -F number="$1" -f query='
    query($owner: String!, $repo: String!, $number: Int!) {
      repository(owner: $owner, name: $repo) { issue(number: $number) { projectItems(first: 100) { nodes {
        project { id }
        fieldValueByName(name: "Status") { ... on ProjectV2ItemFieldSingleSelectValue { name } }
      } } } }
    }' | jq -r --arg pid "$PROJECT_ID" \
      '[.data.repository.issue.projectItems.nodes[]? | select(.project.id == $pid) | .fieldValueByName.name // ""][0] // ""'
}

# gate: checks the open PR and the issue; returns 0 ready, 1 blocked (also when the board or the labels can't be
# read), 3 board status.
gate() {
  local tries=0 json mergeable state draft review base checks issue_state status labels behind rc=0
  while :; do
    json="$(gh pr view "$PR_NUMBER" -R "$REPO" --json mergeable,mergeStateStatus,isDraft,reviewDecision,headRefOid,statusCheckRollup,baseRefName)" \
      || { bad "could not read PR #$PR_NUMBER"; return 1; }
    mergeable="$(jq -r .mergeable <<<"$json")"
    state="$(jq -r .mergeStateStatus <<<"$json")"
    # GitHub computes both lazily: a read after a push can give UNKNOWN for either. 7 reads, 5 s apart.
    if { [ "$mergeable" != UNKNOWN ] && [ "$state" != UNKNOWN ]; } || [ $tries -ge 6 ]; then break; fi
    tries=$((tries+1)); sleep 5
  done
  draft="$(jq -r .isDraft <<<"$json")"
  review="$(jq -r '.reviewDecision // ""' <<<"$json")"
  PR_HEAD="$(jq -r .headRefOid <<<"$json")"
  checks="$(jq -r '[.statusCheckRollup[]? | if (.conclusion // "") != "" then .conclusion else (.state // .status) end] | map(select(. != "SUCCESS" and . != "NEUTRAL" and . != "SKIPPED")) | join(",")' <<<"$json")"

  base="$(jq -r .baseRefName <<<"$json")"
  if [ "$base" = main ]; then ok "base main"; else bad "base is $base, not main"; rc=1; fi
  if [ "$draft" = false ]; then ok "not a draft"; else bad "PR is a draft"; rc=1; fi
  case "$mergeable" in
    MERGEABLE) ok "no conflicts with main" ;;
    CONFLICTING) bad "PR conflicts with main"; rc=1 ;;
    *) bad "GitHub reports mergeable=$mergeable"; rc=1 ;;
  esac
  case "$state" in
    CLEAN|HAS_HOOKS) ok "merge state $state" ;;
    BEHIND) warn "branch is behind main: the merge commit combines code that was not tested together" ;;
    DIRTY) [ "$mergeable" = CONFLICTING ] || { bad "merge state DIRTY"; rc=1; } ;;  # a conflict is reported above
    # mergeable MERGEABLE says there is no conflict; the merge itself still checks the head. Any other mergeable
    # value is a FAIL above already.
    UNKNOWN) [ "$mergeable" != MERGEABLE ] || warn "merge state still UNKNOWN after $((tries+1)) reads (no conflict; GitHub has not computed the rest)" ;;
    *) bad "merge state $state"; rc=1 ;;
  esac
  # main is unprotected, so GitHub never reports BEHIND: compare main with the PR head (a commit of a pushed branch).
  if [ "$state" != BEHIND ]; then
    if behind="$(gh api "repos/$REPO/compare/main...$PR_HEAD" --jq .behind_by)" && [[ "$behind" =~ ^[0-9]+$ ]]; then
      if [ "$behind" = 0 ]; then ok "not behind main"
      else warn "branch is behind main by $behind commit(s): the merge commit combines code that was not tested together"; fi
    else
      warn "could not check whether the branch is behind main (compare main...${PR_HEAD:0:7} failed)"
    fi
  fi
  if [ -z "$checks" ]; then ok "checks: none failing or running"; else bad "checks not green: $checks"; rc=1; fi
  if [ "$review" != CHANGES_REQUESTED ]; then ok "no requested changes"; else bad "a review requests changes"; rc=1; fi

  issue_state="$(gh issue view "$issue" -R "$REPO" --json state --jq .state)" \
    || { bad "could not read the state of issue #$issue"; return 1; }
  if [ "$issue_state" = OPEN ]; then ok "issue #$issue open"; else warn "issue #$issue is $issue_state"; fi
  runner_online staging || rc=1

  # A failed read is not "not on the board": that would ask the developer about a status nobody read.
  if ! status="$(board_status "$issue")"; then
    bad "could not read the board status of issue #$issue"; return 1
  fi
  if [ "$status" = "Ready for merge" ]; then
    ok "board: Ready for merge"
    return "$rc"
  fi
  # The label fallback of _shared/issue-status-mapping.md (set instead of the board status when `gh project` fails)
  # counts only when board 4 has no Status for the issue: a Status there decides, a leftover label never overrides it.
  labels=""
  if [ -z "$status" ] && ! labels="$(issue_labels "$issue")"; then
    bad "could not read the labels of issue #$issue"; return 1
  fi
  if grep -qxF "status:ready-for-merge" <<<"$labels"; then
    ok "board: Ready for merge (label status:ready-for-merge)"
  elif [ "$force" = 1 ]; then
    warn "board: ${status:-not on the board}, merged anyway (--force)"
  else
    say "DECIDE  board: ${status:-not on the board}, not Ready for merge (review or QA has not passed). Rerun with --force to merge anyway."
    [ "$rc" = 0 ] && rc=3
  fi
  return "$rc"
}

# find_run <workflow file> <event> <sha>: prints the newest run id for that commit, waits up to RUN_APPEAR_WAIT for it
# to appear (by the clock: slow reads count too). Returns 1 when none appeared, 2 after 3 failed reads in a row: no
# answer is not "no run yet".
find_run() {
  local wf="$1" ev="$2" sha="$3" start errs=0 id
  start="$(date +%s)"
  while :; do
    if id="$(gh run list -R "$REPO" --workflow "$wf" --event "$ev" --commit "$sha" --limit 1 --json databaseId --jq '.[0].databaseId // ""')"; then
      errs=0
      [ -n "$id" ] && { printf '%s\n' "$id"; return 0; }
      [ $(( $(date +%s) - start )) -ge "$RUN_APPEAR_WAIT" ] && return 1
    else
      errs=$((errs+1)); [ "$errs" -ge 3 ] && return 2
    fi
    sleep 10
  done
}

# follow_run <run id>: waits until the run completes, printing each status change; prints nothing on stdout but the
# conclusion, "timeout" after RUN_FINISH_WAIT by the clock (slow reads count too), or "unread" after 3 failed reads in
# a row (no answer is not "still going").
follow_run() {
  local id="$1" start errs=0 last="" now
  start="$(date +%s)"
  while :; do
    if now="$(gh run view "$id" -R "$REPO" --json status,conclusion --jq '"\(.status) \(.conclusion)"')"; then
      errs=0
      [ "$now" != "$last" ] && { say "run $id: $now" >&2; last="$now"; }
      case "$now" in completed*) printf '%s\n' "${now#completed }"; return 0 ;; esac
    else
      errs=$((errs+1)); [ "$errs" -ge 3 ] && { printf 'unread\n'; return 0; }
    fi
    [ $(( $(date +%s) - start )) -ge "$RUN_FINISH_WAIT" ] && { printf 'timeout\n'; return 0; }
    sleep "$POLL"
  done
}

# successor_run <workflow file> <event> <sha> <after run id>: a later run of the workflow whose commit contains <sha>
# (a newer push replaces a waiting staging run in the concurrency group); prints "<id>\t<sha>". Returns 1 when no
# listed newer run contains <sha>, 2 when none does but a compare failed (unknown, not "none"), 3 when the run list
# failed, 4 when none does but all of the newest 100 listed runs are newer than <after> (the runs between were not
# seen: unknown).
successor_run() {
  local wf="$1" ev="$2" sha="$3" after="$4" rows id head cmp failed=0 count=0 newer=0
  rows="$(gh run list -R "$REPO" --workflow "$wf" --event "$ev" --limit 100 --json databaseId,headSha \
    --jq 'sort_by(.databaseId) | .[] | [.databaseId, .headSha] | @tsv')" || return 3
  while IFS=$'\t' read -r id head; do
    [ -n "$id" ] || continue
    count=$((count+1)); [ "$id" -le "$after" ] || newer=$((newer+1))
  done <<<"$rows"
  while IFS=$'\t' read -r id head; do
    if [ -z "$id" ] || [ "$id" -le "$after" ]; then continue; fi
    if ! cmp="$(gh api "repos/$REPO/compare/$sha...$head" --jq .status 2>/dev/null)"; then failed=1; continue; fi
    case "$cmp" in ahead|identical) printf '%s\t%s\n' "$id" "$head"; return 0 ;; esac
  done <<<"$rows"
  [ "$failed" = 0 ] || return 2
  if [ "$count" -ge 100 ] && [ "$newer" = "$count" ]; then return 4; fi
  return 1
}

# run_jobs <run id>: the run's jobs, "<job id>\t<conclusion>" per line.
run_jobs() { gh api "repos/$REPO/actions/runs/$1/jobs" --paginate --jq '.jobs[] | [.id, (.conclusion // "")] | @tsv'; }

# run_log <run id> <file>: every job's log of the run into <file>; returns 1 when a read failed. Not
# `gh run view --log`: gh 2.46.0 printed 0 lines for run 46305765728, whose job log has the "deployed" line.
run_log() {
  local jobs jid rc=0
  : >"$2"
  jobs="$(run_jobs "$1" 2>/dev/null)" || return 1
  while IFS=$'\t' read -r jid _; do
    [ -n "$jid" ] || continue
    gh api "repos/$REPO/actions/jobs/$jid/logs" >>"$2" 2>/dev/null || rc=1
  done <<<"$jobs"
  return "$rc"
}

# failed_lines <run id>: the last 25 lines of the failed job's log (the first job that concluded failure, else the
# last job), without the timestamps; nothing when it can't be read.
failed_lines() {
  local jobs jid
  jobs="$(run_jobs "$1" 2>/dev/null)" || return 0
  jid="$(awk -F'\t' '$2 == "failure" { print $1; exit }' <<<"$jobs")"
  [ -n "$jid" ] || jid="$(awk -F'\t' 'NF { j = $1 } END { print j }' <<<"$jobs")"
  [ -n "$jid" ] || return 0
  gh api "repos/$REPO/actions/jobs/$jid/logs" >"$tmp/failed.log" 2>/dev/null || return 0
  sed -E 's/^\xEF\xBB\xBF//; s/^[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9:.]+Z ?//' "$tmp/failed.log" | tail -25
}

# deploy_result <env> <workflow file> <event> <sha> <url>: follows the deploy of <sha> and verifies it.
# Sets RUN_URL, DEPLOYED_SHA, RESULT (one line), FAILED_LINES; returns 0 when verified, 4 when the run is still going
# after RUN_FINISH_WAIT (not a failed deploy), 5 when GitHub gave no answer about the run (also: none listed within
# RUN_APPEAR_WAIT) or /up gave no HTTP answer
# (the deploy may be fine: no failure comment), 1 otherwise.
deploy_result() {
  local env="$1" wf="$2" ev="$3" sha="$4" url="$5" id conclusion next code try frc=0 src lrc=0
  RUN_URL=""; DEPLOYED_SHA="$sha"; FAILED_LINES=""
  id="$(find_run "$wf" "$ev" "$sha")" || frc=$?
  if [ "$frc" = 2 ]; then
    RESULT="could not list the $wf runs of $sha"; bad "$RESULT"; return 5
  elif [ "$frc" != 0 ]; then
    # GitHub may list it later: no answer, not a failed deploy.
    RESULT="no \"$wf\" run for $sha appeared within ${RUN_APPEAR_WAIT}s; GitHub may list it later: run the skill again to follow it"
    bad "$RESULT"; return 5
  fi
  while :; do
    RUN_URL="https://github.com/$REPO/actions/runs/$id"
    say "run     $RUN_URL ($DEPLOYED_SHA)"
    conclusion="$(follow_run "$id")"
    if [ "$conclusion" = unread ]; then
      RESULT="could not read the $env run $id ($RUN_URL)"; bad "$RESULT"; return 5
    fi
    if [ "$conclusion" = cancelled ]; then
      src=0; next="$(successor_run "$wf" "$ev" "$DEPLOYED_SHA" "$id")" || src=$?
      case "$src" in
        0) IFS=$'\t' read -r id DEPLOYED_SHA <<<"$next"
           say "run cancelled; the newer run $id deploys ${DEPLOYED_SHA:0:7}, which contains ${sha:0:7}"
           continue ;;
        2) RESULT="could not tell whether a newer run contains $DEPLOYED_SHA (compare failed); run $RUN_URL was cancelled"
           bad "$RESULT"; return 5 ;;
        3) RESULT="could not tell whether a newer run contains $DEPLOYED_SHA (run list failed); run $RUN_URL was cancelled"
           bad "$RESULT"; return 5 ;;
        4) RESULT="could not tell whether a newer run contains $DEPLOYED_SHA (all of the newest 100 $wf runs are newer than run $id); run $RUN_URL was cancelled"
           bad "$RESULT"; return 5 ;;
      esac
    fi
    break
  done
  if [ "$conclusion" = timeout ]; then
    RESULT="the $env run $RUN_URL is still going after $((RUN_FINISH_WAIT / 60)) min"; return 4
  fi
  if [ "$conclusion" != success ]; then
    RESULT="the $env deploy run ended $conclusion: $RUN_URL"
    FAILED_LINES="$(failed_lines "$id")"
    bad "$RESULT"; [ -z "$FAILED_LINES" ] || say "$FAILED_LINES"
    return 1
  fi
  ok "run succeeded"
  # Re-reads, not a rerun of the deploy: one failed gh or curl call must not turn a good deploy into a failure.
  # The log goes into a file first: grep -q closing the pipe early would fail the pipeline under pipefail.
  # A last read that failed is no answer (return 5); only a log read in full without the line is a failed deploy.
  for try in 1 2 3 4 5 6; do
    lrc=0; run_log "$id" "$tmp/run.log" || lrc=1
    if grep -qF "deployed $DEPLOYED_SHA" "$tmp/run.log"; then break; fi
    if [ "$try" -lt 6 ]; then sleep 10; fi
  done
  if grep -qF "deployed $DEPLOYED_SHA" "$tmp/run.log"; then
    ok "run log: deployed $DEPLOYED_SHA"
  elif [ "$lrc" = 1 ]; then
    RESULT="could not read the job logs of run $id ($RUN_URL)"; bad "$RESULT"; return 5
  else
    RESULT="the $env run succeeded but its log has no \"deployed $DEPLOYED_SHA\" line: $RUN_URL"; bad "$RESULT"; return 1
  fi
  # 200 on any try passes at once; otherwise the last try decides. curl prints 000 when no HTTP answer came (DNS,
  # connect, TLS, timeout): that is no answer, not a failed deploy (this machine may be off the tailnet that serves
  # staging); any other HTTP code is a failed deploy.
  for try in 1 2 3; do
    code="$(curl -sS -o /dev/null -w '%{http_code}' --max-time 20 "$url/up")" || code=000
    if [ "$code" = 200 ]; then break; fi
    if [ "$try" -lt 3 ]; then sleep 5; fi
  done
  if [ "$code" = 000 ]; then
    RESULT="could not reach $url/up from this machine (no HTTP answer); the run succeeded and its log has deployed $DEPLOYED_SHA"
    bad "$RESULT"; return 5
  elif [ "$code" != 200 ]; then
    RESULT="the $env run succeeded but $url/up answers $code: $RUN_URL"; bad "$RESULT"; return 1
  fi
  ok "$url/up 200"
  RESULT="deployed ${DEPLOYED_SHA:0:7} to $env ($url), run $RUN_URL, /up 200"
  return 0
}

# cwd_in_issue_worktree <issue>: the current directory is inside <issue>-* or qa-<issue> of the worktrees dir that
# cleanup-issue.sh removes from, derived the same way (from the git common dir of this script's checkout). A session
# working there would lose its directory. Returns 1 when git can't name the checkout: cleanup-issue.sh can't either.
cwd_in_issue_worktree() {
  local common root wt cwd
  common="$(git -C "$here" rev-parse --path-format=absolute --git-common-dir 2>/dev/null)" || return 1
  root="$(dirname "$common")"
  wt="$(dirname "$root")/$(basename "$root")-worktrees"
  cwd="$(pwd -P)/"
  case "$cwd" in "$wt/$1-"*/*|"$wt/qa-$1/"*) return 0 ;; esac
  return 1
}

# worktree_branches_in_prs <issue>: the cleanup may delete the branches of the issue's worktrees. cleanup-issue.sh
# removes the worktrees <issue>-* and qa-<issue> of the worktrees dir (derived the same way) and deletes their
# branches: with -D when the branch has a merged PR, so every commit on such a branch must be in the history of one
# of its merged PRs' heads; a branch without a merged PR gets -d, which git refuses for unmerged work, so it is not
# checked. A head the local repository lacks is fetched from origin pull/<n>/head (refs and objects only, never the
# working tree). Otherwise prints why the cleanup is skipped and returns 1.
worktree_branches_in_prs() {
  local common root wt path branch rows num h n nums heads
  common="$(git -C "$here" rev-parse --path-format=absolute --git-common-dir 2>/dev/null)" || return 0
  root="$(dirname "$common")"
  wt="$(dirname "$root")/$(basename "$root")-worktrees"
  while IFS=$'\t' read -r path branch; do
    case "$(basename "$path")" in "$1"-*|"qa-$1") ;; *) continue ;; esac
    if [ "$(dirname "$path")" != "$wt" ] || [ -z "$branch" ]; then continue; fi
    if ! rows="$(gh pr list -R "$REPO" --head "$branch" --state merged --json number,headRefOid \
      --jq '.[] | [.number, .headRefOid] | @tsv')"; then
      warn "cleanup skipped: could not read the merged PRs of local branch $branch to check it for commits not in them; run cleanup-issue.sh $1 when it is checked"
      return 1
    fi
    [ -n "$rows" ] || continue
    nums=""; heads=()
    while IFS=$'\t' read -r num h; do
      [ -n "$num" ] || continue
      if ! git -C "$root" cat-file -e "$h^{commit}" 2>/dev/null; then
        git -C "$root" fetch -q origin "pull/$num/head" 2>/dev/null || true
        if ! git -C "$root" cat-file -e "$h^{commit}" 2>/dev/null; then
          warn "cleanup skipped: the head of PR #$num (${h:0:7}) is not in the local repository, even after fetching pull/$num/head; check local branch $branch for commits not in the PR, then run cleanup-issue.sh $1"
          return 1
        fi
      fi
      nums="${nums:+$nums, }#$num"; heads+=("$h")
    done <<<"$rows"
    n="$(git -C "$root" rev-list --count "refs/heads/$branch" --not "${heads[@]}")" || n=""
    if ! [[ "$n" =~ ^[0-9]+$ ]]; then
      warn "cleanup skipped: could not count the commits of local branch $branch that are not in PR $nums; run cleanup-issue.sh $1 when it is checked"
      return 1
    fi
    if [ "$n" -gt 0 ]; then
      warn "cleanup skipped: local branch $branch has $n commit(s) not in PR $nums; push or drop them, then run cleanup-issue.sh $1"
      return 1
    fi
  done < <(git -C "$root" worktree list --porcelain | awk '
    /^worktree /{ if (p) print p "\t" b; p=substr($0,10); b="" }
    /^branch /{ b=substr($0,8); sub("^refs/heads/","",b) }
    END{ if (p) print p "\t" b }')
}

# fence <text>: <text> in a Markdown code fence longer than any run of backticks in it (at least 3), after a blank line.
fence() {
  local f='```' run
  while read -r run; do
    while [ "${#f}" -le "${#run}" ]; do f="$f\`"; done
  done < <(grep -o '`\+' <<<"$1" || true)
  printf '\n%s\n%s\n%s\n' "$f" "$1" "$f"
}

# sync_skills [<sha>]: the post-deploy step on this machine. A failure only warns: the deploy is verified. The pipe
# through cat waits for the script's own tee, as with cleanup-issue.sh.
sync_skills() {
  local rc
  say
  set +e; bash "$here/sync-skills.sh" "$@" | cat; rc=${PIPESTATUS[0]}; set -e
  [ "$rc" = 0 ] || warn "skills: sync-skills.sh exited $rc; the deploy itself succeeded (see the lines above)"
}

# comment <issue> <file>: returns non-zero when the comment failed.
comment() { gh issue comment "$1" -R "$REPO" --body-file "$2" >/dev/null && ok "commented on issue #$1"; }

# issue_labels <issue>: the issue's label names, one per line.
issue_labels() { gh issue view "$1" -R "$REPO" --json labels --jq '.labels[].name'; }

# board_done <issue>: sets the issue's Status on board 4 to Done when it is not, and reads it back on the item
# (_shared/issue-status-mapping.md steps 2 to 4); returns 1 when a step fails. Board 4's workflows ("Item closed",
# "Pull request merged", "Auto-close issue") are disabled: nothing else moves a closed issue to Done, so no wait.
board_done() {
  local status item ids num owner pid fid done_id now
  status="$(board_status "$1")" || status="(status not read)"
  if [ "$status" = Done ]; then ok "board: Done"; return 0; fi
  ids="$(python3 -I -c 'import json,sys; c=json.load(open(sys.argv[1])); print(c["project_number"], c["owner"], c["project_id"], c["status_field_id"], c["status_options"]["Done"])' "$config")" || return 1
  read -r num owner pid fid done_id <<<"$ids"
  item="$(gh project item-add "$num" --owner "$owner" --url "https://github.com/$REPO/issues/$1" --format json --jq .id)" || return 1
  gh project item-edit --id "$item" --project-id "$pid" --field-id "$fid" --single-select-option-id "$done_id" >/dev/null || return 1
  # On the item itself: `gh project item-list` lags behind an edit.
  now="$(gh api graphql -f query='query($i:ID!){node(id:$i){... on ProjectV2Item{fieldValueByName(name:"Status"){... on ProjectV2ItemFieldSingleSelectValue{name}}}}}' \
    -f i="$item" --jq .data.node.fieldValueByName.name)" || return 1
  if [ "$now" != Done ]; then warn "board: the item reads ${now:-no status} after the move to Done"; return 1; fi
  ok "board: ${status:-not on the board} -> Done"
}

# stale_status_labels <labels>: the status:* labels among <labels> (one per line) other than status:done, in order.
stale_status_labels() { grep -E '^status:' <<<"$1" | grep -vxF status:done || true; }

# label_done <issue>: the label fallback of _shared/issue-status-mapping.md for Done: status:done on, every other
# status:* label off. Returns 1 when a step fails.
label_done() {
  local labels l remove=()
  labels="$(issue_labels "$1")" || return 1
  while read -r l; do [ -z "$l" ] || remove+=(--remove-label "$l"); done <<<"$(stale_status_labels "$labels")"
  gh label create status:done -R "$REPO" --force >/dev/null || return 1
  gh issue edit "$1" -R "$REPO" --add-label status:done "${remove[@]}" >/dev/null || return 1
  warn "board move failed; used the label fallback status:done"
}

# drop_status_labels <issue>: after the board move, every status:* label but status:done (left by the fallback at an
# earlier stage) goes; only warns.
drop_status_labels() {
  local labels stale l remove=()
  if ! labels="$(issue_labels "$1")"; then warn "could not read the labels of issue #$1 to remove its status:* labels"; return 0; fi
  stale="$(stale_status_labels "$labels")"
  [ -n "$stale" ] || return 0
  while read -r l; do remove+=(--remove-label "$l"); done <<<"$stale"
  if gh issue edit "$1" -R "$REPO" "${remove[@]}" >/dev/null; then
    ok "removed the label(s) $(paste -sd' ' <<<"$stale") from issue #$1"
  else
    warn "could not remove the label(s) $(paste -sd' ' <<<"$stale") from issue #$1"
  fi
}

# ensure_done <issue>: the issue is closed and Done: on board 4, else by the label fallback status:done. A failed close
# still gets the Done move. Returns 1 when the close fails or both the board move and the fallback fail. Every step
# checks its own result: callers run it as `ensure_done ... || warn`, where set -e is off.
ensure_done() {
  local state rc=0
  if ! state="$(gh issue view "$1" -R "$REPO" --json state --jq .state)"; then
    rc=1
  elif [ "$state" = CLOSED ]; then
    ok "issue #$1 closed"
  elif gh issue close "$1" -R "$REPO" --reason completed >/dev/null; then
    ok "closed issue #$1 (the PR body did not close it)"
  else
    rc=1
  fi
  if board_done "$1"; then drop_status_labels "$1"; elif ! label_done "$1"; then rc=1; fi
  return "$rc"
}

case "$cmd" in
  check)
    find_pr
    case "$PR_STATE" in
      OPEN) gate && say "READY   PR #$PR_NUMBER can be merged" ;;
      MERGED) say "PR #$PR_NUMBER is MERGED: staging follows its deploy run, nothing to merge" ;;
      *) bad "PR #$PR_NUMBER is $PR_STATE"; exit 1 ;;
    esac
    ;;

  staging)
    find_pr
    case "$PR_STATE" in
      OPEN)
        set +e; gate; rc=$?; set -e
        [ "$rc" = 0 ] || exit "$rc"
        if [ "$dry" = 1 ]; then say "dry-run: would merge PR #$PR_NUMBER at ${PR_HEAD:0:7} with a merge commit"; exit 0; fi
        # A refusal (a push after the gate moved the head, or GitHub refused) merged nothing: not a deploy failure.
        if ! gh pr merge "$PR_NUMBER" -R "$REPO" --merge --match-head-commit "$PR_HEAD"; then
          bad "merge of PR #$PR_NUMBER refused (head moved or GitHub refused): nothing was merged"; exit 1
        fi
        ok "merged PR #$PR_NUMBER"
        merged_now=1
        ;;
      MERGED) say "PR #$PR_NUMBER is already merged: following its deploy"
              [ "$dry" = 1 ] && exit 0
              merged_now=0 ;;
      *) bad "PR #$PR_NUMBER is $PR_STATE"; exit 1 ;;
    esac
    # A failed read is retried like an empty answer (GitHub can lag right after the merge).
    sha=""; for _ in 1 2 3 4 5 6; do
      sha="$(gh pr view "$PR_NUMBER" -R "$REPO" --json mergeCommit --jq '.mergeCommit.oid // ""')" || sha=""
      [ -n "$sha" ] && break; sleep 5
    done
    if [ -z "$sha" ]; then
      # The PR is merged, so staging deploys it anyway; only this script can't tell which run is its.
      RESULT="PR #$PR_NUMBER is merged but its merge commit could not be read: follow the staging deploy by hand (https://github.com/$REPO/actions/workflows/deploy-on-staging.yml)"
      { if [ "$merged_now" = 1 ]; then printf 'Merged PR #%s' "$PR_NUMBER"; else printf 'PR #%s was already merged' "$PR_NUMBER"; fi
        printf '; its merge commit could not be read, so the staging deploy was not followed: https://github.com/%s/actions/workflows/deploy-on-staging.yml\n' "$REPO"; } >"$tmp/body"
      comment "$issue" "$tmp/body" || warn "could not comment on issue #$issue"
      say; say "FAILED  $RESULT"; exit 1
    fi
    say "commit  $sha"
    drc=0; deploy_result staging deploy-on-staging.yml push "$sha" "$STAGING_URL" || drc=$?
    # GitHub gave no answer about the run: the deploy may be fine. Nothing is commented, closed or cleaned up.
    [ "$drc" != 5 ] || exit 1
    if [ "$drc" = 4 ]; then
      # Still queued or running: not a failed deploy. Nothing is commented, closed or cleaned up; a re-run follows it.
      say; say "PENDING the staging run $RUN_URL is still going after $((RUN_FINISH_WAIT / 60)) min; run the skill again to follow it"
      exit 4
    fi
    if [ "$drc" = 0 ]; then
      # The deploy is verified: from here on a failure only warns; DONE, the cleanup and exit 0 still follow.
      if [ "$PR_BEFORE_REOPEN" = 1 ]; then
        # The followed PR is the earlier work of a reopened issue: the follow-up is not done.
        warn "issue #$issue stays open: this run merged nothing (it followed PR #$PR_NUMBER's deploy)"
      else
        ensure_done "$issue" || warn "could not close issue #$issue or move it to Done; the deploy itself succeeded"
      fi
      if [ "$merged_now" = 1 ]; then
        printf 'Merged PR #%s and deployed to staging: %s.\n' "$PR_NUMBER" "$RESULT" >"$tmp/body"
      else
        printf 'PR #%s was already merged; deployed to staging: %s.\n' "$PR_NUMBER" "$RESULT" >"$tmp/body"
      fi
      comment "$issue" "$tmp/body" || warn "could not comment on issue #$issue; the deploy itself succeeded"
      say; say "DONE    $RESULT"
      # Only after a verified deploy: the worktree, its stack and the local branch. A SKIP or KEPT there
      # (uncommitted changes, an unmerged branch) does not undo the deploy. cleanup-issue.sh writes through its
      # own `exec > >(tee ...)`: the pipe through cat ends only when that tee has written its last line too, so
      # its output comes before the lines below.
      say
      if [ "$PR_BEFORE_REOPEN" = 1 ]; then
        warn "cleanup skipped: issue #$issue stays open and its worktree may hold the follow-up work; run cleanup-issue.sh $issue when that is done"
      elif cwd_in_issue_worktree "$issue"; then
        warn "cleanup skipped: the current directory $PWD is inside the issue's worktree; run cleanup-issue.sh $issue from elsewhere"
      elif ! worktree_branches_in_prs "$issue"; then
        :  # it printed why
      else
        set +e; bash "$here/../../_shared/cleanup-issue.sh" "$issue" | cat; crc=${PIPESTATUS[0]}; set -e
        [ "$crc" = 0 ] || warn "cleanup: cleanup-issue.sh $issue exited $crc; the deploy itself succeeded (see the lines above)"
      fi
      sync_skills "$sha"
    else
      { if [ "$merged_now" = 1 ]; then printf 'Merged PR #%s' "$PR_NUMBER"; else printf 'PR #%s was already merged' "$PR_NUMBER"; fi
        printf '; the staging deploy failed: %s\n' "$RESULT"
        [ -z "$FAILED_LINES" ] || fence "$FAILED_LINES"; } >"$tmp/body"
      comment "$issue" "$tmp/body" || warn "could not comment on issue #$issue"
      say; say "FAILED  $RESULT"; exit 1
    fi
    ;;

  production)
    # A failed read stops before anything is released, with its own line instead of only gh's error.
    main="$(gh api "repos/$REPO/commits/main" --jq .sha)" || { bad "could not read main's head: nothing was released"; exit 1; }
    say "main    $main"
    # GitHub's "latest" release (never a draft or a pre-release). A 404 means there is none yet; any other error is no
    # answer. gh prints the error body on stdout and "gh: Not Found (HTTP 404)" on stderr: each is grepped on its own,
    # never through a pipe (grep -q stops at its first match and the writer dies of SIGPIPE, 141 under pipefail).
    if latest="$(gh api "repos/$REPO/releases/latest" --jq .tag_name 2>"$tmp/latest.err")"; then
      :
    elif grep -qF "HTTP 404" "$tmp/latest.err" || grep -qF "HTTP 404" <<<"$latest"; then
      latest=""; say "latest  no release yet"
    else
      bad "could not read the latest release: nothing was released"; exit 1
    fi
    # --dry-run never waits for a run to appear (nor for one to finish).
    [ "$dry" = 0 ] || RUN_APPEAR_WAIT=0
    resume=0
    if [ -n "$latest" ]; then
      latest_sha="$(gh api "repos/$REPO/commits/$latest" --jq .sha)" \
        || { bad "could not read the commit of release $latest: nothing was released"; exit 1; }
      say "latest  release $latest at ${latest_sha:0:7}"
    fi
    # main is already released: only its own production run says whether there is nothing to do.
    if [ -n "$latest" ] && [ "$latest_sha" = "$main" ]; then
      # A release published seconds ago may not have its run listed yet: the normal appear wait (none with --dry-run).
      frc=0; prun="$(find_run deploy-on-production.yml release "$main")" || frc=$?
      if [ "$frc" = 2 ]; then
        bad "could not list the deploy-on-production.yml runs of $main"; exit 1
      elif [ "$frc" != 0 ] && [ "$dry" = 1 ]; then
        say "dry-run: no \"Deploy to production\" run listed yet for $latest"; exit 0
      elif [ "$frc" != 0 ]; then
        bad "$latest is the latest release but it has no \"Deploy to production\" run (deploy-on-production.yml, release ${main:0:7}; waited ${RUN_APPEAR_WAIT}s)"; exit 1
      fi
      pconc="$(gh run view "$prun" -R "$REPO" --json status,conclusion --jq '"\(.status) \(.conclusion)"')" \
        || { bad "could not read production run $prun of $latest"; exit 1; }
      case "$pconc" in
        "completed success")
           if [ -n "$tag" ] && [ "$tag" != "$latest" ]; then bad "main is already released as $latest; --tag $tag not used"; exit 1; fi
           say "NOTHING main is already released as $latest; its production run https://github.com/$REPO/actions/runs/$prun succeeded"
           [ "$dry" = 1 ] || sync_skills
           exit 0 ;;
        completed*) bad "$latest is the latest release but its production run ended ${pconc#completed }: https://github.com/$REPO/actions/runs/$prun"; exit 1 ;;
        *) if [ -n "$tag" ] && [ "$tag" != "$latest" ]; then
             bad "main is already released as $latest (its run is still going); --tag $tag not used"; exit 1
           fi
           if [ "$dry" = 1 ]; then say "dry-run: would follow production run $prun of $latest ($pconc)"; exit 0; fi
           say "main is already released as $latest; its production run $prun is $pconc: following it"
           tag="$latest"; resume=1 ;;
      esac
    fi
    if [ "$resume" = 0 ]; then
      if [ -z "$tag" ]; then
        [[ "$latest" =~ ^v([0-9]+)\.([0-9]+)\.([0-9]+)$ ]] || { bad "latest release tag '${latest:-none}' is not vX.Y.Z; pass --tag"; exit 1; }
        tag="v${BASH_REMATCH[1]}.${BASH_REMATCH[2]}.$((BASH_REMATCH[3]+1))"
      fi
      # Only a 404 means the tag is free; any other error is no answer.
      if tag_out="$(gh api "repos/$REPO/git/ref/tags/$tag" 2>&1)"; then
        bad "tag $tag already exists"; exit 1
      elif ! grep -qF "HTTP 404" <<<"$tag_out"; then
        bad "could not read tag $tag: nothing was released"; exit 1
      fi
      say "tag     $tag"

      # Only what deployed to staging goes to production. The push that made main's head may be seconds old: wait
      # for its run to appear (RUN_APPEAR_WAIT); --dry-run never waits.
      frc=0; sid="$(find_run deploy-on-staging.yml push "$main")" || frc=$?
      if [ "$frc" = 2 ]; then
        bad "could not list the deploy-on-staging.yml runs of $main: nothing was released"; exit 1
      elif [ "$frc" != 0 ]; then
        bad "main's head ${main:0:7} has no staging deploy run (waited ${RUN_APPEAR_WAIT}s)"; exit 1
      fi
      sconc="$(gh run view "$sid" -R "$REPO" --json status,conclusion --jq '"\(.status) \(.conclusion)"')" \
        || { bad "could not read staging run $sid: nothing was released"; exit 1; }
      case "$sconc" in
        "completed success") ok "staging run $sid succeeded for ${main:0:7}" ;;
        completed*) bad "staging run $sid for ${main:0:7} ended ${sconc#completed }"; exit 1 ;;
        *) if [ "$dry" = 1 ]; then
             say "dry-run: staging run $sid of main's head is ${sconc% }; would wait for it, then publish $tag"; exit 0
           fi
           say "staging run $sid for ${main:0:7} is $sconc; waiting"
           sconc="$(follow_run "$sid")"
           if [ "$sconc" = unread ]; then bad "could not read the staging run $sid: nothing was released"; exit 1; fi
           if [ "$sconc" = timeout ]; then
             say; say "PENDING the staging run https://github.com/$REPO/actions/runs/$sid of main's head is still going after $((RUN_FINISH_WAIT / 60)) min; nothing was released; run the skill again"
             exit 4
           fi
           [ "$sconc" = success ] || { bad "staging run $sid ended $sconc"; exit 1; }
           ok "staging run $sid succeeded" ;;
      esac
      runner_online production || exit 1

      # The full suite on the commit that becomes the release; a failure releases nothing and posts no comment (like
      # every other "nothing was released" FAIL). full-suite.sh writes through its own `exec > >(tee ...)`: the pipe
      # through cat ends only when that tee has written its last line too, so its output comes before the lines below.
      if [ "$dry" = 1 ]; then
        say "dry-run: would run the full suite on ${main:0:12}"
      else
        say; say "suite   running the full suite on ${main:0:12} (Pest, static checks, smoke set)"
        set +e; bash "$here/full-suite.sh" "$main" </dev/null | cat; src=${PIPESTATUS[0]}; set -e
        if [ "$src" != 0 ]; then
          bad "full suite failed on ${main:0:12}: nothing was released"; exit 1
        fi
        ok "full suite passed on ${main:0:12}"
        # The runner may be gone and main may have moved while the suite ran. The tested commit is released.
        runner_online production || exit 1
        now="$(gh api "repos/$REPO/commits/main" --jq .sha)" || now=""
        if [ -z "$now" ]; then
          warn "could not read main's head after the suite; releasing the tested ${main:0:12}"
        elif [ "$now" != "$main" ]; then
          warn "main moved to ${now:0:12} during the suite; releasing the tested ${main:0:12}"
        fi
        # The tag was free before the suite; somebody may have taken it while it ran. Same rule: only a 404 is free.
        if tag_out="$(gh api "repos/$REPO/git/ref/tags/$tag" 2>&1)"; then
          bad "tag $tag was taken while the suite ran: nothing was released"; exit 1
        elif ! grep -qF "HTTP 404" <<<"$tag_out"; then
          bad "could not read tag $tag after the suite: nothing was released"; exit 1
        fi
      fi

      if [ -n "$latest" ]; then
        say; say "Ships (${latest}..${main:0:7}):"
        gh api "repos/$REPO/compare/$latest...$main" --jq '.commits[] | .commit.message | select(startswith("Merge pull request #")) | "  " + (split("\n") | map(select(. != ""))[0:2] | join(": "))' \
          || warn "could not list the PRs since $latest"
        say
      fi
      if [ "$dry" = 1 ]; then say "dry-run: would publish release $tag at ${main:0:7}"; exit 0; fi

      # A refusal published nothing: not a deploy failure.
      if ! gh release create "$tag" -R "$REPO" --target "$main" --generate-notes >/dev/null; then
        bad "release $tag not created: nothing was released"; exit 1
      fi
      ok "published release $tag: https://github.com/$REPO/releases/tag/$tag"
    fi
    drc=0; deploy_result production deploy-on-production.yml release "$main" "$PRODUCTION_URL" || drc=$?
    # GitHub gave no answer about the run: the deploy may be fine. No comment.
    [ "$drc" != 5 ] || exit 1
    if [ "$drc" = 4 ]; then
      say; say "PENDING the production run $RUN_URL is still going after $((RUN_FINISH_WAIT / 60)) min; run the skill again to follow it"
      exit 4
    fi
    if [ "$drc" = 0 ]; then
      if [ -n "$issue" ]; then
        printf 'Released in %s and deployed to production: %s.\n' "$tag" "$RESULT" >"$tmp/body"
        comment "$issue" "$tmp/body" || warn "could not comment on issue #$issue; the deploy itself succeeded"
      fi
      say; say "DONE    $tag: $RESULT"
      sync_skills
    else
      if [ -n "$issue" ]; then
        { printf 'Release %s: the production deploy failed: %s\n' "$tag" "$RESULT"
          [ -z "$FAILED_LINES" ] || fence "$FAILED_LINES"; } >"$tmp/body"
        comment "$issue" "$tmp/body" || warn "could not comment on issue #$issue"
      fi
      say; say "FAILED  $tag: $RESULT"; exit 1
    fi
    ;;
esac
