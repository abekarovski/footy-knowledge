#!/usr/bin/env bash
#
# deploy.sh — merge a footy-knowledge issue's PR and follow its deploy, or release main to production.
#
# Usage:
#   deploy.sh check <issue-id> [--pr <n>]
#       The issue's PR and whether it can be merged now. Changes nothing.
#   deploy.sh staging <issue-id> [--pr <n>] [--force] [--dry-run]
#       Merges the PR (merge commit, only at the head commit that was checked), follows the
#       "Deploy to staging" run of the merge commit, checks the run's "deployed <sha>" line and
#       /up on staging, makes sure the issue is closed and Done on the board, and comments the
#       result on the issue. A PR that is already merged is not merged again: its run is followed.
#       --force merges although the issue is not "Ready for merge" on the board.
#   deploy.sh production [--tag vX.Y.Z] [--issue <id>] [--dry-run]
#       Publishes a release of main's head (default tag: the latest release's patch + 1), follows
#       the "Deploy to production" run and checks /up on production. Refuses when main's head has
#       not deployed to staging successfully. --issue comments the result on that issue.
#
# Exit codes: 0 done (or ready, for check and --dry-run), 1 failed or not mergeable,
#             2 usage, 3 needs the developer's decision (board status, several PRs).
# Log:        ~/.local/state/claude-runs/footy-deploy-<command>-<timestamp>.log
#
# Needs gh logged in with the `repo` and `project` scopes, as an admin of the repository (the
# runner list).

# shellcheck disable=SC2016  # the ``` fences in the issue comments are literal
set -euo pipefail

cmd="${1:-}"; [ $# -gt 0 ] && shift
case "$cmd" in
  check|staging|production) ;;
  -h|--help|"") sed -n '2,/^$/p' "${BASH_SOURCE[0]}" | sed 's/^# \{0,1\}//'; exit 2 ;;
  *) echo "unknown command: $cmd (check, staging, production)" >&2; exit 2 ;;
esac

log=~/.local/state/claude-runs/footy-deploy-$cmd-$(date +%Y%m%d-%H%M%S).log; mkdir -p "${log%/*}"; exec > >(tee -a "$log") 2>&1

here="$(cd "$(dirname "$(readlink -f "${BASH_SOURCE[0]}")")" && pwd -P)"
config="$here/../../_shared/github-project-config.json"
REPO="$(python3 -I -c 'import json,sys; print(json.load(open(sys.argv[1]))["repo"])' "$config")"
STAGING_URL=https://footy-knowledge.tail19737d.ts.net
PRODUCTION_URL=https://footy-knowledge.com
RUN_APPEAR_WAIT=180       # seconds for the workflow run of a new commit or release to show up
RUN_FINISH_WAIT=3300      # 55 min: 15 min deploy lock wait + 30 min job timeout + queueing
POLL=15

issue=""; pr=""; force=0; dry=0; tag=""
while [ $# -gt 0 ]; do
  case "$1" in
    --pr) pr="${2:?--pr needs a number}"; shift 2 ;;
    --issue) issue="${2:?--issue needs a number}"; shift 2 ;;
    --tag) tag="${2:?--tag needs a tag}"; shift 2 ;;
    --force) force=1; shift ;;
    --dry-run) dry=1; shift ;;
    -*) echo "unknown option: $1" >&2; exit 2 ;;
    *) [ -z "$issue" ] || { echo "one issue only" >&2; exit 2; }; issue="$1"; shift ;;
  esac
done
for n in "$issue" "$pr"; do
  [ -z "$n" ] || [[ "$n" =~ ^[0-9]+$ ]] || { echo "not a number: $n" >&2; exit 2; }
done
if [ "$cmd" != production ] && [ -z "$issue" ]; then echo "usage: deploy.sh $cmd <issue-id>" >&2; exit 2; fi

say()  { printf '%s\n' "$*"; }
ok()   { printf 'ok      %s\n' "$*"; }
warn() { printf 'WARN    %s\n' "$*"; }
bad()  { printf 'FAIL    %s\n' "$*"; }
done_log() { say; say "log: $log"; }

# runner_online <label>: the repository's self-hosted runner with that label is online.
runner_online() {
  local label="$1" status
  status="$(gh api "repos/$REPO/actions/runners" \
    --jq ".runners[] | select(any(.labels[]; .name == \"$label\")) | .status" | head -1)"
  if [ "$status" = online ]; then ok "runner $label online"; return 0; fi
  bad "runner $label is ${status:-not registered}: a deploy run would wait in the queue"
  return 1
}

# find_pr: sets PR_* for the issue's PR (branch <issue>-*): the open one, else the last merged one.
find_pr() {
  local rows count
  if [ -n "$pr" ]; then
    rows="$(gh pr view "$pr" -R "$REPO" --json number,headRefName,state,mergedAt \
      --jq '[.number, .headRefName, .state, (.mergedAt // "")] | @tsv')"
  else
    rows="$(gh pr list -R "$REPO" --state all --search "head:$issue-" --limit 50 \
      --json number,headRefName,state,mergedAt \
      --jq ".[] | select(.headRefName | startswith(\"$issue-\")) | [.number, .headRefName, .state, (.mergedAt // \"\")] | @tsv")"
    local open; open="$(awk -F'\t' '$3 == "OPEN"' <<<"$rows")"
    count="$(grep -c . <<<"$open" || true)"
    if [ "$count" -gt 1 ]; then
      bad "issue #$issue has $count open PRs; pick one with --pr:"; say "$open"; exit 3
    elif [ "$count" = 1 ]; then
      rows="$open"
    else
      rows="$(awk -F'\t' '$3 == "MERGED"' <<<"$rows" | sort -t$'\t' -k4 -r | head -1)"
    fi
  fi
  [ -n "$rows" ] || { bad "issue #$issue has no open or merged PR (branch $issue-*)"; exit 1; }
  IFS=$'\t' read -r PR_NUMBER PR_BRANCH PR_STATE _ <<<"$rows"
  PR_URL="https://github.com/$REPO/pull/$PR_NUMBER"
  say "PR      #$PR_NUMBER $PR_BRANCH ($PR_STATE) $PR_URL"
}

# board_status <issue>: the issue's Status on the project board, empty when it is not on it.
board_status() {
  gh issue view "$1" -R "$REPO" --json projectItems --jq '.projectItems[0].status.name // ""'
}

# gate: checks the open PR and the issue; returns 0 ready, 1 blocked, 3 board status.
gate() {
  local tries=0 json mergeable state draft review base checks issue_state status rc=0
  while :; do
    json="$(gh pr view "$PR_NUMBER" -R "$REPO" --json mergeable,mergeStateStatus,isDraft,reviewDecision,headRefOid,statusCheckRollup,baseRefName)"
    mergeable="$(jq -r .mergeable <<<"$json")"
    # GitHub computes mergeability lazily: the first read after a push can be UNKNOWN.
    [ "$mergeable" = UNKNOWN ] && [ $tries -lt 6 ] || break
    tries=$((tries+1)); sleep 5
  done
  state="$(jq -r .mergeStateStatus <<<"$json")"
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
    DIRTY) ;;  # reported as the conflict above
    *) bad "merge state $state"; rc=1 ;;
  esac
  if [ -z "$checks" ]; then ok "checks: none failing or running"; else bad "checks not green: $checks"; rc=1; fi
  if [ "$review" != CHANGES_REQUESTED ]; then ok "no requested changes"; else bad "a review requests changes"; rc=1; fi

  issue_state="$(gh issue view "$issue" -R "$REPO" --json state --jq .state)"
  if [ "$issue_state" = OPEN ]; then ok "issue #$issue open"; else warn "issue #$issue is $issue_state"; fi
  runner_online staging || rc=1

  status="$(board_status "$issue")"
  if [ "$status" = "Ready for merge" ]; then
    ok "board: Ready for merge"
  elif [ "$force" = 1 ]; then
    warn "board: ${status:-not on the board}, merged anyway (--force)"
  else
    say "DECIDE  board: ${status:-not on the board}, not Ready for merge (review or QA has not passed). Rerun with --force to merge anyway."
    [ "$rc" = 0 ] && rc=3
  fi
  return "$rc"
}

# find_run <workflow file> <event> <sha>: prints the newest run id for that commit, waits for it to appear.
find_run() {
  local wf="$1" ev="$2" sha="$3" waited=0 id
  while :; do
    id="$(gh run list -R "$REPO" --workflow "$wf" --event "$ev" --commit "$sha" --limit 1 --json databaseId --jq '.[0].databaseId // ""')"
    [ -n "$id" ] && { printf '%s\n' "$id"; return 0; }
    [ "$waited" -ge "$RUN_APPEAR_WAIT" ] && return 1
    sleep 10; waited=$((waited+10))
  done
}

# follow_run <run id>: waits until the run completes, printing each status change; prints nothing on stdout but the conclusion.
follow_run() {
  local id="$1" waited=0 last="" now
  while :; do
    now="$(gh run view "$id" -R "$REPO" --json status,conclusion --jq '"\(.status) \(.conclusion)"')"
    [ "$now" != "$last" ] && { say "run $id: $now" >&2; last="$now"; }
    case "$now" in completed*) printf '%s\n' "${now#completed }"; return 0 ;; esac
    [ $waited -ge $RUN_FINISH_WAIT ] && { printf 'timeout\n'; return 0; }
    sleep $POLL; waited=$((waited+POLL))
  done
}

# successor_run <workflow file> <event> <sha> <after run id>: a later run of the workflow whose
# commit contains <sha> (a newer push replaces a waiting staging run in the concurrency group).
successor_run() {
  local wf="$1" ev="$2" sha="$3" after="$4" id head cmp
  while IFS=$'\t' read -r id head; do
    [ "$id" -gt "$after" ] || continue
    cmp="$(gh api "repos/$REPO/compare/$sha...$head" --jq .status 2>/dev/null || true)"
    case "$cmp" in ahead|identical) printf '%s\t%s\n' "$id" "$head"; return 0 ;; esac
  done < <(gh run list -R "$REPO" --workflow "$wf" --event "$ev" --limit 20 --json databaseId,headSha \
             --jq 'sort_by(.databaseId) | .[] | [.databaseId, .headSha] | @tsv')
  return 1
}

# deploy_result <env> <workflow file> <event> <sha> <url>: follows the deploy of <sha> and verifies it.
# Sets RUN_URL, DEPLOYED_SHA, RESULT (one line), FAILED_LINES; returns 0 when verified.
deploy_result() {
  local env="$1" wf="$2" ev="$3" sha="$4" url="$5" id conclusion next code
  RUN_URL=""; DEPLOYED_SHA="$sha"; FAILED_LINES=""
  if ! id="$(find_run "$wf" "$ev" "$sha")"; then
    RESULT="no \"$wf\" run for $sha appeared within ${RUN_APPEAR_WAIT}s"; bad "$RESULT"; return 1
  fi
  while :; do
    RUN_URL="https://github.com/$REPO/actions/runs/$id"
    say "run     $RUN_URL ($DEPLOYED_SHA)"
    conclusion="$(follow_run "$id")"
    if [ "$conclusion" = cancelled ] && next="$(successor_run "$wf" "$ev" "$DEPLOYED_SHA" "$id")"; then
      IFS=$'\t' read -r id DEPLOYED_SHA <<<"$next"
      say "run cancelled; the newer run $id deploys ${DEPLOYED_SHA:0:7}, which contains ${sha:0:7}"
      continue
    fi
    break
  done
  if [ "$conclusion" != success ]; then
    RESULT="the $env deploy run ended $conclusion: $RUN_URL"
    FAILED_LINES="$(gh run view "$id" -R "$REPO" --log-failed 2>/dev/null | cut -f3- | tail -25 || true)"
    bad "$RESULT"; [ -z "$FAILED_LINES" ] || say "$FAILED_LINES"
    return 1
  fi
  ok "run succeeded"
  # Into a file first: grep -q closing the pipe early would fail the pipeline under pipefail.
  gh run view "$id" -R "$REPO" --log >"$tmp/run.log" 2>/dev/null || true
  if grep -qF "deployed $DEPLOYED_SHA" "$tmp/run.log"; then
    ok "run log: deployed $DEPLOYED_SHA"
  else
    RESULT="the $env run succeeded but its log has no \"deployed $DEPLOYED_SHA\" line: $RUN_URL"; bad "$RESULT"; return 1
  fi
  code="$(curl -sS -o /dev/null -w '%{http_code}' --max-time 20 "$url/up" || echo 000)"
  if [ "$code" != 200 ]; then
    RESULT="the $env run succeeded but $url/up answers $code: $RUN_URL"; bad "$RESULT"; return 1
  fi
  ok "$url/up 200"
  RESULT="deployed ${DEPLOYED_SHA:0:7} to $env ($url), run $RUN_URL, /up 200"
  return 0
}

# comment <issue> <file>
comment() { gh issue comment "$1" -R "$REPO" --body-file "$2" >/dev/null && ok "commented on issue #$1"; }

# ensure_done <issue>: the issue is closed and its board Status is Done.
ensure_done() {
  local state status item ids waited=0
  state="$(gh issue view "$1" -R "$REPO" --json state --jq .state)"
  if [ "$state" != CLOSED ]; then
    gh issue close "$1" -R "$REPO" --reason completed >/dev/null && ok "closed issue #$1 (the PR body did not close it)"
  else
    ok "issue #$1 closed"
  fi
  # The board's own workflow moves a closed issue to Done a few seconds after the close.
  while status="$(board_status "$1")"; [ "$status" != Done ] && [ $waited -lt 30 ]; do sleep 5; waited=$((waited+5)); done
  if [ "$status" = Done ]; then ok "board: Done"; return 0; fi
  ids="$(python3 -I -c 'import json,sys; c=json.load(open(sys.argv[1])); print(c["project_number"], c["owner"], c["project_id"], c["status_field_id"], c["status_options"]["Done"])' "$config")"
  read -r num owner pid fid done_id <<<"$ids"
  item="$(gh project item-add "$num" --owner "$owner" --url "https://github.com/$REPO/issues/$1" --format json --jq .id)"
  gh project item-edit --id "$item" --project-id "$pid" --field-id "$fid" --single-select-option-id "$done_id" >/dev/null
  ok "board: ${status:-not on the board} -> Done"
}

tmp="$(mktemp -d)"; trap 'rm -rf "$tmp"; done_log' EXIT

case "$cmd" in
  check)
    find_pr
    [ "$PR_STATE" = OPEN ] || { say "PR #$PR_NUMBER is $PR_STATE: staging follows its deploy run, nothing to merge"; exit 0; }
    gate && say "READY   PR #$PR_NUMBER can be merged"
    ;;

  staging)
    find_pr
    case "$PR_STATE" in
      OPEN)
        set +e; gate; rc=$?; set -e
        [ "$rc" = 0 ] || exit "$rc"
        if [ "$dry" = 1 ]; then say "dry-run: would merge PR #$PR_NUMBER at ${PR_HEAD:0:7} with a merge commit"; exit 0; fi
        gh pr merge "$PR_NUMBER" -R "$REPO" --merge --match-head-commit "$PR_HEAD"
        ok "merged PR #$PR_NUMBER"
        ;;
      MERGED) say "PR #$PR_NUMBER is already merged: following its deploy"
              [ "$dry" = 1 ] && exit 0 ;;
      *) bad "PR #$PR_NUMBER is $PR_STATE"; exit 1 ;;
    esac
    sha=""; for _ in 1 2 3 4 5 6; do
      sha="$(gh pr view "$PR_NUMBER" -R "$REPO" --json mergeCommit --jq '.mergeCommit.oid // ""')"
      [ -n "$sha" ] && break; sleep 5
    done
    [ -n "$sha" ] || { bad "PR #$PR_NUMBER has no merge commit"; exit 1; }
    say "commit  $sha"
    if deploy_result staging deploy-on-staging.yml push "$sha" "$STAGING_URL"; then
      ensure_done "$issue"
      printf 'Merged PR #%s and deployed to staging: %s.\n' "$PR_NUMBER" "$RESULT" >"$tmp/body"
      comment "$issue" "$tmp/body"
      say; say "DONE    $RESULT"
    else
      { printf 'Merged PR #%s; the staging deploy failed: %s\n' "$PR_NUMBER" "$RESULT"
        [ -z "$FAILED_LINES" ] || printf '\n```\n%s\n```\n' "$FAILED_LINES"; } >"$tmp/body"
      comment "$issue" "$tmp/body"
      say; say "FAILED  $RESULT"; exit 1
    fi
    ;;

  production)
    main="$(gh api "repos/$REPO/commits/main" --jq .sha)"
    say "main    $main"
    latest="$(gh release list -R "$REPO" --limit 1 --exclude-drafts --json tagName --jq '.[0].tagName // ""')"
    if [ -n "$latest" ]; then
      latest_sha="$(gh api "repos/$REPO/commits/$latest" --jq .sha)"
      say "latest  release $latest at ${latest_sha:0:7}"
      if [ "$latest_sha" = "$main" ]; then say "NOTHING main is already released as $latest"; exit 0; fi
    fi
    if [ -z "$tag" ]; then
      [[ "$latest" =~ ^v([0-9]+)\.([0-9]+)\.([0-9]+)$ ]] || { bad "latest release tag '${latest:-none}' is not vX.Y.Z; pass --tag"; exit 2; }
      tag="v${BASH_REMATCH[1]}.${BASH_REMATCH[2]}.$((BASH_REMATCH[3]+1))"
    fi
    [[ "$tag" =~ ^v[0-9]+\.[0-9]+\.[0-9]+$ ]] || { bad "tag $tag is not vX.Y.Z"; exit 2; }
    if gh api "repos/$REPO/git/ref/tags/$tag" >/dev/null 2>&1; then bad "tag $tag already exists"; exit 1; fi
    say "tag     $tag"

    # Only what deployed to staging goes to production.
    if ! sid="$(RUN_APPEAR_WAIT=0 find_run deploy-on-staging.yml push "$main")"; then
      bad "main's head ${main:0:7} has no staging deploy run"; exit 1
    fi
    sconc="$(gh run view "$sid" -R "$REPO" --json status,conclusion --jq '"\(.status) \(.conclusion)"')"
    case "$sconc" in
      "completed success") ok "staging run $sid succeeded for ${main:0:7}" ;;
      completed*) bad "staging run $sid for ${main:0:7} ended ${sconc#completed }"; exit 1 ;;
      *) say "staging run $sid for ${main:0:7} is $sconc; waiting"
         sconc="$(follow_run "$sid")"
         [ "$sconc" = success ] || { bad "staging run $sid ended $sconc"; exit 1; }
         ok "staging run $sid succeeded" ;;
    esac
    runner_online production || exit 1

    if [ -n "$latest" ]; then
      say; say "Ships (${latest}..${main:0:7}):"
      gh api "repos/$REPO/compare/$latest...$main" --jq '.commits[] | .commit.message | select(startswith("Merge pull request #")) | "  " + (split("\n") | map(select(. != ""))[0:2] | join(": "))'
      say
    fi
    if [ "$dry" = 1 ]; then say "dry-run: would publish release $tag at ${main:0:7}"; exit 0; fi

    gh release create "$tag" -R "$REPO" --target "$main" --generate-notes >/dev/null
    ok "published release $tag: https://github.com/$REPO/releases/tag/$tag"
    if deploy_result production deploy-on-production.yml release "$main" "$PRODUCTION_URL"; then
      if [ -n "$issue" ]; then
        printf 'Released in %s and deployed to production: %s.\n' "$tag" "$RESULT" >"$tmp/body"
        comment "$issue" "$tmp/body"
      fi
      say; say "DONE    $tag: $RESULT"
    else
      if [ -n "$issue" ]; then
        { printf 'Release %s: the production deploy failed: %s\n' "$tag" "$RESULT"
          [ -z "$FAILED_LINES" ] || printf '\n```\n%s\n```\n' "$FAILED_LINES"; } >"$tmp/body"
        comment "$issue" "$tmp/body"
      fi
      say; say "FAILED  $tag: $RESULT"; exit 1
    fi
    ;;
esac
