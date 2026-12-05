#!/usr/bin/env bats
#
# .claude/skills/footy-deploy/scripts/deploy.sh against stubs (helpers.bash): gh answers every GitHub call, curl
# answers /up, sleep returns at once. The script runs from a copy under $BATS_TEST_TMPDIR/t, next to a copy of
# _shared/github-project-config.json, a _shared/cleanup-issue.sh stub that logs its arguments and a
# footy-deploy/scripts/full-suite.sh stub (the production gate): it logs its arguments to $STUB_LOG/suite.log, the
# line count of gh.log at the call to $STUB_LOG/suite.at, and exits with the number in $STUB_LOG/suite.exit (default
# 0). A footy-deploy/scripts/sync-skills.sh stub (the post-deploy step) logs "[<args>]" to $STUB_LOG/sync.log and
# exits with the number in $STUB_LOG/sync.exit (default 0). Nothing reaches GitHub or a server. $BATS_TEST_TMPDIR/t is an empty git repository, so the issue worktrees of the copy live under
# $BATS_TEST_TMPDIR/t-worktrees (WORKTREES), as cleanup-issue.sh derives them from the git common dir.
#
# The gh stub does not apply --jq: a rule for a --jq call prints what --jq would print. The gate's
# `gh pr view ... --json mergeable,...` call has no --jq, so its rule prints raw JSON for the real jq.

load helpers
bats_require_minimum_version 1.5.0

REPO=abekarovski/footy-knowledge
RUNS="https://github.com/$REPO/actions/runs"
HEAD_SHA=aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa
MERGE_SHA=dddddddddddddddddddddddddddddddddddddddd
NEWER_SHA=eeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeee
MAIN_SHA=cccccccccccccccccccccccccccccccccccccccc
LATEST_SHA=bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb
STAGING_UP=https://footy-knowledge.tail19737d.ts.net/up
PRODUCTION_UP=https://footy-knowledge.com/up

setup() {
    helpers_setup
    local t="$BATS_TEST_TMPDIR/t/.claude/skills"
    mkdir -p "$t/footy-deploy/scripts" "$t/_shared"
    cp "$REPO_ROOT/.claude/skills/footy-deploy/scripts/deploy.sh" "$t/footy-deploy/scripts/"
    cp "$REPO_ROOT/.claude/skills/_shared/github-project-config.json" "$t/_shared/"
    SCRIPT="$t/footy-deploy/scripts/deploy.sh"
    git init -q "$BATS_TEST_TMPDIR/t"
    WORKTREES="$BATS_TEST_TMPDIR/t-worktrees"
    cat > "$t/_shared/cleanup-issue.sh" <<EOF
#!/bin/bash
printf '%s\n' "\$*" >> "$STUB_LOG/cleanup.log"
echo "cleanup stub \$*"
exit "\$(cat "$STUB_LOG/cleanup.exit" 2>/dev/null || echo 0)"
EOF
    cat > "$t/footy-deploy/scripts/sync-skills.sh" <<EOF
#!/bin/bash
printf '[%s]\n' "\$*" >> "$STUB_LOG/sync.log"
echo "sync stub \$*"
exit "\$(cat "$STUB_LOG/sync.exit" 2>/dev/null || echo 0)"
EOF
    cat > "$t/footy-deploy/scripts/full-suite.sh" <<EOF
#!/bin/bash
printf '%s\n' "\$*" >> "$STUB_LOG/suite.log"
{ wc -l < "$STUB_LOG/gh.log" 2>/dev/null || echo 0; } | tr -d ' ' > "$STUB_LOG/suite.at"
echo "suite stub \$*"
exit "\$(cat "$STUB_LOG/suite.exit" 2>/dev/null || echo 0)"
EOF
    wrap_stub gh
    wrap_stub curl
    fake_clock
}

# fake_clock: `date +%s` answers $STUB_LOG/clock (starting at 1000000), every `sleep <n>` adds <n> to it, and so do
# the slow_gh calls; any other date call goes to the real date. A wait measured against the clock then ends after the
# same sleeps as one that sums them, unless a slow_gh call moves the clock too.
fake_clock() {
    local real_date
    real_date="$(command -v date)"
    printf '1000000' > "$STUB_LOG/clock"
    cat > "$STUB_BIN/date" <<EOF
#!/bin/bash
if [ "\$*" = "+%s" ]; then cat "$STUB_LOG/clock"; echo; exit 0; fi
exec "$real_date" "\$@"
EOF
    chmod +x "$STUB_BIN/date"
    mkdir -p "$BATS_TEST_TMPDIR/sleep-real"
    mv "$STUB_BIN/sleep" "$BATS_TEST_TMPDIR/sleep-real/sleep"
    cat > "$STUB_BIN/sleep" <<EOF
#!/bin/bash
c=\$(cat "$STUB_LOG/clock"); printf '%s' "\$((c + \${1%%.*}))" > "$STUB_LOG/clock"
exec "$BATS_TEST_TMPDIR/sleep-real/sleep" "\$@"
EOF
    chmod +x "$STUB_BIN/sleep"
}

# slow_gh <glob> <seconds>: every gh call whose "$*" matches <glob> moves the fake clock on by <seconds> before the
# stubs answer it (a slow GitHub). The stub moves to its own directory under its own name: it finds its rules by it.
slow_gh() {
    mkdir -p "$BATS_TEST_TMPDIR/slow"
    mv "$STUB_BIN/gh" "$BATS_TEST_TMPDIR/slow/gh"
    printf '%s' "$1" > "$STUB_LOG/slow.glob"
    cat > "$STUB_BIN/gh" <<EOF
#!/bin/bash
glob="\$(cat "$STUB_LOG/slow.glob")"
# shellcheck disable=SC2053
if [[ "\$*" == \$glob ]]; then c=\$(cat "$STUB_LOG/clock"); printf '%s' "\$((c + $2))" > "$STUB_LOG/clock"; fi
exec "$BATS_TEST_TMPDIR/slow/gh" "\$@"
EOF
    chmod +x "$STUB_BIN/gh"
}

# wrap_stub <cmd>: puts a wrapper in front of the helpers stub. It copies every --body-file to
# $STUB_LOG/comment.<n> (the script removes its temp dir on exit) and answers the seq_first rules; every other call
# goes to the helpers stub.
wrap_stub() {
    local cmd="$1" real="$BATS_TEST_TMPDIR/real"
    mkdir -p "$real"
    mv "$STUB_BIN/$cmd" "$real/$cmd"
    {
        printf '#!/bin/bash\nreal=%q\n' "$real"
        cat <<'EOF'
name="${0##*/}"
args=("$@")
for ((i = 0; i < ${#args[@]}; i++)); do
    if [ "${args[i]}" = --body-file ]; then
        n=$(find "$STUB_LOG" -maxdepth 1 -name 'comment.*' | wc -l)
        cp "${args[i+1]}" "$STUB_LOG/comment.$((n + 1))"
    fi
done
dir="$STUB_LOG/$name.first"
if [ -d "$dir" ]; then
    for r in $(cd "$dir" && ls | sed -n 's/\.glob$//p' | sort -n); do
        glob="$(cat "$dir/$r.glob")"
        # shellcheck disable=SC2053
        [[ "$*" == $glob ]] || continue
        used=$(cat "$dir/$r.used" 2>/dev/null || echo 0)
        [ "$used" -lt "$(cat "$dir/$r.n")" ] || continue
        printf '%s' $((used + 1)) > "$dir/$r.used"
        printf '%s\n' "$*" >> "$STUB_LOG/$name.log"
        [ -e "$dir/$r.out" ] && cat "$dir/$r.out"
        exit "$(cat "$dir/$r.exit")"
    done
fi
exec "$real/$name" "$@"
EOF
    } > "$STUB_BIN/$cmd"
    chmod +x "$STUB_BIN/$cmd"
}

# seq_first <cmd> <n> <glob> <code> [text]: the first <n> calls matching <glob> print [text] and exit <code>; later
# calls fall through to the stub_when rules. Rules are checked in the order they were added.
seq_first() {
    local cmd="$1" n="$2" glob="$3" code="$4" dir k
    dir="$STUB_LOG/$cmd.first"
    mkdir -p "$dir"
    k=$(( $(find "$dir" -name '*.glob' | wc -l) + 1 ))
    printf '%s' "$glob" > "$dir/$k.glob"
    printf '%s' "$n" > "$dir/$k.n"
    printf '%s' "$code" > "$dir/$k.exit"
    [ $# -lt 5 ] || printf '%s\n' "$5" > "$dir/$k.out"
}

# pr_json [key=value ...]: the gate's PR JSON, a clean PR 12 by default; a value that parses as JSON is used as
# JSON (true, [...]), anything else as a string.
pr_json() {
    local j kv
    j="$(jq -nc --arg head "$HEAD_SHA" '{mergeable: "MERGEABLE", mergeStateStatus: "CLEAN", isDraft: false,
        reviewDecision: "", headRefOid: $head, baseRefName: "main",
        statusCheckRollup: [{__typename: "CheckRun", name: "tests", status: "COMPLETED", conclusion: "SUCCESS"}]}')"
    for kv in "$@"; do
        j="$(jq -c --arg k "${kv%%=*}" --arg v "${kv#*=}" '.[$k] = ($v | try fromjson catch $v)' <<<"$j")"
    done
    printf '%s' "$j"
}

# gate_rule [key=value ...]: the answer to the gate's PR read (pr_json).
gate_rule() { stub_when gh "pr view 12 -R $REPO --json mergeable,*" 0 "$(pr_json "$@")"; }

# The footy-knowledge board (project 4) in _shared/github-project-config.json, and another project.
BOARD=PVT_kwHOBLlqWs4Btl5s
OTHER=PVT_kwHOBLlqWs4OtherP

# board_json <project id>=<status> ...: the board_status GraphQL answer (raw JSON, read by the real jq), one project
# item per argument in that order; an empty status is an item with no Status set.
board_json() {
    local items="[]" kv
    for kv in "$@"; do
        items="$(jq -c --arg id "${kv%%=*}" --arg s "${kv#*=}" \
            '. + [{project: {id: $id}, fieldValueByName: (if $s == "" then null else {name: $s} end)}]' <<<"$items")"
    done
    jq -nc --argjson n "$items" '{data: {repository: {issue: {projectItems: {nodes: $n}}}}}'
}

# board_rule <project id>=<status> ...: the answer to every board_status read of issue 35.
board_rule() { stub_when gh "api graphql * number=35 *" 0 "$(board_json "$@")"; }

# The rules for a run where everything works: issue 35, PR 12 on 35-add-footy-deploy-skill (open, clean, head
# HEAD_SHA), staging run 101 of merge commit MERGE_SHA; production: main MAIN_SHA, latest release v0.1.0 at
# LATEST_SHA, staging run 201 of main, production run 301. A test adds its own rules before calling it.
happy_path_rules() {
    stub_when gh "pr list -R $REPO --state all --search head:35- *" 0 "$(printf '12\t35-add-footy-deploy-skill\tOPEN\t\tfalse')"
    gate_rule
    stub_when gh "api repos/$REPO/compare/main...$HEAD_SHA *" 0 0
    stub_when gh "issue view 35 -R $REPO --json state *" 0 OPEN
    board_rule "$BOARD=Ready for merge"
    stub_when gh "api repos/$REPO/actions/runners *staging*" 0 online
    stub_when gh "api repos/$REPO/actions/runners *production*" 0 online
    stub_when gh "pr view 12 -R $REPO --json mergeCommit *" 0 "$MERGE_SHA"
    stub_when gh "run list -R $REPO --workflow deploy-on-staging.yml --event push --commit $MERGE_SHA *" 0 101
    stub_when gh "run view 101 -R $REPO --json status,conclusion *" 0 "completed success"
    jobs_rule 101 $'1011\tsuccess'
    job_log_rule 1011 "deployed $MERGE_SHA (v0.1.0-16-gddddddd) to staging: https://footy-knowledge.tail19737d.ts.net"
    stub_when gh "project item-add 4 *" 0 PVTI_item1
    stub_when gh "api graphql * i=PVTI_item1 *" 0 Done
    stub_when gh "api repos/$REPO/commits/main *" 0 "$MAIN_SHA"
    stub_when gh "api repos/$REPO/releases/latest *" 0 v0.1.0
    stub_when gh "api repos/$REPO/commits/v0.1.0 *" 0 "$LATEST_SHA"
    # What gh prints for a missing ref (seen on the real API): the body, then its own line on stderr.
    stub_when gh "api repos/$REPO/git/ref/tags/*" 1 '{"message":"Not Found","status":"404"}gh: Not Found (HTTP 404)'
    stub_when gh "run list -R $REPO --workflow deploy-on-staging.yml --event push --commit $MAIN_SHA *" 0 201
    stub_when gh "run view 201 -R $REPO --json status,conclusion *" 0 "completed success"
    stub_when gh "api repos/$REPO/compare/v0.1.0...$MAIN_SHA *" 0 "  Merge pull request #12 from abekarovski/35-add-footy-deploy-skill: Add footy-deploy"
    stub_when gh "run list -R $REPO --workflow deploy-on-production.yml --event release --commit $MAIN_SHA *" 0 301
    stub_when gh "run view 301 -R $REPO --json status,conclusion *" 0 "completed success"
    jobs_rule 301 $'3011\tsuccess'
    job_log_rule 3011 "deployed $MAIN_SHA (v0.1.1) to production: https://footy-knowledge.com"
    stub_output curl 200
}

# jobs_rule <run id> <row> ...: the jobs of a run as the jobs API --jq prints them: "<job id>\t<conclusion>" per row.
jobs_rule() {
    local run="$1"; shift
    stub_when gh "api repos/$REPO/actions/runs/$run/jobs *" 0 "$(printf '%s\n' "$@")"
}

# job_log_rule <job id> <line> ...: the job's log as the logs API serves it: a timestamp before every line.
job_log_rule() {
    local job="$1"; shift
    stub_when gh "api repos/$REPO/actions/jobs/$job/logs" 0 "$(printf '2026-11-29T20:19:40.7570018Z %s\n' "$@")"
}

# merged_pr_rules: issue 35 is closed and its only PR, 12, is merged (a re-run after the merge).
merged_pr_rules() {
    stub_when gh "pr list -R $REPO --state all --search head:35- *" 0 \
        "$(printf '12\t35-add-footy-deploy-skill\tMERGED\t2026-11-28T10:00:00Z\tfalse')"
    stub_when gh "issue view 35 -R $REPO --json state *" 0 CLOSED
}

deploy() { run bash "$SCRIPT" "$@" </dev/null; }

merge_call="pr merge 12 -R $REPO --merge --match-head-commit $HEAD_SHA"

refute_merge() { refute_log_contains gh "pr merge"; }
refute_cleanup() { [ ! -e "$STUB_LOG/cleanup.log" ] || { cat "$STUB_LOG/cleanup.log" >&2; false; }; }

# No GitHub write: no merge, release, comment, issue or board change, rerun, dispatch or raw API write.
refute_writes() {
    local w
    for w in "pr merge" "release create" "issue comment" "issue close" "issue edit" "project item-add" \
        "project item-edit" "run rerun" "workflow run" "-X" "--method"; do
        refute_log_contains gh "$w"
    done
}

# assert_gate_fails <FAIL text>: check and staging both print the FAIL line, exit 1 and merge nothing.
assert_gate_fails() {
    happy_path_rules
    deploy check 35
    assert_failure 1
    assert_output_contains "FAIL    $1"
    refute_output_contains "READY"
    deploy staging 35
    assert_failure 1
    assert_output_contains "FAIL    $1"
    refute_merge
    refute_cleanup
}

# assert_deploy_failed <FAIL text>: a staging run that merged but did not deploy.
assert_deploy_failed() {
    assert_failure 1
    assert_output_contains "FAIL    $1"
    assert_output_contains "FAILED  "
    [ -e "$STUB_LOG/comment.1" ]
    grep -qF "the staging deploy failed" "$STUB_LOG/comment.1"
    refute_log_contains gh "issue close"
    refute_log_contains gh "run rerun"
    refute_log_contains gh "workflow run"
    refute_cleanup
}

# --- Gate: FAIL and exit 1 for check and staging ------------------------------------------------------------------

@test "gate: the PR read fails: FAIL at once, no retries, exit 1" {
    stub_when gh "pr view 12 -R $REPO --json mergeable,*" 1 "HTTP 502: Bad Gateway"
    happy_path_rules
    deploy check 35
    assert_failure 1
    assert_output_contains "FAIL    could not read PR #12"
    [ "$(stub_calls gh | grep -c "^pr view 12 -R $REPO --json mergeable,")" = 1 ]
    [ "$(stub_count sleep)" = 0 ]
    refute_output_contains "READY"
    deploy staging 35
    assert_failure 1
    refute_merge
}

@test "gate: the issue state read fails: FAIL, exit 1, no merge" {
    stub_when gh "issue view 35 -R $REPO --json state *" 1 "HTTP 502: Bad Gateway"
    happy_path_rules
    deploy check 35
    assert_failure 1
    assert_output_contains "FAIL    could not read the state of issue #35"
    refute_output_contains "READY"
    deploy staging 35
    assert_failure 1
    refute_merge
}

@test "gate: base not main" {
    gate_rule baseRefName=develop
    assert_gate_fails "base is develop, not main"
}

@test "gate: draft" {
    gate_rule isDraft=true
    assert_gate_fails "PR is a draft"
}

@test "gate: CONFLICTING (DIRTY is reported once, as the conflict)" {
    gate_rule mergeable=CONFLICTING mergeStateStatus=DIRTY
    assert_gate_fails "PR conflicts with main"
    refute_output_contains "merge state DIRTY"
}

@test "gate: merge state BLOCKED" {
    gate_rule mergeStateStatus=BLOCKED
    assert_gate_fails "merge state BLOCKED"
}

@test "gate: merge state UNSTABLE" {
    gate_rule mergeStateStatus=UNSTABLE
    assert_gate_fails "merge state UNSTABLE"
}

@test "gate: merge state DIRTY with MERGEABLE" {
    gate_rule mergeStateStatus=DIRTY
    assert_gate_fails "merge state DIRTY"
}

@test "gate: a check concluded FAILURE" {
    gate_rule 'statusCheckRollup=[{"__typename":"CheckRun","name":"tests","status":"COMPLETED","conclusion":"FAILURE"}]'
    assert_gate_fails "checks not green: FAILURE"
}

@test "gate: a check still IN_PROGRESS" {
    gate_rule 'statusCheckRollup=[{"__typename":"CheckRun","name":"tests","status":"IN_PROGRESS","conclusion":""}]'
    assert_gate_fails "checks not green: IN_PROGRESS"
}

@test "gate: a status context PENDING" {
    gate_rule 'statusCheckRollup=[{"__typename":"StatusContext","context":"ci","state":"PENDING"}]'
    assert_gate_fails "checks not green: PENDING"
}

@test "gate: changes requested" {
    gate_rule reviewDecision=CHANGES_REQUESTED
    assert_gate_fails "a review requests changes"
}

@test "gate: staging runner offline" {
    stub_when gh "api repos/$REPO/actions/runners *staging*" 0 offline
    assert_gate_fails "runner staging is offline"
}

@test "gate: staging runner missing" {
    stub_when gh "api repos/$REPO/actions/runners *staging*" 0 ""
    assert_gate_fails "runner staging is not registered"
}

@test "gate: a stale offline runner listed before the online one: ok" {
    stub_when gh "api repos/$REPO/actions/runners *staging*" 0 "$(printf 'offline\nonline')"
    happy_path_rules
    deploy check 35
    assert_success
    assert_output_contains "ok      runner staging online"
    assert_output_contains "READY   PR #12 can be merged"
}

@test "gate: two runners with the label, both offline: FAIL with the first status" {
    stub_when gh "api repos/$REPO/actions/runners *staging*" 0 "$(printf 'offline\noffline')"
    assert_gate_fails "runner staging is offline"
}

@test "gate: mergeable UNKNOWN on all 7 reads" {
    gate_rule mergeable=UNKNOWN mergeStateStatus=UNKNOWN
    happy_path_rules
    deploy check 35
    assert_failure 1
    assert_output_contains "FAIL    GitHub reports mergeable=UNKNOWN"
    [ "$(grep -c "UNKNOWN" <<<"$output")" = 1 ] || { printf '%s\n' "$output" >&2; false; }
    [ "$(stub_calls gh | grep -c "^pr view 12 -R $REPO --json mergeable,")" = 7 ]
    refute_merge
}

@test "gate: merge state UNKNOWN twice with MERGEABLE, then CLEAN: retried, merges without WARN" {
    seq_first gh 2 "pr view 12 -R $REPO --json mergeable,*" 0 "$(pr_json mergeStateStatus=UNKNOWN)"
    happy_path_rules
    deploy staging 35
    assert_success
    [ "$(stub_calls gh | grep -c "^pr view 12 -R $REPO --json mergeable,")" = 3 ]
    assert_output_contains "ok      merge state CLEAN"
    refute_output_contains "UNKNOWN"
    assert_log_contains gh "$merge_call"
}

@test "gate: merge state UNKNOWN on all 7 reads with MERGEABLE: WARN, not FAIL" {
    gate_rule mergeStateStatus=UNKNOWN
    happy_path_rules
    deploy check 35
    assert_success
    [ "$(stub_calls gh | grep -c "^pr view 12 -R $REPO --json mergeable,")" = 7 ]
    assert_output_contains "WARN    merge state still UNKNOWN after 7 reads"
    refute_output_contains "FAIL"
    assert_output_contains "READY   PR #12 can be merged"
}

@test "gate: mergeable UNKNOWN once, then MERGEABLE, merges" {
    seq_first gh 1 "pr view 12 -R $REPO --json mergeable,*" 0 "$(pr_json mergeable=UNKNOWN mergeStateStatus=UNKNOWN)"
    happy_path_rules
    deploy staging 35
    assert_success
    assert_log_contains gh "$merge_call"
}

# --- Gate: other outcomes -----------------------------------------------------------------------------------------

@test "BEHIND warns and merges" {
    gate_rule mergeStateStatus=BEHIND
    happy_path_rules
    deploy staging 35
    assert_success
    assert_output_contains "WARN    branch is behind main"
    [ "$(grep -c "behind main" <<<"$output")" = 1 ] || { printf '%s\n' "$output" >&2; false; }
    assert_log_contains gh "$merge_call"
}

# main is unprotected: GitHub never reports BEHIND, so the gate compares main with the PR head itself.
@test "behind main by 3 commits (merge state CLEAN): WARN and merges" {
    stub_when gh "api repos/$REPO/compare/main...$HEAD_SHA *" 0 3
    happy_path_rules
    deploy staging 35
    assert_success
    assert_output_contains "WARN    branch is behind main by 3 commit(s): the merge commit combines code that was not tested together"
    assert_log_contains gh "api repos/$REPO/compare/main...$HEAD_SHA --jq .behind_by"
    assert_log_contains gh "$merge_call"
}

@test "the behind-main compare fails: WARN, not FAIL, still READY" {
    stub_when gh "api repos/$REPO/compare/main...$HEAD_SHA *" 1 "HTTP 502: Bad Gateway"
    happy_path_rules
    deploy check 35
    assert_success
    assert_output_contains "WARN    could not check whether the branch is behind main"
    refute_output_contains "FAIL"
    assert_output_contains "READY   PR #12 can be merged"
}

@test "HAS_HOOKS merges" {
    gate_rule mergeStateStatus=HAS_HOOKS
    happy_path_rules
    deploy staging 35
    assert_success
    assert_output_contains "ok      merge state HAS_HOOKS"
    assert_log_contains gh "$merge_call"
}

@test "board In progress: exit 3 with DECIDE, no merge" {
    board_rule "$BOARD=In progress"
    happy_path_rules
    deploy check 35
    assert_failure 3
    assert_output_contains "DECIDE  board: In progress"
    deploy staging 35
    assert_failure 3
    assert_output_contains "DECIDE  board: In progress"
    refute_merge
}

@test "board In progress with --force: merges with a WARN" {
    board_rule "$BOARD=In progress"
    happy_path_rules
    deploy staging 35 --force
    assert_success
    assert_output_contains "WARN    board: In progress, merged anyway (--force)"
    assert_log_contains gh "$merge_call"
}

# The old projectItems rule answers what `.projectItems[0].status.name` would print (the other project): a
# board_status that reads the first project instead of project 4 fails these tests.
@test "board: the issue on two projects, board 4 second with Ready for merge: the gate passes" {
    stub_when gh "issue view 35 -R $REPO --json projectItems *" 0 "In progress"
    board_rule "$OTHER=In progress" "$BOARD=Ready for merge"
    happy_path_rules
    deploy check 35
    assert_success
    assert_output_contains "ok      board: Ready for merge"
    assert_output_contains "READY   PR #12 can be merged"
}

@test "board: ensure_done reads board 4, not the first project" {
    stub_when gh "issue view 35 -R $REPO --json projectItems *" 0 "Done"
    board_rule "$OTHER=Done" "$BOARD=Ready for merge"
    happy_path_rules
    deploy staging 35
    assert_success
    assert_output_contains "ok      board: Ready for merge"
    assert_output_contains "ok      board: Ready for merge -> Done"
    assert_log_contains gh "project item-edit --id PVTI_item1 --project-id $BOARD"
    assert_output_contains "DONE    "
}

@test "board: an issue only on another project is not on the board" {
    board_rule "$OTHER=Ready for merge"
    happy_path_rules
    deploy check 35
    assert_failure 3
    assert_output_contains "DECIDE  board: not on the board"
}

# The label fallback of _shared/issue-status-mapping.md: without the `project` scope footy-work-issue and
# footy-resume-issue set the label status:ready-for-merge instead of the board status.
@test "board: label status:ready-for-merge, not on the board: the gate passes and merges" {
    board_rule
    stub_when gh "issue view 35 -R $REPO --json labels *" 0 "$(printf 'enhancement\nstatus:ready-for-merge')"
    happy_path_rules
    deploy check 35
    assert_success
    assert_output_contains "ok      board: Ready for merge (label status:ready-for-merge)"
    assert_output_contains "READY   PR #12 can be merged"
    refute_output_contains "DECIDE"
    deploy staging 35
    assert_success
    assert_log_contains gh "$merge_call"
}

# Board 4 wins: a Status on its item decides, a leftover label does not override it.
@test "board: label status:ready-for-merge with board 4 In progress: DECIDE, exit 3, no merge" {
    board_rule "$BOARD=In progress"
    stub_when gh "issue view 35 -R $REPO --json labels *" 0 "status:ready-for-merge"
    happy_path_rules
    deploy check 35
    assert_failure 3
    assert_output_contains "DECIDE  board: In progress"
    refute_output_contains "ok      board: Ready for merge"
    deploy staging 35
    assert_failure 3
    refute_merge
    refute_log_contains gh "--json labels"
}

@test "board: label status:ready-for-merge with board 4 On hold: DECIDE, exit 3, no merge" {
    board_rule "$BOARD=On hold"
    stub_when gh "issue view 35 -R $REPO --json labels *" 0 "status:ready-for-merge"
    happy_path_rules
    deploy staging 35
    assert_failure 3
    assert_output_contains "DECIDE  board: On hold"
    refute_output_contains "ok      board: Ready for merge"
    refute_merge
}

@test "board: label status:ready-for-merge with the board 4 item without a Status: the gate passes" {
    board_rule "$BOARD="
    stub_when gh "issue view 35 -R $REPO --json labels *" 0 "status:ready-for-merge"
    happy_path_rules
    deploy check 35
    assert_success
    assert_output_contains "ok      board: Ready for merge (label status:ready-for-merge)"
    assert_output_contains "READY   PR #12 can be merged"
}

@test "board: another status label does not pass the gate" {
    board_rule
    stub_when gh "issue view 35 -R $REPO --json labels *" 0 "status:on-hold"
    happy_path_rules
    deploy check 35
    assert_failure 3
    assert_output_contains "DECIDE  board: not on the board"
}

@test "board: the GraphQL read fails: FAIL, exit 1, not DECIDE, no merge (also with --force)" {
    stub_when gh "api graphql * number=35 *" 1 "HTTP 502: Bad Gateway"
    happy_path_rules
    deploy check 35
    assert_failure 1
    assert_output_contains "FAIL    could not read the board status of issue #35"
    refute_output_contains "DECIDE"
    refute_output_contains "READY"
    deploy staging 35
    assert_failure 1
    assert_output_contains "FAIL    could not read the board status of issue #35"
    refute_output_contains "DECIDE"
    deploy staging 35 --force
    assert_failure 1
    assert_output_contains "FAIL    could not read the board status of issue #35"
    refute_merge
    refute_cleanup
}

@test "board: the label read fails for an issue not on the board: FAIL, exit 1, no merge" {
    board_rule
    stub_when gh "issue view 35 -R $REPO --json labels *" 1 "HTTP 502: Bad Gateway"
    happy_path_rules
    deploy staging 35
    assert_failure 1
    assert_output_contains "FAIL    could not read the labels of issue #35"
    refute_output_contains "DECIDE"
    refute_merge
}

@test "a FAIL together with a board that is not ready exits 1" {
    board_rule "$BOARD=In progress"
    gate_rule isDraft=true
    happy_path_rules
    deploy staging 35
    assert_failure 1
    assert_output_contains "FAIL    PR is a draft"
    assert_output_contains "DECIDE  board: In progress"
    refute_merge
}

@test "two open PRs: exit 3" {
    stub_when gh "pr list -R $REPO --state all --search head:35- *" 0 \
        "$(printf '12\t35-add-footy-deploy-skill\tOPEN\t\tfalse\n13\t35-second-try\tOPEN\t\tfalse')"
    happy_path_rules
    deploy staging 35
    assert_failure 3
    assert_output_contains "issue #35 has 2 open PRs"
    refute_merge
}

@test "no PR: exit 1" {
    stub_when gh "pr list -R $REPO --state all --search head:35- *" 0 ""
    happy_path_rules
    deploy check 35
    assert_failure 1
    assert_output_contains "FAIL    issue #35 has no open or merged PR"
    deploy staging 35
    assert_failure 1
    refute_merge
}

@test "--pr whose branch is not 35-*: exit 1" {
    stub_when gh "pr view 32 -R $REPO --json number,headRefName,state,mergedAt,isCrossRepository *" 0 \
        "$(printf '32\t25-single-game-mode\tMERGED\t2026-11-20T10:00:00Z\tfalse')"
    stub_when gh "pr view 14 -R $REPO --json number,headRefName,state,mergedAt,isCrossRepository *" 0 \
        "$(printf '14\t350-other-issue\tOPEN\t\tfalse')"
    happy_path_rules
    deploy check 35 --pr 32
    assert_failure 1
    assert_output_contains "FAIL    PR #32 is on branch 25-single-game-mode, not 35-*: not a PR of issue #35"
    deploy staging 35 --pr 32
    assert_failure 1
    assert_output_contains "FAIL    PR #32 is on branch 25-single-game-mode, not 35-*"
    deploy staging 35 --pr 14
    assert_failure 1
    assert_output_contains "FAIL    PR #14 is on branch 350-other-issue, not 35-*"
    refute_merge
    refute_log_contains gh "issue close"
    refute_log_contains gh "issue comment"
    refute_cleanup
}

# --- Fork PRs: never a candidate (the repository is public) -------------------------------------------------------

@test "fork: a lone open fork PR on 35-*: no PR, exit 1, no merge" {
    stub_when gh "pr list -R $REPO --state all --search head:35- *" 0 "$(printf '12\t35-x\tOPEN\t\ttrue')"
    happy_path_rules
    deploy check 35
    assert_failure 1
    assert_output_contains "WARN    PR #12 35-x (OPEN) is from a fork: never a candidate"
    assert_output_contains "FAIL    issue #35 has no open or merged PR"
    deploy staging 35
    assert_failure 1
    assert_output_contains "FAIL    issue #35 has no open or merged PR"
    refute_writes
    refute_cleanup
}

@test "fork: an open fork PR next to the real one: the real one is merged, no exit 3" {
    stub_when gh "pr list -R $REPO --state all --search head:35- *" 0 \
        "$(printf '13\t35-fork\tOPEN\t\ttrue\n12\t35-add-footy-deploy-skill\tOPEN\t\tfalse')"
    happy_path_rules
    deploy staging 35
    assert_success
    refute_output_contains "open PRs"
    refute_output_contains "13"$'\t'"35-fork"
    assert_log_contains gh "$merge_call"
    [ "$(stub_calls gh | grep -c '^pr merge')" = 1 ]
}

@test "fork: --pr of a fork PR: FAIL, exit 1, no merge" {
    stub_when gh "pr view 13 -R $REPO --json number,headRefName,state,mergedAt,isCrossRepository *" 0 \
        "$(printf '13\t35-fork\tOPEN\t\ttrue')"
    stub_when gh "pr view 13 -R $REPO --json mergeable,*" 0 "$(pr_json)"
    happy_path_rules
    deploy check 35 --pr 13
    assert_failure 1
    assert_output_contains "FAIL    PR #13 is from a fork"
    refute_output_contains "READY"
    deploy staging 35 --pr 13
    assert_failure 1
    assert_output_contains "FAIL    PR #13 is from a fork"
    refute_writes
    refute_cleanup
}

@test "--pr of a PR that cannot be read: FAIL, exit 1" {
    stub_when gh "pr view 99 -R $REPO --json number,headRefName,state,mergedAt,isCrossRepository *" 1 \
        "GraphQL: Could not resolve to a PullRequest with the number of 99. (repository.pullRequest)"
    happy_path_rules
    deploy staging 35 --pr 99
    assert_failure 1
    assert_output_contains "FAIL    could not read PR #99"
    refute_output_contains "from a fork"
    refute_merge
}

@test "the PR list of the issue cannot be read: FAIL, exit 1" {
    stub_when gh "pr list -R $REPO --state all --search head:35- *" 1 "HTTP 502: Bad Gateway"
    happy_path_rules
    deploy check 35
    assert_failure 1
    assert_output_contains "FAIL    could not list the PRs of issue #35"
    deploy staging 35
    assert_failure 1
    refute_merge
}

@test "check --pr of a CLOSED PR: exit 1" {
    stub_when gh "pr view 13 -R $REPO --json number,headRefName,state,mergedAt,isCrossRepository *" 0 "$(printf '13\t35-old-try\tCLOSED\t\tfalse')"
    happy_path_rules
    deploy check 35 --pr 13
    assert_failure 1
    assert_output_contains "FAIL    PR #13 is CLOSED"
    refute_output_contains "nothing to merge"
    deploy staging 35 --pr 13
    assert_failure 1
    assert_output_contains "FAIL    PR #13 is CLOSED"
}

@test "check of a merged PR: exit 0, nothing to merge" {
    merged_pr_rules
    happy_path_rules
    deploy check 35
    assert_success
    assert_output_contains "PR #12 is MERGED: staging follows its deploy run, nothing to merge"
    refute_writes
}

# Open issue 35, no open PR, PR 12 merged at 2026-11-28T10:00:00Z. The timeline rule answers what the --jq of the
# reopened events prints: their created_at, one per line.
open_merged_rules() {
    stub_when gh "pr list -R $REPO --state all --search head:35- *" 0 \
        "$(printf '12\t35-add-footy-deploy-skill\tMERGED\t2026-11-28T10:00:00Z\tfalse')"
}
reopened_rule() { stub_when gh "api repos/$REPO/issues/35/timeline *" 0 "$(printf '%s\n' "$@")"; }

# Reopened after the merge (follow-up work): the old merge is not followed without --pr.
@test "an open issue reopened after its merged PR: DECIDE, exit 3, nothing followed" {
    open_merged_rules
    reopened_rule 2026-11-27T09:00:00Z 2026-11-28T12:00:00Z
    happy_path_rules
    deploy check 35
    assert_failure 3
    assert_output_contains "DECIDE  issue #35 is open and has no open PR; its last merged PR #12 was merged at 2026-11-28T10:00:00Z, before the issue was reopened at 2026-11-28T12:00:00Z. Pass --pr 12 to follow that deploy."
    assert_log_contains gh "api repos/$REPO/issues/35/timeline --paginate"
    deploy staging 35
    assert_failure 3
    assert_output_contains "DECIDE  issue #35 is open and has no open PR"
    refute_log_contains gh "run list"
    refute_writes
    refute_cleanup
}

# Never reopened (a re-run after PENDING, or after a failed close): the merged PR is this work, followed and closed.
@test "an open issue never reopened, its PR merged: followed, closed, Done, cleanup" {
    open_merged_rules
    happy_path_rules
    deploy staging 35
    assert_success
    refute_output_contains "DECIDE"
    assert_output_contains "PR #12 is already merged: following its deploy"
    assert_log_contains gh "issue close 35 -R $REPO --reason completed"
    assert_log_contains gh "project item-edit --id PVTI_item1"
    refute_output_contains "stays open"
    grep -qF "PR #12 was already merged; deployed to staging: " "$STUB_LOG/comment.1"
    assert_output_contains "DONE    "
    [ "$(cat "$STUB_LOG/cleanup.log")" = 35 ]
}

@test "an open issue reopened before its PR was merged: followed and closed" {
    open_merged_rules
    reopened_rule 2026-11-27T09:00:00Z
    happy_path_rules
    deploy staging 35
    assert_success
    refute_output_contains "DECIDE"
    assert_log_contains gh "issue close 35 -R $REPO --reason completed"
    [ "$(cat "$STUB_LOG/cleanup.log")" = 35 ]
}

@test "--pr of a PR merged before the issue's reopen: deploy followed, the issue stays open, no cleanup" {
    stub_when gh "pr view 12 -R $REPO --json number,headRefName,state,mergedAt,isCrossRepository *" 0 \
        "$(printf '12\t35-add-footy-deploy-skill\tMERGED\t2026-11-28T10:00:00Z\tfalse')"
    reopened_rule 2026-11-28T12:00:00Z
    stub_when gh "issue view 35 -R $REPO --json labels *" 0 "status:in-progress"
    happy_path_rules
    deploy staging 35 --pr 12
    assert_success
    refute_output_contains "DECIDE"
    assert_output_contains "PR #12 is already merged: following its deploy"
    assert_output_contains "WARN    issue #35 stays open: this run merged nothing (it followed PR #12's deploy)"
    refute_log_contains gh "issue close"
    refute_log_contains gh "project item"
    refute_log_contains gh "issue edit"
    refute_log_contains gh "label create"
    grep -qF "PR #12 was already merged; deployed to staging: " "$STUB_LOG/comment.1"
    assert_output_contains "DONE    "
    assert_output_contains "WARN    cleanup skipped: issue #35 stays open"
    refute_cleanup
    refute_merge
}

@test "the timeline read fails on the merged-PR fallback: FAIL, exit 1" {
    open_merged_rules
    stub_when gh "api repos/$REPO/issues/35/timeline *" 1 "HTTP 502: Bad Gateway"
    happy_path_rules
    deploy staging 35
    assert_failure 1
    assert_output_contains "FAIL    could not read the timeline of issue #35"
    refute_log_contains gh "run list"
}

@test "the issue state read fails on the merged-PR fallback: FAIL, exit 1" {
    stub_when gh "pr list -R $REPO --state all --search head:35- *" 0 \
        "$(printf '12\t35-add-footy-deploy-skill\tMERGED\t2026-11-28T10:00:00Z\tfalse')"
    stub_when gh "issue view 35 -R $REPO --json state *" 1 "HTTP 502: Bad Gateway"
    happy_path_rules
    deploy staging 35
    assert_failure 1
    assert_output_contains "FAIL    could not read the state of issue #35"
    refute_log_contains gh "run list"
}

@test "check of a ready PR: READY, exit 0" {
    happy_path_rules
    deploy check 35
    assert_success
    assert_output_contains "READY   PR #12 can be merged"
    assert_output_contains "ok      not behind main"
    refute_output_contains "WARN"
    refute_writes
}

# --- Merge and staging --------------------------------------------------------------------------------------------

@test "the merge is a merge commit at the checked head, nothing else" {
    happy_path_rules
    deploy staging 35
    assert_success
    [ "$(stub_calls gh | grep -c '^pr merge')" = 1 ]
    stub_calls gh | grep -qxF "$merge_call"
    refute_log_contains gh "--squash"
    refute_log_contains gh "--rebase"
    refute_log_contains gh "--admin"
    refute_log_contains gh "--auto"
}

@test "an already merged PR is not merged again: its run is followed" {
    merged_pr_rules
    happy_path_rules
    deploy staging 35
    assert_success
    assert_output_contains "PR #12 is already merged: following its deploy"
    refute_merge
    assert_log_contains gh "run view 101 -R $REPO --json status,conclusion"
    assert_output_contains "DONE    "
    grep -qF "PR #12 was already merged; deployed to staging: " "$STUB_LOG/comment.1"
    ! grep -qF "Merged PR" "$STUB_LOG/comment.1"
}

@test "an already merged PR whose deploy fails: the failure comment does not claim the merge" {
    merged_pr_rules
    stub_when gh "run view 101 -R $REPO --json status,conclusion *" 0 "completed failure"
    happy_path_rules
    deploy staging 35
    assert_deploy_failed "the staging deploy run ended failure: $RUNS/101"
    grep -qF "PR #12 was already merged; the staging deploy failed: " "$STUB_LOG/comment.1"
    ! grep -qF "Merged PR" "$STUB_LOG/comment.1"
}

@test "the merge-commit read fails once, then answers: deployed as usual" {
    seq_first gh 1 "pr view 12 -R $REPO --json mergeCommit *" 1 "HTTP 502: Bad Gateway"
    happy_path_rules
    deploy staging 35
    assert_success
    assert_output_contains "commit  $MERGE_SHA"
    assert_output_contains "DONE    deployed ${MERGE_SHA:0:7} to staging"
}

@test "the merge-commit read fails every time: FAILED, comment, exit 1" {
    stub_when gh "pr view 12 -R $REPO --json mergeCommit *" 1 "HTTP 502: Bad Gateway"
    happy_path_rules
    deploy staging 35
    assert_failure 1
    assert_log_contains gh "$merge_call"
    assert_output_contains "FAILED  PR #12 is merged but its merge commit could not be read: follow the staging deploy by hand (https://github.com/$REPO/actions/workflows/deploy-on-staging.yml)"
    [ "$(stub_calls gh | grep -c "^pr view 12 -R $REPO --json mergeCommit")" = 6 ]
    grep -qF "its merge commit could not be read" "$STUB_LOG/comment.1"
    grep -qF "Merged PR #12" "$STUB_LOG/comment.1"
    refute_log_contains gh "issue close"
    refute_log_contains gh "run list"
    refute_cleanup
}

@test "the merge-commit read fails every time and so does the comment: WARN, FAILED, exit 1" {
    stub_when gh "pr view 12 -R $REPO --json mergeCommit *" 1 "HTTP 502: Bad Gateway"
    stub_when gh "issue comment 35 *" 4 "HTTP 502: Bad Gateway"
    happy_path_rules
    deploy staging 35
    assert_failure 1
    assert_output_contains "WARN    could not comment on issue #35"
    assert_output_contains "FAILED  PR #12 is merged but its merge commit could not be read"
}

@test "a refused merge: FAIL, nothing merged, exit 1, no comment, no deploy followed" {
    stub_when gh "pr merge 12 *" 1 "GraphQL: Head branch was modified. Review and try the merge again."
    happy_path_rules
    deploy staging 35
    assert_failure 1
    assert_output_contains "FAIL    merge of PR #12 refused (head moved or GitHub refused): nothing was merged"
    refute_output_contains "FAILED"
    refute_output_contains "ok      merged PR"
    refute_log_contains gh "issue comment"
    refute_log_contains gh "issue close"
    refute_log_contains gh "--json mergeCommit"
    refute_log_contains gh "run list"
    refute_cleanup
}

@test "no wait before the board move: nothing on board 4 moves a closed issue to Done" {
    happy_path_rules
    deploy staging 35
    assert_success
    [ "$(stub_count sleep)" = 0 ] || { stub_calls sleep >&2; false; }
    [ "$(stub_calls gh | grep -c 'number=35')" = 2 ]
    assert_log_contains gh "project item-edit --id PVTI_item1"
}

@test "success: DONE, result comment, issue closed, board set to Done, cleanup" {
    happy_path_rules
    deploy staging 35
    assert_success
    assert_output_contains "DONE    deployed ${MERGE_SHA:0:7} to staging"
    grep -qF "$RUNS/101" "$STUB_LOG/comment.1"
    grep -qF "/up 200" "$STUB_LOG/comment.1"
    grep -qF "Merged PR #12" "$STUB_LOG/comment.1"
    assert_log_contains gh "issue comment 35 -R $REPO --body-file"
    assert_log_contains gh "issue close 35 -R $REPO --reason completed"
    assert_log_contains gh "project item-add 4 --owner abekarovski --url https://github.com/$REPO/issues/35 --format json"
    assert_log_contains gh "project item-edit --id PVTI_item1 --project-id PVT_kwHOBLlqWs4Btl5s --field-id PVTSSF_lAHOBLlqWs4Btl5szhruqUk --single-select-option-id 8b883f89"
    assert_log_contains gh "-f i=PVTI_item1 --jq .data.node.fieldValueByName.name"
    assert_output_contains "ok      board: Ready for merge -> Done"
    assert_log_contains curl "$STAGING_UP"
    [ "$(cat "$STUB_LOG/cleanup.log")" = 35 ]
    assert_output_contains "cleanup stub 35"
}

@test "success with the issue already closed: no issue close" {
    stub_when gh "issue view 35 -R $REPO --json state *" 0 CLOSED
    happy_path_rules
    deploy staging 35
    assert_success
    assert_output_contains "WARN    issue #35 is CLOSED"
    refute_log_contains gh "issue close"
    assert_output_contains "DONE    "
}

@test "success with the board already moved to Done: no item-edit" {
    seq_first gh 1 "api graphql * number=35 *" 0 "$(board_json "$BOARD=Ready for merge")"
    board_rule "$BOARD=Done"
    happy_path_rules
    deploy staging 35
    assert_success
    assert_output_contains "ok      board: Done"
    refute_log_contains gh "project item-edit"
    refute_log_contains gh "project item-add"
}

@test "a failing cleanup warns and keeps exit 0" {
    printf '1' > "$STUB_LOG/cleanup.exit"
    happy_path_rules
    deploy staging 35
    assert_success
    assert_output_contains "DONE    "
    assert_output_contains "WARN    cleanup: "
    [ "$(cat "$STUB_LOG/cleanup.log")" = 35 ]
}

# --- After a verified deploy the skills on this machine are synced ------------------------------------------------

@test "staging success: the skills are synced with the merge commit, after the cleanup" {
    happy_path_rules
    deploy staging 35
    assert_success
    [ "$(cat "$STUB_LOG/sync.log")" = "[$MERGE_SHA]" ]
    [ "$(grep -nF "cleanup stub 35" <<<"$output" | cut -d: -f1)" -lt "$(grep -nF "sync stub" <<<"$output" | cut -d: -f1)" ]
}

@test "staging success: a failing skill sync warns and keeps exit 0" {
    printf '1' > "$STUB_LOG/sync.exit"
    happy_path_rules
    deploy staging 35
    assert_success
    assert_output_contains "DONE    "
    assert_output_contains "WARN    skills: sync-skills.sh exited 1; the deploy itself succeeded"
}

@test "staging failure: the skills are not synced" {
    stub_when gh "run view 101 -R $REPO --json status,conclusion *" 0 "completed failure"
    happy_path_rules
    deploy staging 35
    assert_failure 1
    [ ! -e "$STUB_LOG/sync.log" ]
}

@test "production success: the skills are synced without a sha" {
    happy_path_rules
    deploy production --issue 35
    assert_success
    [ "$(cat "$STUB_LOG/sync.log")" = "[]" ]
}

@test "production success: a failing skill sync warns and keeps exit 0" {
    printf '1' > "$STUB_LOG/sync.exit"
    happy_path_rules
    deploy production
    assert_success
    assert_output_contains "WARN    skills: sync-skills.sh exited 1; the deploy itself succeeded"
}

@test "production failure: the skills are not synced" {
    stub_when gh "run view 301 -R $REPO --json status,conclusion *" 0 "completed failure"
    happy_path_rules
    deploy production
    assert_failure 1
    [ ! -e "$STUB_LOG/sync.log" ]
}

@test "production: main already released and succeeded: the skills are synced; not with --dry-run" {
    stub_when gh "api repos/$REPO/commits/v0.1.0 *" 0 "$MAIN_SHA"
    happy_path_rules
    deploy production --dry-run
    assert_success
    [ ! -e "$STUB_LOG/sync.log" ]
    deploy production
    assert_success
    assert_output_contains "NOTHING main is already released as v0.1.0"
    [ "$(cat "$STUB_LOG/sync.log")" = "[]" ]
}

@test "production --dry-run: the skills are not synced" {
    happy_path_rules
    deploy production --dry-run
    assert_success
    [ ! -e "$STUB_LOG/sync.log" ]
}

# --- The cleanup never removes the worktree the caller works in --------------------------------------------------

# assert_cleanup_skipped <dir>: staging run from <dir> deploys, skips the cleanup with the WARN line, exits 0.
assert_cleanup_skipped() {
    mkdir -p "$1"
    cd "$1"
    happy_path_rules
    deploy staging 35
    assert_success
    assert_output_contains "DONE    deployed ${MERGE_SHA:0:7} to staging"
    assert_output_contains "WARN    cleanup skipped: the current directory $1 is inside the issue's worktree; run cleanup-issue.sh 35 from elsewhere"
    refute_cleanup
}

@test "cleanup: skipped when the current directory is the issue's worktree" {
    assert_cleanup_skipped "$WORKTREES/35-x"
}

@test "cleanup: skipped when the current directory is below the issue's worktree" {
    assert_cleanup_skipped "$WORKTREES/35-x/src/app"
}

@test "cleanup: skipped when the current directory is the issue's qa worktree" {
    assert_cleanup_skipped "$WORKTREES/qa-35"
}

@test "cleanup: runs from another issue's worktree (350-*) and from the repository" {
    mkdir -p "$WORKTREES/350-other"
    cd "$WORKTREES/350-other"
    happy_path_rules
    deploy staging 35
    assert_success
    refute_output_contains "cleanup skipped"
    [ "$(cat "$STUB_LOG/cleanup.log")" = 35 ]
    cd "$BATS_TEST_TMPDIR/t"
    deploy staging 35
    assert_success
    refute_output_contains "cleanup skipped"
    [ "$(grep -c . "$STUB_LOG/cleanup.log")" = 2 ]
}

# --- The cleanup never deletes a worktree branch with commits that are not in its merged PR ------------------------
#
# cleanup-issue.sh removes the worktrees <issue>-* and qa-<issue> under the worktrees dir and deletes their branches:
# with -D when the branch has a merged PR (its commits may be lost), else with -d (git refuses an unmerged branch).

BRANCH=35-add-footy-deploy-skill

# commit_in <repo> <message>: an empty commit on the checked-out branch; prints its sha.
commit_in() { git -C "$1" commit -q --allow-empty -m "$2" && git -C "$1" rev-parse HEAD; }

# issue_worktree <name> <branch> <extra commits>: in the repository of the script copy ($BATS_TEST_TMPDIR/t, main
# with one commit), the worktree $WORKTREES/<name> on a new branch <branch> with one commit, the PR head
# (PR_HEAD_SHA), plus <extra commits> commits that were never pushed.
issue_worktree() {
    local t="$BATS_TEST_TMPDIR/t" wt="$WORKTREES/$1" i
    git -C "$t" rev-parse -q --verify HEAD >/dev/null || commit_in "$t" base >/dev/null
    git -C "$t" worktree add -q -b "$2" "$wt" main
    PR_HEAD_SHA="$(commit_in "$wt" "pr head")"
    for ((i = 1; i <= $3; i++)); do commit_in "$wt" "local $i" >/dev/null; done
}

# merged_rule <branch> <number> <head>: the merged PRs of <branch> as the --jq prints them.
merged_rule() { stub_when gh "pr list -R $REPO --head $1 --state merged *" 0 "$(printf '%s\t%s' "$2" "$3")"; }

@test "cleanup: the issue worktree's branch is at its merged PR's head: cleanup runs" {
    issue_worktree "$BRANCH" "$BRANCH" 0
    merged_rule "$BRANCH" 12 "$PR_HEAD_SHA"
    happy_path_rules
    deploy staging 35
    assert_success
    assert_log_contains gh "pr list -R $REPO --head $BRANCH --state merged --json number,headRefOid"
    refute_output_contains "cleanup skipped"
    [ "$(cat "$STUB_LOG/cleanup.log")" = 35 ]
}

@test "cleanup: the issue worktree's branch has 2 commits not in its merged PR: skipped with a WARN, exit 0" {
    issue_worktree "$BRANCH" "$BRANCH" 2
    merged_rule "$BRANCH" 12 "$PR_HEAD_SHA"
    happy_path_rules
    deploy staging 35
    assert_success
    assert_output_contains "DONE    deployed ${MERGE_SHA:0:7} to staging"
    assert_output_contains "WARN    cleanup skipped: local branch $BRANCH has 2 commit(s) not in PR #12; push or drop them, then run cleanup-issue.sh 35"
    refute_cleanup
}

@test "cleanup: the qa worktree's branch has a commit not in its merged PR: skipped, the WARN names that branch" {
    issue_worktree "$BRANCH" "$BRANCH" 0
    merged_rule "$BRANCH" 12 "$PR_HEAD_SHA"
    issue_worktree qa-35 qa-35-branch 1
    merged_rule qa-35-branch 14 "$PR_HEAD_SHA"
    happy_path_rules
    deploy staging 35
    assert_success
    assert_output_contains "WARN    cleanup skipped: local branch qa-35-branch has 1 commit(s) not in PR #14; push or drop them, then run cleanup-issue.sh 35"
    refute_cleanup
}

@test "cleanup: a commit in either of two merged PRs of the branch counts as in a PR" {
    local first
    issue_worktree "$BRANCH" "$BRANCH" 1
    first="$PR_HEAD_SHA"
    stub_when gh "pr list -R $REPO --head $BRANCH --state merged *" 0 \
        "$(printf '12\t%s\n13\t%s' "$first" "$(git -C "$WORKTREES/$BRANCH" rev-parse HEAD)")"
    happy_path_rules
    deploy staging 35
    assert_success
    refute_output_contains "cleanup skipped"
    [ "$(cat "$STUB_LOG/cleanup.log")" = 35 ]
}

@test "cleanup: a worktree branch without a merged PR is not checked (cleanup-issue.sh deletes it only with -d)" {
    issue_worktree "$BRANCH" "$BRANCH" 3
    happy_path_rules
    deploy staging 35
    assert_success
    refute_output_contains "cleanup skipped"
    [ "$(cat "$STUB_LOG/cleanup.log")" = 35 ]
}

@test "cleanup: another issue's worktree (350-*) with commits not in its PR is not checked" {
    issue_worktree 350-other 350-other 2
    merged_rule 350-other 40 "$PR_HEAD_SHA"
    happy_path_rules
    deploy staging 35
    assert_success
    refute_log_contains gh "--head 350-other"
    refute_output_contains "cleanup skipped"
    [ "$(cat "$STUB_LOG/cleanup.log")" = 35 ]
}

@test "cleanup: a local branch of the issue without a worktree is not checked (cleanup-issue.sh never touches it)" {
    local t="$BATS_TEST_TMPDIR/t"
    commit_in "$t" base >/dev/null
    git -C "$t" branch "$BRANCH"
    happy_path_rules
    deploy staging 35
    assert_success
    refute_log_contains gh "--state merged"
    [ "$(cat "$STUB_LOG/cleanup.log")" = 35 ]
}

@test "cleanup: the merged PRs of the worktree branch can't be read: skipped with a WARN" {
    issue_worktree "$BRANCH" "$BRANCH" 0
    stub_when gh "pr list -R $REPO --head $BRANCH --state merged *" 1 "HTTP 502: Bad Gateway"
    happy_path_rules
    deploy staging 35
    assert_success
    assert_output_contains "WARN    cleanup skipped: could not read the merged PRs of local branch $BRANCH to check it for commits not in them; run cleanup-issue.sh 35 when it is checked"
    refute_cleanup
}

@test "cleanup: the merged PR's head is not in the local repository and pull/<n>/head can't be fetched: skipped" {
    issue_worktree "$BRANCH" "$BRANCH" 0
    merged_rule "$BRANCH" 12 "$HEAD_SHA"
    happy_path_rules
    deploy staging 35
    assert_success
    assert_output_contains "WARN    cleanup skipped: the head of PR #12 (${HEAD_SHA:0:7}) is not in the local repository, even after fetching pull/12/head; check local branch $BRANCH for commits not in the PR, then run cleanup-issue.sh 35"
    refute_cleanup
}

@test "cleanup: the merged PR's head only on origin: fetched from pull/<n>/head, the branch is behind it: cleanup runs" {
    local t="$BATS_TEST_TMPDIR/t" origin="$BATS_TEST_TMPDIR/origin.git" other="$BATS_TEST_TMPDIR/other" pushed
    issue_worktree "$BRANCH" "$BRANCH" 0
    git init -q --bare "$origin"
    git -C "$t" remote add origin "$origin"
    git -C "$t" push -q origin "$BRANCH"
    git clone -q -b "$BRANCH" "$origin" "$other"
    pushed="$(commit_in "$other" "pushed from elsewhere")"
    # Only GitHub's PR ref has it (the branch on origin was deleted or moved).
    git -C "$other" push -q origin "$pushed:refs/pull/12/head"
    ! git -C "$t" cat-file -e "$pushed^{commit}" 2>/dev/null
    merged_rule "$BRANCH" 12 "$pushed"
    happy_path_rules
    deploy staging 35
    assert_success
    refute_output_contains "cleanup skipped"
    [ "$(cat "$STUB_LOG/cleanup.log")" = 35 ]
    git -C "$t" cat-file -e "$pushed^{commit}"
    [ "$(git -C "$t" rev-parse "refs/heads/$BRANCH")" = "$PR_HEAD_SHA" ]
}

# --- After a verified deploy, a failing close, board move or comment only warns ----------------------------------

@test "staging success: the result comment fails: WARN, DONE, cleanup, exit 0" {
    stub_when gh "issue comment 35 *" 1 "HTTP 502: Bad Gateway"
    happy_path_rules
    deploy staging 35
    assert_success
    assert_output_contains "WARN    could not comment on issue #35"
    assert_output_contains "DONE    deployed ${MERGE_SHA:0:7} to staging"
    [ "$(cat "$STUB_LOG/cleanup.log")" = 35 ]
}

# assert_label_fallback: the board move failed and the label fallback of _shared/issue-status-mapping.md set
# status:done instead; the deploy counts.
assert_label_fallback() {
    assert_success
    assert_output_contains "WARN    board move failed; used the label fallback status:done"
    refute_output_contains "could not close issue #35"
    refute_output_contains "-> Done"
    assert_log_contains gh "label create status:done -R $REPO --force"
    assert_log_contains gh "issue edit 35 -R $REPO --add-label status:done"
    assert_output_contains "DONE    deployed ${MERGE_SHA:0:7} to staging"
    [ "$(cat "$STUB_LOG/cleanup.log")" = 35 ]
}

@test "staging success: item-edit fails: label fallback status:done, DONE, exit 0" {
    stub_when gh "project item-edit *" 1 "HTTP 502: Bad Gateway"
    happy_path_rules
    deploy staging 35
    assert_label_fallback
    refute_log_contains gh "--remove-label"
    assert_log_contains gh "issue comment 35 -R $REPO --body-file"
}

@test "staging success: item-add fails with status:ready-for-merge present: the fallback swaps the labels" {
    stub_when gh "project item-add *" 1 "your token has not been granted the required scopes"
    stub_when gh "issue view 35 -R $REPO --json labels *" 0 "$(printf 'enhancement\nstatus:ready-for-merge')"
    happy_path_rules
    deploy staging 35
    assert_label_fallback
    assert_log_contains gh "issue edit 35 -R $REPO --add-label status:done --remove-label status:ready-for-merge"
    refute_log_contains gh "project item-edit"
}

@test "staging success: the board item reads In progress after the move to Done: label fallback, DONE, exit 0" {
    stub_when gh "api graphql * i=PVTI_item1 *" 0 "In progress"
    happy_path_rules
    deploy staging 35
    assert_log_contains gh "project item-edit --id PVTI_item1"
    assert_output_contains "WARN    board: the item reads In progress after the move to Done"
    assert_label_fallback
}

@test "staging success: the board read-back fails: label fallback, DONE, exit 0" {
    stub_when gh "api graphql * i=PVTI_item1 *" 1 "HTTP 502: Bad Gateway"
    happy_path_rules
    deploy staging 35
    assert_label_fallback
}

@test "staging success: the board move and the label fallback fail: WARN, DONE, exit 0" {
    stub_when gh "project item-edit *" 1 "HTTP 502: Bad Gateway"
    stub_when gh "issue edit 35 *" 1 "HTTP 502: Bad Gateway"
    happy_path_rules
    deploy staging 35
    assert_success
    assert_output_contains "WARN    could not close issue #35 or move it to Done"
    refute_output_contains "used the label fallback"
    assert_output_contains "DONE    deployed ${MERGE_SHA:0:7} to staging"
}

@test "staging success: the board move works: a present status:ready-for-merge label is removed" {
    stub_when gh "issue view 35 -R $REPO --json labels *" 0 "status:ready-for-merge"
    happy_path_rules
    deploy staging 35
    assert_success
    assert_output_contains "ok      board: Ready for merge -> Done"
    assert_log_contains gh "issue edit 35 -R $REPO --remove-label status:ready-for-merge"
    refute_log_contains gh "--add-label"
    refute_log_contains gh "label create"
    assert_output_contains "ok      removed the label(s) status:ready-for-merge from issue #35"
}

# Every status:* label but status:done goes, whichever stage set it; other labels stay.
@test "staging success: the label fallback removes every status:* label but status:done" {
    stub_when gh "project item-edit *" 1 "HTTP 502: Bad Gateway"
    stub_when gh "issue view 35 -R $REPO --json labels *" 0 \
        "$(printf 'status:ready-for-merge\nbug\nstatus:in-progress\nstatus:done')"
    happy_path_rules
    deploy staging 35
    assert_label_fallback
    assert_log_contains gh "issue edit 35 -R $REPO --add-label status:done --remove-label status:ready-for-merge --remove-label status:in-progress"
    refute_log_contains gh "--remove-label status:done"
    refute_log_contains gh "--remove-label bug"
}

@test "staging success: the board move works: every status:* label but status:done is removed" {
    stub_when gh "issue view 35 -R $REPO --json labels *" 0 \
        "$(printf 'status:on-hold\nstatus:done\nenhancement\nstatus:ready-for-merge')"
    happy_path_rules
    deploy staging 35
    assert_success
    assert_log_contains gh "issue edit 35 -R $REPO --remove-label status:on-hold --remove-label status:ready-for-merge"
    refute_log_contains gh "--remove-label status:done"
    refute_log_contains gh "--remove-label enhancement"
    refute_log_contains gh "--add-label"
    assert_output_contains "ok      removed the label(s) status:on-hold status:ready-for-merge from issue #35"
}

@test "staging success: the board move works without the label: no label write" {
    happy_path_rules
    deploy staging 35
    assert_success
    assert_log_contains gh "issue view 35 -R $REPO --json labels"
    refute_log_contains gh "issue edit"
    refute_log_contains gh "label create"
}

@test "staging success: the issue close fails: the board still moves, WARN, DONE, cleanup, exit 0" {
    stub_when gh "issue close 35 *" 1 "HTTP 502: Bad Gateway"
    happy_path_rules
    deploy staging 35
    assert_success
    assert_output_contains "WARN    could not close issue #35 or move it to Done"
    refute_output_contains "ok      closed issue #35"
    assert_log_contains gh "project item-edit --id PVTI_item1"
    assert_output_contains "ok      board: Ready for merge -> Done"
    assert_output_contains "DONE    deployed ${MERGE_SHA:0:7} to staging"
    [ "$(cat "$STUB_LOG/cleanup.log")" = 35 ]
}

@test "production success: the result comment fails: WARN, DONE, exit 0" {
    stub_when gh "issue comment 35 *" 1 "HTTP 502: Bad Gateway"
    happy_path_rules
    deploy production --issue 35
    assert_success
    assert_output_contains "WARN    could not comment on issue #35"
    assert_output_contains "DONE    v0.1.1: deployed ${MAIN_SHA:0:7} to production"
}

# --- The cleanup's output comes before deploy.sh's own later lines -------------------------------------------------

# slow_tee_cleanup <exit code>: a cleanup stub that, like cleanup-issue.sh, writes through its own
# `exec > >(...)`; the process substitution prints a second later, after the stub itself has exited.
slow_tee_cleanup() {
    cat > "$BATS_TEST_TMPDIR/t/.claude/skills/_shared/cleanup-issue.sh" <<EOF
#!/bin/bash
exec > >(command -p sleep 1; command -p cat) 2>&1
printf '%s\n' "\$*" >> "$STUB_LOG/cleanup.log"
echo "cleanup stub \$*"
exit $1
EOF
}

# line_of <text>: the number of the first output line that contains <text>.
line_of() { grep -nF -- "$1" <<<"$output" | head -1 | cut -d: -f1; }

@test "cleanup: its output comes before the log: line" {
    slow_tee_cleanup 0
    happy_path_rules
    deploy staging 35
    assert_success
    assert_output_contains "cleanup stub 35"
    [ "$(line_of "cleanup stub 35")" -lt "$(line_of "log: $HOME/")" ] || { printf '%s\n' "$output" >&2; false; }
}

@test "cleanup: a failing cleanup's output comes before its WARN line" {
    slow_tee_cleanup 1
    happy_path_rules
    deploy staging 35
    assert_success
    assert_output_contains "cleanup stub 35"
    [ "$(line_of "cleanup stub 35")" -lt "$(line_of "WARN    cleanup: ")" ] || { printf '%s\n' "$output" >&2; false; }
    [ "$(line_of "cleanup stub 35")" -lt "$(line_of "log: $HOME/")" ] || { printf '%s\n' "$output" >&2; false; }
}

# --- Staging failures: exit 1, FAILED, a failure comment, no close, no cleanup, no rerun --------------------------

@test "staging failure: run concluded failure, the failed job's log lines in a fence, without timestamps" {
    stub_when gh "run view 101 -R $REPO --json status,conclusion *" 0 "completed failure"
    jobs_rule 101 $'1011\tfailure'
    job_log_rule 1011 "ERROR: migrate failed" "exit 1"
    happy_path_rules
    deploy staging 35
    assert_deploy_failed "the staging deploy run ended failure: $RUNS/101"
    assert_log_contains gh "api repos/$REPO/actions/runs/101/jobs --paginate"
    assert_log_contains gh "api repos/$REPO/actions/jobs/1011/logs"
    refute_log_contains gh "--log"
    grep -qxF '```' "$STUB_LOG/comment.1"
    grep -qxF 'ERROR: migrate failed' "$STUB_LOG/comment.1"
    assert_output_contains "ERROR: migrate failed"
}

@test "staging failure: the log lines come from the job that failed, not the last one" {
    stub_when gh "run view 101 -R $REPO --json status,conclusion *" 0 "completed failure"
    jobs_rule 101 $'1011\tsuccess' $'1012\tfailure' $'1013\tskipped'
    job_log_rule 1012 "ERROR: the failed job"
    job_log_rule 1013 "the skipped job"
    happy_path_rules
    deploy staging 35
    assert_deploy_failed "the staging deploy run ended failure: $RUNS/101"
    grep -qxF 'ERROR: the failed job' "$STUB_LOG/comment.1"
    ! grep -qF 'the skipped job' "$STUB_LOG/comment.1"
    refute_log_contains gh "actions/jobs/1013/logs"
}

@test "staging failure: no job concluded failure: the last job's log lines" {
    stub_when gh "run view 101 -R $REPO --json status,conclusion *" 0 "completed timed_out"
    jobs_rule 101 $'1011\tsuccess' $'1012\ttimed_out'
    job_log_rule 1012 "the last job"
    happy_path_rules
    deploy staging 35
    assert_deploy_failed "the staging deploy run ended timed_out: $RUNS/101"
    grep -qxF 'the last job' "$STUB_LOG/comment.1"
}

@test "staging failure: only the last 25 lines of the failed job's log" {
    local lines=() i
    for i in $(seq 1 30); do lines+=("line $i"); done
    stub_when gh "run view 101 -R $REPO --json status,conclusion *" 0 "completed failure"
    jobs_rule 101 $'1011\tfailure'
    job_log_rule 1011 "${lines[@]}"
    happy_path_rules
    deploy staging 35
    assert_deploy_failed "the staging deploy run ended failure: $RUNS/101"
    grep -qxF 'line 30' "$STUB_LOG/comment.1"
    grep -qxF 'line 6' "$STUB_LOG/comment.1"
    ! grep -qxF 'line 5' "$STUB_LOG/comment.1"
}

@test "staging failure: the jobs of the failed run can't be read: FAILED without log lines" {
    stub_when gh "run view 101 -R $REPO --json status,conclusion *" 0 "completed failure"
    stub_when gh "api repos/$REPO/actions/runs/101/jobs *" 1 "HTTP 502: Bad Gateway"
    happy_path_rules
    deploy staging 35
    assert_deploy_failed "the staging deploy run ended failure: $RUNS/101"
    ! grep -qxF '```' "$STUB_LOG/comment.1"
}

# gh 2.46.0's `run view --log` printed 0 lines for run 46305765728, whose job log has the deployed line.
@test "success: the deployed line is read from the job logs API, never from run view --log" {
    happy_path_rules
    deploy staging 35
    assert_success
    assert_output_contains "ok      run log: deployed $MERGE_SHA"
    assert_log_contains gh "api repos/$REPO/actions/runs/101/jobs --paginate"
    assert_log_contains gh "api repos/$REPO/actions/jobs/1011/logs"
    refute_log_contains gh "--log"
}

@test "success: the deployed line in the second of two jobs" {
    jobs_rule 101 $'1011\tsuccess' $'1012\tsuccess'
    job_log_rule 1011 "build"
    job_log_rule 1012 "deployed $MERGE_SHA (main) to staging"
    happy_path_rules
    deploy staging 35
    assert_success
    assert_output_contains "ok      run log: deployed $MERGE_SHA"
}

@test "staging failure: the failure comment fails too: WARN, FAILED, exit 1" {
    stub_when gh "run view 101 -R $REPO --json status,conclusion *" 0 "completed failure"
    stub_when gh "issue comment 35 *" 4 "HTTP 502: Bad Gateway"
    happy_path_rules
    deploy staging 35
    assert_deploy_failed "the staging deploy run ended failure: $RUNS/101"
    assert_output_contains "WARN    could not comment on issue #35"
    assert_output_contains "FAILED  the staging deploy run ended failure: $RUNS/101"
    [ "$(line_of "WARN    could not comment")" -lt "$(line_of "FAILED  ")" ] || { printf '%s\n' "$output" >&2; false; }
}

# 70 min: up to 30 min queued behind another run of the concurrency group (cancel-in-progress: false), 30 min job
# timeout (the 15 min deploy lock wait runs inside it), 10 min slack: 280 polls of 15 s.
# A run still going after 70 min is not a failed deploy: PENDING, exit 4, nothing closed, commented or cleaned up.
@test "staging: the run never completes (followed for 4200 s): PENDING, exit 4" {
    stub_when gh "run view 101 -R $REPO --json status,conclusion *" 0 "in_progress "
    happy_path_rules
    deploy staging 35
    assert_failure 4
    assert_output_contains "PENDING the staging run $RUNS/101 is still going after 70 min; run the skill again to follow it"
    refute_output_contains "FAILED"
    refute_output_contains "FAIL    "
    [ ! -e "$STUB_LOG/comment.1" ]
    refute_log_contains gh "issue close"
    refute_log_contains gh "project item"
    refute_cleanup
    [ "$(stub_calls sleep | grep -cx 15)" = 280 ]
}

# The wait is measured against the clock, not by adding up the sleeps: slow GitHub reads count too.
@test "staging: the run status reads take 100 s each: PENDING after 70 min of clock, not after 280 polls" {
    slow_gh "run view 101 -R $REPO --json status,conclusion *" 100
    stub_when gh "run view 101 -R $REPO --json status,conclusion *" 0 "in_progress "
    happy_path_rules
    deploy staging 35
    assert_failure 4
    assert_output_contains "PENDING the staging run $RUNS/101 is still going after 70 min"
    # 37 reads (3700 s) and 36 polls (540 s): 4240 s >= 4200 s at the 37th check.
    [ "$(stub_calls sleep | grep -cx 15)" = 36 ]
    [ "$(stub_calls gh | grep -c "^run view 101 -R $REPO --json status,conclusion")" = 37 ]
}

@test "staging: the run list reads take 60 s each: no run after 180 s of clock, not after 18 polls" {
    slow_gh "run list -R $REPO --workflow deploy-on-staging.yml --event push --commit $MERGE_SHA *" 60
    stub_when gh "run list -R $REPO --workflow deploy-on-staging.yml --event push --commit $MERGE_SHA *" 0 ""
    happy_path_rules
    deploy staging 35
    assert_failure 1
    assert_output_contains "FAIL    no \"deploy-on-staging.yml\" run for $MERGE_SHA appeared within 180s"
    # 3 reads (180 s) and 2 polls (20 s): 200 s >= 180 s at the 3rd check.
    [ "$(stub_calls sleep | grep -cx 10)" = 2 ]
    [ ! -e "$STUB_LOG/comment.1" ]
}

@test "production: the run never completes: PENDING, exit 4, no comment" {
    stub_when gh "run view 301 -R $REPO --json status,conclusion *" 0 "queued "
    happy_path_rules
    deploy production --issue 35
    assert_failure 4
    assert_output_contains "PENDING the production run $RUNS/301 is still going after 70 min; run the skill again to follow it"
    refute_output_contains "FAILED"
    [ ! -e "$STUB_LOG/comment.1" ]
}

@test "production: the staging run of main's head never completes: PENDING, exit 4, nothing released" {
    stub_when gh "run view 201 -R $REPO --json status,conclusion *" 0 "in_progress "
    happy_path_rules
    deploy production
    assert_failure 4
    assert_output_contains "PENDING the staging run $RUNS/201 of main's head is still going after 70 min; nothing was released; run the skill again"
    refute_log_contains gh "release create"
}

@test "staging failure: the log has no deployed line" {
    job_log_rule 1011 "something else"
    happy_path_rules
    deploy staging 35
    assert_deploy_failed "the staging run succeeded but its log has no \"deployed $MERGE_SHA\" line"
    [ "$(stub_calls gh | grep -cx "api repos/$REPO/actions/jobs/1011/logs")" = 6 ]
    [ "$(stub_calls sleep | grep -cx 10)" = 5 ]
}

@test "staging failure: /up answers 503 on every try" {
    stub_when curl "*/up" 0 503
    happy_path_rules
    deploy staging 35
    assert_deploy_failed "the staging run succeeded but https://footy-knowledge.tail19737d.ts.net/up answers 503"
    [ "$(stub_count curl)" = 3 ]
}

# curl prints 000 and exits non-zero when no HTTP answer came (DNS, connect, TLS, timeout): the deploy may be fine.
@test "staging: /up gives no HTTP answer on all 3 tries: FAIL, no comment, no close, no cleanup, exit 1" {
    stub_when curl "*/up" 7 "000"
    happy_path_rules
    deploy staging 35
    assert_failure 1
    assert_output_contains "FAIL    could not reach $STAGING_UP from this machine (no HTTP answer); the run succeeded and its log has deployed $MERGE_SHA"
    refute_output_contains "FAILED"
    [ "$(stub_count curl)" = 3 ]
    [ ! -e "$STUB_LOG/comment.1" ]
    refute_log_contains gh "issue close"
    refute_log_contains gh "project item"
    refute_cleanup
}

@test "staging: /up gives no HTTP answer twice, then 503: FAILED with 503" {
    seq_first curl 2 "*$STAGING_UP" 7 "000"
    stub_when curl "*/up" 0 503
    happy_path_rules
    deploy staging 35
    assert_deploy_failed "the staging run succeeded but https://footy-knowledge.tail19737d.ts.net/up answers 503"
}

# The last try decides when none gave 200: no HTTP answer on it is no answer, whatever came before.
@test "staging: /up answers 502, then no HTTP answer twice: FAIL no answer, no comment, exit 1" {
    seq_first curl 1 "*$STAGING_UP" 0 "502"
    stub_when curl "*/up" 7 "000"
    happy_path_rules
    deploy staging 35
    assert_failure 1
    assert_output_contains "FAIL    could not reach $STAGING_UP from this machine (no HTTP answer); the run succeeded and its log has deployed $MERGE_SHA"
    refute_output_contains "FAILED"
    [ "$(stub_count curl)" = 3 ]
    [ ! -e "$STUB_LOG/comment.1" ]
    refute_cleanup
}

@test "staging: /up answers 200 on the second try: passes at once" {
    seq_first curl 1 "*$STAGING_UP" 0 "502"
    happy_path_rules
    deploy staging 35
    assert_success
    [ "$(stub_count curl)" = 2 ]
}

@test "production: /up gives no HTTP answer on all 3 tries: FAIL, no comment, exit 1" {
    stub_when curl "*/up" 6 "000"
    happy_path_rules
    deploy production --issue 35
    assert_failure 1
    assert_output_contains "FAIL    could not reach $PRODUCTION_UP from this machine (no HTTP answer); the run succeeded and its log has deployed $MAIN_SHA"
    refute_output_contains "FAILED"
    [ ! -e "$STUB_LOG/comment.1" ]
}

@test "staging: the job list can't be read on any of the 6 reads: FAIL, no comment, no cleanup, exit 1" {
    stub_when gh "api repos/$REPO/actions/runs/101/jobs *" 1 "HTTP 502: Bad Gateway"
    happy_path_rules
    deploy staging 35
    assert_failure 1
    assert_output_contains "FAIL    could not read the job logs of run 101 ($RUNS/101)"
    refute_output_contains "FAILED"
    [ "$(stub_calls gh | grep -c "^api repos/$REPO/actions/runs/101/jobs")" = 6 ]
    [ ! -e "$STUB_LOG/comment.1" ]
    refute_log_contains gh "issue close"
    refute_cleanup
}

@test "staging: the log is readable without the line, then the 6th read fails: FAIL no answer, exit 1" {
    seq_first gh 5 "api repos/$REPO/actions/jobs/1011/logs" 0 "2026-11-29T20:19:40.7570018Z something else"
    stub_when gh "api repos/$REPO/actions/jobs/1011/logs" 1 "HTTP 502: Bad Gateway"
    happy_path_rules
    deploy staging 35
    assert_failure 1
    assert_output_contains "FAIL    could not read the job logs of run 101 ($RUNS/101)"
    [ ! -e "$STUB_LOG/comment.1" ]
}

@test "staging: the log read fails, then the 6th read is readable without the line: FAILED" {
    seq_first gh 5 "api repos/$REPO/actions/jobs/1011/logs" 1 "HTTP 502: Bad Gateway"
    job_log_rule 1011 "something else"
    happy_path_rules
    deploy staging 35
    assert_deploy_failed "the staging run succeeded but its log has no \"deployed $MERGE_SHA\" line"
}

@test "production: the job logs can't be read on any of the 6 reads: FAIL, no comment, exit 1" {
    stub_when gh "api repos/$REPO/actions/jobs/3011/logs" 1 "HTTP 502: Bad Gateway"
    happy_path_rules
    deploy production --issue 35
    assert_failure 1
    assert_output_contains "FAIL    could not read the job logs of run 301 ($RUNS/301)"
    [ ! -e "$STUB_LOG/comment.1" ]
}

# fence_lines <file>: the line numbers of the fence lines (backticks only) of a comment, one per line.
fence_lines() { grep -nE '^`{3,}$' "$1" | cut -d: -f1; }

@test "staging failure: a log line with \`\`\` stays inside a longer fence" {
    stub_when gh "run view 101 -R $REPO --json status,conclusion *" 0 "completed failure"
    jobs_rule 101 $'1011\tfailure'
    job_log_rule 1011 'echo ```' 'x ````` y' "exit 1"
    happy_path_rules
    deploy staging 35
    assert_deploy_failed "the staging deploy run ended failure: $RUNS/101"
    local f="$STUB_LOG/comment.1" open close inner
    [ "$(fence_lines "$f" | wc -l)" = 2 ] || { cat "$f" >&2; false; }
    open="$(fence_lines "$f" | head -1)"; close="$(fence_lines "$f" | tail -1)"
    [ "$(sed -n "${open}p" "$f")" = '``````' ] || { cat "$f" >&2; false; }
    [ "$(sed -n "${close}p" "$f")" = '``````' ]
    inner="$(grep -nxF 'echo ```' "$f" | cut -d: -f1)"
    [ "$inner" -gt "$open" ] && [ "$inner" -lt "$close" ]
    inner="$(grep -nxF 'x ````` y' "$f" | cut -d: -f1)"
    [ "$inner" -gt "$open" ] && [ "$inner" -lt "$close" ]
}

@test "staging failure: log lines without backticks get a fence of 3" {
    stub_when gh "run view 101 -R $REPO --json status,conclusion *" 0 "completed failure"
    jobs_rule 101 $'1011\tfailure'
    job_log_rule 1011 "ERROR: migrate failed"
    happy_path_rules
    deploy staging 35
    [ "$(grep -cx '```' "$STUB_LOG/comment.1")" = 2 ]
}

@test "production failure: a log line with \`\`\` stays inside a longer fence" {
    stub_when gh "run view 301 -R $REPO --json status,conclusion *" 0 "completed failure"
    jobs_rule 301 $'3011\tfailure'
    job_log_rule 3011 'say ```' "exit 1"
    happy_path_rules
    deploy production --issue 35
    assert_failure 1
    [ "$(grep -cx '````' "$STUB_LOG/comment.1")" = 2 ] || { cat "$STUB_LOG/comment.1" >&2; false; }
    grep -qxF 'say ```' "$STUB_LOG/comment.1"
}

# A run GitHub has not listed within RUN_APPEAR_WAIT may still come: no answer, not a failed deploy.
@test "staging: no run appears within 180 s after the merge: FAIL no answer, no comment, no close, no cleanup, exit 1" {
    stub_when gh "run list -R $REPO --workflow deploy-on-staging.yml --event push --commit $MERGE_SHA *" 0 ""
    happy_path_rules
    deploy staging 35
    assert_failure 1
    assert_output_contains "FAIL    no \"deploy-on-staging.yml\" run for $MERGE_SHA appeared within 180s; GitHub may list it later: run the skill again to follow it"
    refute_output_contains "FAILED"
    [ "$(stub_calls sleep | grep -cx 10)" = 18 ]
    [ ! -e "$STUB_LOG/comment.1" ]
    refute_log_contains gh "issue close"
    refute_log_contains gh "project item"
    refute_cleanup
}

@test "production: no production run appears within 180 s after the release: FAIL no answer, no comment, exit 1" {
    stub_when gh "run list -R $REPO --workflow deploy-on-production.yml --event release --commit $MAIN_SHA *" 0 ""
    happy_path_rules
    deploy production --issue 35
    assert_failure 1
    stub_calls gh | grep -qxF "$release_call"
    assert_output_contains "FAIL    no \"deploy-on-production.yml\" run for $MAIN_SHA appeared within 180s; GitHub may list it later: run the skill again to follow it"
    refute_output_contains "FAILED"
    [ ! -e "$STUB_LOG/comment.1" ]
}

# --- Re-reads -----------------------------------------------------------------------------------------------------

@test "re-read: the job log fails once, then has the line" {
    seq_first gh 1 "api repos/$REPO/actions/jobs/1011/logs" 1 "HTTP 502: Bad Gateway"
    happy_path_rules
    deploy staging 35
    assert_success
    assert_output_contains "DONE    "
    [ "$(stub_calls gh | grep -cx "api repos/$REPO/actions/jobs/1011/logs")" = 2 ]
    stub_calls sleep | grep -qx 10
}

@test "re-read: the job list fails once, then the log has the line" {
    seq_first gh 1 "api repos/$REPO/actions/runs/101/jobs *" 1 "HTTP 502: Bad Gateway"
    happy_path_rules
    deploy staging 35
    assert_success
    assert_output_contains "DONE    "
    [ "$(stub_calls gh | grep -c "^api repos/$REPO/actions/runs/101/jobs")" = 2 ]
}

# --- A failing read of the runs is not "no run yet" or "still going" ------------------------------------------------

@test "follow: the run status read fails 3 times in a row: FAIL, no failure comment, exit 1" {
    stub_when gh "run view 101 -R $REPO --json status,conclusion *" 1 "HTTP 502: Bad Gateway"
    happy_path_rules
    deploy staging 35
    assert_failure 1
    assert_output_contains "FAIL    could not read the staging run 101"
    refute_output_contains "FAILED"
    [ "$(stub_calls gh | grep -c "^run view 101 -R $REPO --json status,conclusion")" = 3 ]
    [ ! -e "$STUB_LOG/comment.1" ]
    refute_log_contains gh "issue close"
    refute_log_contains gh "project item"
    refute_cleanup
}

@test "follow: the run status read fails twice, then answers: deployed as usual" {
    seq_first gh 2 "run view 101 -R $REPO --json status,conclusion *" 1 "HTTP 502: Bad Gateway"
    happy_path_rules
    deploy staging 35
    assert_success
    assert_output_contains "DONE    deployed ${MERGE_SHA:0:7} to staging"
}

@test "follow: errors that are not consecutive never add up to a read failure" {
    seq_first gh 2 "run view 101 -R $REPO --json status,conclusion *" 1 "HTTP 502: Bad Gateway"
    seq_first gh 1 "run view 101 -R $REPO --json status,conclusion *" 0 "in_progress "
    seq_first gh 2 "run view 101 -R $REPO --json status,conclusion *" 1 "HTTP 502: Bad Gateway"
    happy_path_rules
    deploy staging 35
    assert_success
    assert_output_contains "DONE    "
}

@test "find: the run list fails 3 times in a row: FAIL, no failure comment, exit 1" {
    stub_when gh "run list -R $REPO --workflow deploy-on-staging.yml --event push --commit $MERGE_SHA *" 1 "HTTP 502: Bad Gateway"
    happy_path_rules
    deploy staging 35
    assert_failure 1
    assert_output_contains "FAIL    could not list the deploy-on-staging.yml runs of $MERGE_SHA"
    refute_output_contains "appeared within"
    [ "$(stub_calls gh | grep -c "^run list -R $REPO --workflow deploy-on-staging.yml --event push --commit $MERGE_SHA")" = 3 ]
    [ ! -e "$STUB_LOG/comment.1" ]
    refute_log_contains gh "issue close"
    refute_cleanup
}

@test "find: the run list fails twice, then answers: deployed as usual" {
    seq_first gh 2 "run list -R $REPO --workflow deploy-on-staging.yml --event push --commit $MERGE_SHA *" 1 "HTTP 502: Bad Gateway"
    happy_path_rules
    deploy staging 35
    assert_success
    assert_output_contains "DONE    "
}

@test "production: the production run status read fails 3 times: FAIL, no comment, exit 1" {
    stub_when gh "run view 301 -R $REPO --json status,conclusion *" 1 "HTTP 502: Bad Gateway"
    happy_path_rules
    deploy production --issue 35
    assert_failure 1
    assert_output_contains "FAIL    could not read the production run 301"
    refute_output_contains "FAILED"
    [ ! -e "$STUB_LOG/comment.1" ]
}

@test "production: the staging run list of main's head fails 3 times: FAIL, nothing released" {
    stub_when gh "run list -R $REPO --workflow deploy-on-staging.yml --event push --commit $MAIN_SHA *" 1 "HTTP 502: Bad Gateway"
    happy_path_rules
    deploy production
    assert_failure 1
    assert_output_contains "FAIL    could not list the deploy-on-staging.yml runs of $MAIN_SHA: nothing was released"
    refute_output_contains "has no staging deploy run"
    refute_log_contains gh "release create"
}

@test "production: the staging run of main's head can't be read while waiting: FAIL, nothing released" {
    seq_first gh 1 "run view 201 -R $REPO --json status,conclusion *" 0 "in_progress "
    stub_when gh "run view 201 -R $REPO --json status,conclusion *" 1 "HTTP 502: Bad Gateway"
    happy_path_rules
    deploy production
    assert_failure 1
    assert_output_contains "FAIL    could not read the staging run 201: nothing was released"
    refute_log_contains gh "release create"
}

@test "production: the production run list of a released main fails 3 times: FAIL, exit 1" {
    stub_when gh "api repos/$REPO/commits/v0.1.0 *" 0 "$MAIN_SHA"
    stub_when gh "run list -R $REPO --workflow deploy-on-production.yml --event release --commit $MAIN_SHA *" 1 "HTTP 502: Bad Gateway"
    happy_path_rules
    deploy production
    assert_failure 1
    assert_output_contains "FAIL    could not list the deploy-on-production.yml runs of $MAIN_SHA"
    refute_output_contains "has no \"Deploy to production\" run"
}

@test "re-read: /up answers 000 once, then 200" {
    seq_first curl 1 "*$STAGING_UP" 7 "000"
    happy_path_rules
    deploy staging 35
    assert_success
    assert_output_contains "DONE    "
    [ "$(stub_count curl)" = 2 ]
}

# --- Cancelled run ------------------------------------------------------------------------------------------------

# cancelled_rules <compare status>: run 101 is cancelled; run 102 of NEWER_SHA is the later run.
cancelled_rules() {
    stub_when gh "run view 101 -R $REPO --json status,conclusion *" 0 "completed cancelled"
    stub_when gh "run list -R $REPO --workflow deploy-on-staging.yml --event push --limit 100 *" 0 \
        "$(printf '101\t%s\n102\t%s' "$MERGE_SHA" "$NEWER_SHA")"
    stub_when gh "api repos/$REPO/compare/$MERGE_SHA...$NEWER_SHA *" 0 "$1"
    stub_when gh "run view 102 -R $REPO --json status,conclusion *" 0 "completed success"
    jobs_rule 102 $'1021\tsuccess'
    job_log_rule 1021 "deployed $NEWER_SHA (main) to staging"
    happy_path_rules
}

@test "cancelled run: follows the newer run that is ahead" {
    cancelled_rules ahead
    deploy staging 35
    assert_success
    assert_log_contains gh "run list -R $REPO --workflow deploy-on-staging.yml --event push --limit 100 "
    assert_output_contains "run cancelled; the newer run 102 deploys ${NEWER_SHA:0:7}, which contains ${MERGE_SHA:0:7}"
    assert_output_contains "DONE    deployed ${NEWER_SHA:0:7} to staging"
    grep -qF "$RUNS/102" "$STUB_LOG/comment.1"
}

@test "cancelled run: follows the newer run that is identical" {
    cancelled_rules identical
    deploy staging 35
    assert_success
    grep -qF "$RUNS/102" "$STUB_LOG/comment.1"
}

@test "cancelled run: a newer run that is behind does not count" {
    cancelled_rules behind
    deploy staging 35
    assert_deploy_failed "the staging deploy run ended cancelled: $RUNS/101"
    refute_log_contains gh "run view 102"
}

@test "cancelled run: a newer run that diverged does not count" {
    cancelled_rules diverged
    deploy staging 35
    assert_deploy_failed "the staging deploy run ended cancelled"
}

# A compare that fails says nothing about the newer run: the deploy may be fine, so no "deploy failed" comment.
@test "cancelled run: the compare fails and no newer run contains the commit: FAIL unknown, no comment, exit 1" {
    stub_when gh "api repos/$REPO/compare/$MERGE_SHA...$NEWER_SHA *" 1 "HTTP 502: Bad Gateway"
    cancelled_rules ahead
    deploy staging 35
    assert_failure 1
    assert_output_contains "FAIL    could not tell whether a newer run contains $MERGE_SHA (compare failed)"
    refute_output_contains "ended cancelled"
    refute_output_contains "FAILED"
    [ ! -e "$STUB_LOG/comment.1" ]
    refute_log_contains gh "issue close"
    refute_log_contains gh "project item"
    refute_cleanup
}

@test "cancelled run: one compare fails, a later run is ahead: that run is followed" {
    stub_when gh "run list -R $REPO --workflow deploy-on-staging.yml --event push --limit 100 *" 0 \
        "$(printf '101\t%s\n102\t%s\n103\t%s' "$MERGE_SHA" "$HEAD_SHA" "$NEWER_SHA")"
    stub_when gh "api repos/$REPO/compare/$MERGE_SHA...$HEAD_SHA *" 1 "HTTP 502: Bad Gateway"
    stub_when gh "run view 103 -R $REPO --json status,conclusion *" 0 "completed success"
    jobs_rule 103 $'1031\tsuccess'
    job_log_rule 1031 "deployed $NEWER_SHA (main) to staging"
    cancelled_rules ahead
    deploy staging 35
    assert_success
    assert_output_contains "run cancelled; the newer run 103 deploys ${NEWER_SHA:0:7}"
    refute_output_contains "could not tell"
}

@test "cancelled run: the run list fails: FAIL unknown, no comment, exit 1" {
    stub_when gh "run list -R $REPO --workflow deploy-on-staging.yml --event push --limit 100 *" 1 "HTTP 502: Bad Gateway"
    cancelled_rules ahead
    deploy staging 35
    assert_failure 1
    assert_output_contains "FAIL    could not tell whether a newer run contains $MERGE_SHA (run list failed)"
    [ ! -e "$STUB_LOG/comment.1" ]
    refute_cleanup
}

# runs_102_to_201 <sha of run 201>: the run list answer with 100 runs newer than 101; run 201 deploys <sha>.
runs_102_to_201() {
    local rows="" i
    for i in $(seq 102 200); do rows+="$(printf '%s\t%s' "$i" "$NEWER_SHA")"$'\n'; done
    rows+="$(printf '201\t%s' "$1")"
    stub_when gh "run list -R $REPO --workflow deploy-on-staging.yml --event push --limit 100 *" 0 "$rows"
}

# The runs between 101 and the oldest of the 100 listed were not seen: one of them may contain the commit.
@test "cancelled run: all 100 listed runs are newer than the cancelled one, none ahead: FAIL unknown, no comment, exit 1" {
    runs_102_to_201 "$NEWER_SHA"
    cancelled_rules behind
    deploy staging 35
    assert_failure 1
    assert_output_contains "FAIL    could not tell whether a newer run contains $MERGE_SHA (all of the newest 100 deploy-on-staging.yml runs are newer than run 101); run $RUNS/101 was cancelled"
    refute_output_contains "FAILED"
    refute_output_contains "ended cancelled"
    [ ! -e "$STUB_LOG/comment.1" ]
    refute_log_contains gh "issue close"
    refute_cleanup
}

@test "cancelled run: all 100 listed runs are newer, one of them is ahead: followed" {
    runs_102_to_201 "$HEAD_SHA"
    stub_when gh "api repos/$REPO/compare/$MERGE_SHA...$HEAD_SHA *" 0 ahead
    stub_when gh "run view 201 -R $REPO --json status,conclusion *" 0 "completed success"
    jobs_rule 201 $'2011\tsuccess'
    job_log_rule 2011 "deployed $HEAD_SHA (main) to staging"
    cancelled_rules behind
    deploy staging 35
    assert_success
    assert_output_contains "run cancelled; the newer run 201 deploys ${HEAD_SHA:0:7}"
}

@test "cancelled run: the cancelled run among the 100 listed, none ahead: FAILED as a cancelled deploy" {
    cancelled_rules behind
    deploy staging 35
    assert_deploy_failed "the staging deploy run ended cancelled: $RUNS/101"
    refute_output_contains "newest 100"
}

# --- Production ---------------------------------------------------------------------------------------------------

release_call="release create v0.1.1 -R $REPO --target $MAIN_SHA --generate-notes"

@test "production: releases the next patch at main's head and verifies it" {
    happy_path_rules
    deploy production --issue 35
    assert_success
    stub_calls gh | grep -qxF "$release_call"
    assert_log_contains gh "api repos/$REPO/releases/latest --jq .tag_name"
    refute_log_contains gh "release list"
    assert_log_contains gh "api repos/$REPO/actions/jobs/3011/logs"
    refute_log_contains gh "--log"
    refute_log_contains gh "--draft"
    refute_log_contains gh "--prerelease"
    assert_output_contains "Merge pull request #12"
    assert_output_contains "DONE    v0.1.1: deployed ${MAIN_SHA:0:7} to production"
    assert_log_contains curl "$PRODUCTION_UP"
    grep -qF "Released in v0.1.1" "$STUB_LOG/comment.1"
    grep -qF "$RUNS/301" "$STUB_LOG/comment.1"
    refute_cleanup
}

@test "production: --tag overrides the tag" {
    happy_path_rules
    deploy production --tag v0.2.0
    assert_success
    stub_calls gh | grep -qxF "release create v0.2.0 -R $REPO --target $MAIN_SHA --generate-notes"
    refute_log_contains gh "issue comment"
}

@test "production refuses: no staging run for main's head (after waiting 180 s for it)" {
    stub_when gh "run list -R $REPO --workflow deploy-on-staging.yml --event push --commit $MAIN_SHA *" 0 ""
    happy_path_rules
    deploy production
    assert_failure 1
    assert_output_contains "FAIL    main's head ${MAIN_SHA:0:7} has no staging deploy run"
    refute_log_contains gh "release create"
    [ "$(stub_calls sleep | grep -cx 10)" = 18 ]
}

@test "production: the staging run of main's head appears on the second look: releases" {
    seq_first gh 1 "run list -R $REPO --workflow deploy-on-staging.yml --event push --commit $MAIN_SHA *" 0 ""
    happy_path_rules
    deploy production
    assert_success
    stub_calls gh | grep -qxF "$release_call"
    [ "$(stub_calls sleep | grep -cx 10)" = 1 ]
}

@test "production refuses: the staging run failed" {
    stub_when gh "run view 201 -R $REPO --json status,conclusion *" 0 "completed failure"
    happy_path_rules
    deploy production
    assert_failure 1
    assert_output_contains "FAIL    staging run 201 for ${MAIN_SHA:0:7} ended failure"
    refute_log_contains gh "release create"
}

@test "production refuses: the tag exists" {
    stub_when gh "api repos/$REPO/git/ref/tags/v0.1.1" 0 '{"ref":"refs/tags/v0.1.1"}'
    happy_path_rules
    deploy production
    assert_failure 1
    assert_output_contains "FAIL    tag v0.1.1 already exists"
    refute_log_contains gh "release create"
}

@test "production: the tag lookup fails with another error than 404: FAIL, nothing released" {
    stub_when gh "api repos/$REPO/git/ref/tags/v0.1.1" 1 "gh: Bad Gateway (HTTP 502)"
    happy_path_rules
    deploy production
    assert_failure 1
    assert_output_contains "FAIL    could not read tag v0.1.1: nothing was released"
    refute_output_contains "already exists"
    refute_log_contains gh "release create"
}

@test "production: main already released and succeeded, another --tag: FAIL, exit 1" {
    stub_when gh "api repos/$REPO/commits/v0.1.0 *" 0 "$MAIN_SHA"
    happy_path_rules
    deploy production --tag v0.2.0
    assert_failure 1
    assert_output_contains "FAIL    main is already released as v0.1.0; --tag v0.2.0 not used"
    refute_output_contains "NOTHING"
    refute_log_contains gh "release create"
}

@test "production --dry-run: the staging run of main's head is still going: no wait, exit 0" {
    stub_when gh "run view 201 -R $REPO --json status,conclusion *" 0 "in_progress "
    happy_path_rules
    deploy production --dry-run
    assert_success
    assert_output_contains "dry-run: staging run 201 of main's head is in_progress; would wait for it, then publish v0.1.1"
    [ "$(stub_count sleep)" = 0 ]
    refute_writes
}

@test "production --dry-run: no staging run of main's head yet: no appear wait" {
    stub_when gh "run list -R $REPO --workflow deploy-on-staging.yml --event push --commit $MAIN_SHA *" 0 ""
    happy_path_rules
    deploy production --dry-run
    assert_failure 1
    assert_output_contains "FAIL    main's head ${MAIN_SHA:0:7} has no staging deploy run"
    [ "$(stub_count sleep)" = 0 ]
    refute_writes
}

@test "production refuses: the production runner is offline" {
    stub_when gh "api repos/$REPO/actions/runners *production*" 0 offline
    happy_path_rules
    deploy production
    assert_failure 1
    assert_output_contains "FAIL    runner production is offline"
    refute_log_contains gh "release create"
}

@test "production waits for a staging run that is still going, then releases" {
    seq_first gh 2 "run view 201 -R $REPO --json status,conclusion *" 0 "in_progress "
    happy_path_rules
    deploy production
    assert_success
    assert_output_contains "staging run 201 for ${MAIN_SHA:0:7} is in_progress"
    assert_output_contains "ok      staging run 201 succeeded"
    stub_calls gh | grep -qxF "$release_call"
}

@test "production failure: the run concluded failure" {
    stub_when gh "run view 301 -R $REPO --json status,conclusion *" 0 "completed failure"
    happy_path_rules
    deploy production --issue 35
    assert_failure 1
    assert_output_contains "FAILED  v0.1.1: the production deploy run ended failure: $RUNS/301"
    grep -qF "the production deploy failed" "$STUB_LOG/comment.1"
    refute_log_contains gh "run rerun"
}

@test "production failure: the failure comment fails too: WARN, FAILED, exit 1" {
    stub_when gh "run view 301 -R $REPO --json status,conclusion *" 0 "completed failure"
    stub_when gh "issue comment 35 *" 4 "HTTP 502: Bad Gateway"
    happy_path_rules
    deploy production --issue 35
    assert_failure 1
    assert_output_contains "WARN    could not comment on issue #35"
    assert_output_contains "FAILED  v0.1.1: the production deploy run ended failure: $RUNS/301"
    grep -qF "the production deploy failed" "$STUB_LOG/comment.1"
}

@test "production failure: the log has no deployed line" {
    job_log_rule 3011 "nothing here"
    happy_path_rules
    deploy production
    assert_failure 1
    assert_output_contains "FAILED  v0.1.1: the production run succeeded but its log has no \"deployed $MAIN_SHA\" line"
}

@test "production failure: /up answers 503" {
    stub_when curl "*/up" 0 503
    happy_path_rules
    deploy production
    assert_failure 1
    assert_output_contains "FAILED  v0.1.1: the production run succeeded but https://footy-knowledge.com/up answers 503"
}

@test "production: a refused release: FAIL, nothing released, exit 1, no comment" {
    stub_when gh "release create *" 1 "HTTP 422: Validation Failed"
    happy_path_rules
    deploy production --issue 35
    assert_failure 1
    assert_output_contains "FAIL    release v0.1.1 not created: nothing was released"
    refute_output_contains "FAILED"
    refute_output_contains "published release"
    refute_log_contains gh "issue comment"
    refute_log_contains gh "deploy-on-production.yml"
}

# --- Production: the full suite -----------------------------------------------------------------------------------

# suite_calls: what the full-suite.sh stub was called with, one line per call (empty when it never ran).
suite_calls() { cat "$STUB_LOG/suite.log" 2>/dev/null || true; }
refute_suite() { [ -z "$(suite_calls)" ] || { suite_calls >&2; false; }; }
# first_line <text>: the number of the first gh.log line that contains <text>.
first_line() { grep -nF -- "$1" "$STUB_LOG/gh.log" | head -n 1 | cut -d: -f1; }
last_line() { grep -nF -- "$1" "$STUB_LOG/gh.log" | tail -n 1 | cut -d: -f1; }

@test "production: the full suite runs once on main's head, between the checks and the release" {
    happy_path_rules
    deploy production --issue 35
    assert_success
    [ "$(suite_calls)" = "$MAIN_SHA" ]
    assert_output_contains "suite   running the full suite on ${MAIN_SHA:0:12} (Pest, static checks, smoke set)"
    at="$(cat "$STUB_LOG/suite.at")"
    # Before the suite: the staging run check and the runner check.
    [ "$(first_line "run view 201 -R $REPO")" -le "$at" ]
    [ "$(first_line "actions/runners")" -le "$at" ]
    # After it: the runner again, main's head again, the Ships listing, the release.
    [ "$(grep -cF "actions/runners" "$STUB_LOG/gh.log")" = 2 ]
    [ "$(last_line "actions/runners")" -gt "$at" ]
    [ "$(last_line "api repos/$REPO/commits/main")" -gt "$at" ]
    [ "$(first_line "compare/v0.1.0...$MAIN_SHA")" -gt "$at" ]
    [ "$(first_line "release create")" -gt "$at" ]
    assert_output_contains "DONE    v0.1.1: deployed ${MAIN_SHA:0:7} to production"
    refute_output_contains "WARN"
}

@test "production: the full suite fails (exit 1): FAIL, nothing released, no comment, exit 1" {
    printf '1' > "$STUB_LOG/suite.exit"
    happy_path_rules
    deploy production --issue 35
    assert_failure 1
    assert_output_contains "FAIL    full suite failed on ${MAIN_SHA:0:12}: nothing was released"
    [ "$(suite_calls)" = "$MAIN_SHA" ]
    refute_output_contains "FAILED"
    refute_output_contains "Ships"
    refute_log_contains gh "release create"
    refute_log_contains gh "issue comment"
    refute_log_contains gh "deploy-on-production.yml"
    [ ! -e "$STUB_LOG/comment.1" ]
}

@test "production: the full suite cannot run (exit 2): FAIL, nothing released, exit 1" {
    printf '2' > "$STUB_LOG/suite.exit"
    happy_path_rules
    deploy production
    assert_failure 1
    assert_output_contains "FAIL    full suite failed on ${MAIN_SHA:0:12}: nothing was released"
    refute_log_contains gh "release create"
    refute_log_contains gh "issue comment"
}

@test "production --dry-run: the full suite is announced, never run" {
    happy_path_rules
    deploy production --issue 35 --dry-run
    assert_success
    assert_output_contains "dry-run: would run the full suite on ${MAIN_SHA:0:12}"
    assert_output_contains "dry-run: would publish release v0.1.1 at ${MAIN_SHA:0:7}"
    refute_suite
    refute_writes
}

@test "production: main already released and its run succeeded: the suite is not run" {
    stub_when gh "api repos/$REPO/commits/v0.1.0 *" 0 "$MAIN_SHA"
    happy_path_rules
    deploy production
    assert_success
    assert_output_contains "NOTHING main is already released as v0.1.0"
    refute_suite
}

@test "production: main already released and its run still going: followed, the suite is not run" {
    stub_when gh "api repos/$REPO/commits/v0.1.0 *" 0 "$MAIN_SHA"
    seq_first gh 2 "run view 301 -R $REPO --json status,conclusion *" 0 "in_progress "
    happy_path_rules
    deploy production --issue 35
    assert_success
    assert_output_contains "DONE    v0.1.0: deployed ${MAIN_SHA:0:7} to production"
    refute_suite
}

@test "production: the staging run of main's head failed: the suite is not run" {
    stub_when gh "run view 201 -R $REPO --json status,conclusion *" 0 "completed failure"
    happy_path_rules
    deploy production
    assert_failure 1
    refute_suite
}

@test "production: the production runner is offline before the suite: the suite is not run" {
    stub_when gh "api repos/$REPO/actions/runners *production*" 0 offline
    happy_path_rules
    deploy production
    assert_failure 1
    assert_output_contains "FAIL    runner production is offline"
    refute_suite
}

@test "production: the tag exists: the suite is not run" {
    stub_when gh "api repos/$REPO/git/ref/tags/v0.1.1" 0 '{"ref":"refs/tags/v0.1.1"}'
    happy_path_rules
    deploy production
    assert_failure 1
    refute_suite
}

@test "production: the production runner went offline during the suite: FAIL, nothing released" {
    seq_first gh 1 "api repos/$REPO/actions/runners *production*" 0 online
    stub_when gh "api repos/$REPO/actions/runners *production*" 0 offline
    happy_path_rules
    deploy production --issue 35
    assert_failure 1
    [ "$(suite_calls)" = "$MAIN_SHA" ]
    assert_output_contains "FAIL    runner production is offline"
    refute_log_contains gh "release create"
    refute_log_contains gh "issue comment"
}

@test "production: the tag was taken while the suite ran: FAIL, nothing released, no comment" {
    seq_first gh 1 "api repos/$REPO/git/ref/tags/v0.1.1" 1 '{"message":"Not Found","status":"404"}gh: Not Found (HTTP 404)'
    stub_when gh "api repos/$REPO/git/ref/tags/v0.1.1" 0 '{"ref":"refs/tags/v0.1.1"}'
    happy_path_rules
    deploy production --issue 35
    assert_failure 1
    [ "$(suite_calls)" = "$MAIN_SHA" ]
    assert_output_contains "FAIL    tag v0.1.1 was taken while the suite ran: nothing was released"
    refute_log_contains gh "release create"
    refute_log_contains gh "issue comment"
}

@test "production: the tag cannot be read after the suite (not a 404): FAIL, nothing released" {
    seq_first gh 1 "api repos/$REPO/git/ref/tags/v0.1.1" 1 '{"message":"Not Found","status":"404"}gh: Not Found (HTTP 404)'
    stub_when gh "api repos/$REPO/git/ref/tags/v0.1.1" 1 "gh: Bad Gateway (HTTP 502)"
    happy_path_rules
    deploy production --issue 35
    assert_failure 1
    [ "$(suite_calls)" = "$MAIN_SHA" ]
    assert_output_contains "FAIL    could not read tag v0.1.1 after the suite: nothing was released"
    refute_output_contains "was taken"
    refute_log_contains gh "release create"
    refute_log_contains gh "issue comment"
}

@test "production: the tag is read twice, before and after the suite" {
    happy_path_rules
    deploy production
    assert_success
    [ "$(stub_calls gh | grep -cxF "api repos/$REPO/git/ref/tags/v0.1.1")" = 2 ]
}

@test "production: main moved during the suite: WARN, the tested commit is released" {
    seq_first gh 1 "api repos/$REPO/commits/main *" 0 "$MAIN_SHA"
    stub_when gh "api repos/$REPO/commits/main *" 0 "$NEWER_SHA"
    happy_path_rules
    deploy production
    assert_success
    assert_output_contains "WARN    main moved to ${NEWER_SHA:0:12} during the suite; releasing the tested ${MAIN_SHA:0:12}"
    stub_calls gh | grep -qxF "$release_call"
    refute_log_contains gh "--target $NEWER_SHA"
    assert_output_contains "DONE    v0.1.1: deployed ${MAIN_SHA:0:7} to production"
}

@test "staging and check never run the full suite" {
    happy_path_rules
    deploy check 35
    assert_success
    deploy staging 35
    assert_success
    refute_suite
}

# --- Production: main is already the latest release ----------------------------------------------------------------

@test "production: main already released and its production run succeeded: NOTHING, exit 0" {
    stub_when gh "api repos/$REPO/commits/v0.1.0 *" 0 "$MAIN_SHA"
    happy_path_rules
    deploy production
    assert_success
    assert_output_contains "NOTHING main is already released as v0.1.0"
    assert_log_contains gh "run list -R $REPO --workflow deploy-on-production.yml --event release --commit $MAIN_SHA"
    assert_log_contains gh "run view 301 -R $REPO --json status,conclusion"
    refute_log_contains gh "release create"
    [ "$(stub_count sleep)" = 0 ]
}

@test "production: main already released and its production run still going: followed and verified" {
    stub_when gh "api repos/$REPO/commits/v0.1.0 *" 0 "$MAIN_SHA"
    seq_first gh 2 "run view 301 -R $REPO --json status,conclusion *" 0 "in_progress "
    happy_path_rules
    deploy production --issue 35
    assert_success
    assert_output_contains "DONE    v0.1.0: deployed ${MAIN_SHA:0:7} to production"
    assert_log_contains curl "$PRODUCTION_UP"
    refute_log_contains gh "release create"
    refute_output_contains "NOTHING"
    grep -qF "Released in v0.1.0" "$STUB_LOG/comment.1"
}

@test "production: main already released, its run still going, another --tag: FAIL, exit 1" {
    stub_when gh "api repos/$REPO/commits/v0.1.0 *" 0 "$MAIN_SHA"
    stub_when gh "run view 301 -R $REPO --json status,conclusion *" 0 "in_progress "
    happy_path_rules
    deploy production --tag v0.2.0
    assert_failure 1
    assert_output_contains "FAIL    main is already released as v0.1.0 (its run is still going); --tag v0.2.0 not used"
    refute_log_contains gh "release create"
    [ "$(stub_count sleep)" = 0 ]
}

@test "production: main already released and its production run failed: FAIL, exit 1" {
    stub_when gh "api repos/$REPO/commits/v0.1.0 *" 0 "$MAIN_SHA"
    stub_when gh "run view 301 -R $REPO --json status,conclusion *" 0 "completed failure"
    happy_path_rules
    deploy production --issue 35
    assert_failure 1
    assert_output_contains "FAIL    v0.1.0 is the latest release but its production run ended failure: $RUNS/301"
    refute_output_contains "NOTHING"
    refute_log_contains gh "release create"
    refute_log_contains gh "issue comment"
}

@test "production: main already released and its production run was cancelled: FAIL, exit 1" {
    stub_when gh "api repos/$REPO/commits/v0.1.0 *" 0 "$MAIN_SHA"
    stub_when gh "run view 301 -R $REPO --json status,conclusion *" 0 "completed cancelled"
    happy_path_rules
    deploy production
    assert_failure 1
    assert_output_contains "FAIL    v0.1.0 is the latest release but its production run ended cancelled: $RUNS/301"
}

@test "production: main already released without a production run (after waiting 180 s for it): FAIL, exit 1" {
    stub_when gh "api repos/$REPO/commits/v0.1.0 *" 0 "$MAIN_SHA"
    stub_when gh "run list -R $REPO --workflow deploy-on-production.yml --event release --commit $MAIN_SHA *" 0 ""
    happy_path_rules
    deploy production
    assert_failure 1
    assert_output_contains "FAIL    v0.1.0 is the latest release but it has no \"Deploy to production\" run"
    refute_log_contains gh "release create"
    [ "$(stub_calls sleep | grep -cx 10)" = 18 ]
}

# A release published seconds ago: its run may not be listed yet.
@test "production: main already released, its production run appears on the second list call: followed" {
    stub_when gh "api repos/$REPO/commits/v0.1.0 *" 0 "$MAIN_SHA"
    seq_first gh 1 "run list -R $REPO --workflow deploy-on-production.yml --event release --commit $MAIN_SHA *" 0 ""
    seq_first gh 2 "run view 301 -R $REPO --json status,conclusion *" 0 "in_progress "
    happy_path_rules
    deploy production
    assert_success
    assert_output_contains "its production run 301 is in_progress"
    assert_output_contains "DONE    v0.1.0: deployed ${MAIN_SHA:0:7} to production"
    [ "$(stub_calls sleep | grep -cx 10)" = 1 ]
    refute_log_contains gh "release create"
}

@test "production --dry-run: main already released, no production run listed yet: no appear wait, exit 0" {
    stub_when gh "api repos/$REPO/commits/v0.1.0 *" 0 "$MAIN_SHA"
    stub_when gh "run list -R $REPO --workflow deploy-on-production.yml --event release --commit $MAIN_SHA *" 0 ""
    happy_path_rules
    deploy production --dry-run
    assert_success
    assert_output_contains "dry-run: no \"Deploy to production\" run listed yet for v0.1.0"
    refute_output_contains "FAIL"
    [ "$(stub_count sleep)" = 0 ]
    refute_writes
}

@test "production --dry-run: main already released, its run still going: not followed" {
    stub_when gh "api repos/$REPO/commits/v0.1.0 *" 0 "$MAIN_SHA"
    stub_when gh "run view 301 -R $REPO --json status,conclusion *" 0 "in_progress "
    happy_path_rules
    deploy production --dry-run
    assert_success
    assert_output_contains "dry-run: would follow production run 301 of v0.1.0"
    refute_writes
    [ "$(stub_count sleep)" = 0 ]
}

@test "production: a latest tag that is not vX.Y.Z needs --tag (FAIL, exit 1)" {
    stub_when gh "api repos/$REPO/releases/latest *" 0 release-1
    stub_when gh "api repos/$REPO/commits/release-1 *" 0 "$LATEST_SHA"
    happy_path_rules
    deploy production
    assert_failure 1
    assert_output_contains "FAIL    latest release tag 'release-1' is not vX.Y.Z; pass --tag"
    refute_log_contains gh "release create"
}

@test "production: the Ships listing fails: WARN, the release is still created" {
    stub_when gh "api repos/$REPO/compare/v0.1.0...$MAIN_SHA *" 1 "HTTP 502: Bad Gateway"
    happy_path_rules
    deploy production
    assert_success
    assert_output_contains "WARN    could not list the PRs since v0.1.0"
    stub_calls gh | grep -qxF "$release_call"
    assert_output_contains "DONE    v0.1.1: deployed ${MAIN_SHA:0:7} to production"
}

@test "production: reading main's head fails: FAIL, nothing released, exit 1" {
    stub_when gh "api repos/$REPO/commits/main *" 1 "HTTP 502: Bad Gateway"
    happy_path_rules
    deploy production
    assert_failure 1
    assert_output_contains "FAIL    could not read main's head: nothing was released"
    refute_log_contains gh "release create"
}

# gh prints the error body on stdout and "gh: Not Found (HTTP 404)" on stderr. A large body must not turn the 404
# into a failed read (a reader that stops at its first match must not break the writer under pipefail).
@test "production: no release yet, 404 on stderr after a large error body on stdout: no release yet, not a failed read" {
    # The stub keeps its name: it finds its rules by the name of its own file.
    mkdir -p "$BATS_TEST_TMPDIR/inner"
    mv "$STUB_BIN/gh" "$BATS_TEST_TMPDIR/inner/gh"
    cat > "$STUB_BIN/gh" <<STUB
#!/bin/bash
if [[ "\$*" == "api repos/$REPO/releases/latest "* ]]; then
    printf '%s\n' "\$*" >> "$STUB_LOG/gh.log"
    head -c 1048576 /dev/zero | tr '\\0' x
    echo
    echo "gh: Not Found (HTTP 404)" >&2
    exit 1
fi
exec "$BATS_TEST_TMPDIR/inner/gh" "\$@"
STUB
    chmod +x "$STUB_BIN/gh"
    happy_path_rules
    deploy production --tag v0.1.0
    assert_success
    assert_output_contains "latest  no release yet"
    refute_output_contains "could not read the latest release"
    stub_calls gh | grep -qxF "release create v0.1.0 -R $REPO --target $MAIN_SHA --generate-notes"
}

@test "production: reading the latest release fails: FAIL, nothing released, exit 1" {
    stub_when gh "api repos/$REPO/releases/latest *" 1 "gh: Bad Gateway (HTTP 502)"
    happy_path_rules
    deploy production
    assert_failure 1
    assert_output_contains "FAIL    could not read the latest release: nothing was released"
    refute_log_contains gh "release create"
}

# What gh prints when the repository has no release (seen on the real API for a repository without one).
@test "production: no release yet (404): the default tag needs --tag; with --tag it releases without the Ships list" {
    stub_when gh "api repos/$REPO/releases/latest *" 1 \
        '{"message":"Not Found","documentation_url":"https://docs.github.com/rest/releases/releases#get-the-latest-release","status":"404"}gh: Not Found (HTTP 404)'
    happy_path_rules
    deploy production
    assert_failure 1
    assert_output_contains "FAIL    latest release tag 'none' is not vX.Y.Z; pass --tag"
    refute_output_contains "could not read the latest release"
    deploy production --tag v0.1.0
    assert_success
    stub_calls gh | grep -qxF "release create v0.1.0 -R $REPO --target $MAIN_SHA --generate-notes"
    refute_output_contains "Ships"
}

@test "production: reading the latest release's commit fails: FAIL, nothing released, exit 1" {
    stub_when gh "api repos/$REPO/commits/v0.1.0 *" 1 "HTTP 502: Bad Gateway"
    happy_path_rules
    deploy production
    assert_failure 1
    assert_output_contains "FAIL    could not read the commit of release v0.1.0: nothing was released"
    refute_log_contains gh "release create"
}

# --- --dry-run ----------------------------------------------------------------------------------------------------

@test "dry-run: check writes nothing" {
    happy_path_rules
    deploy check 35
    assert_success
    refute_writes
    refute_cleanup
}

@test "dry-run: staging on an open PR writes nothing" {
    happy_path_rules
    deploy staging 35 --dry-run
    assert_success
    assert_output_contains "dry-run: would merge PR #12 at ${HEAD_SHA:0:7}"
    refute_writes
    refute_cleanup
}

@test "dry-run: staging on a merged PR writes nothing" {
    merged_pr_rules
    happy_path_rules
    deploy staging 35 --dry-run
    assert_success
    refute_writes
    refute_cleanup
}

@test "dry-run: production writes nothing" {
    happy_path_rules
    deploy production --issue 35 --dry-run
    assert_success
    assert_output_contains "dry-run: would publish release v0.1.1 at ${MAIN_SHA:0:7}"
    refute_writes
    refute_cleanup
}

# --- Log and arguments --------------------------------------------------------------------------------------------

# assert_one_log <command>: exactly one footy-deploy-<command>-*.log, its path printed.
assert_one_log() {
    local logs
    logs=("$HOME"/.local/state/claude-runs/footy-deploy-"$1"-*.log)
    [ "${#logs[@]}" = 1 ] && [ -f "${logs[0]}" ] || { ls -la "$HOME/.local/state/claude-runs" >&2; false; }
    assert_output_contains "log: ${logs[0]}"
}

# assert_logged <name> <text>: the last "log: <path>" line names a footy-deploy-<name>-<timestamp>.log that exists and
# holds <text>.
assert_logged() {
    local path
    path="$(sed -n 's/^log: //p' <<<"$output" | tail -1)"
    [[ "$path" == "$HOME/.local/state/claude-runs/footy-deploy-$1-"[0-9]*.log ]] || { printf 'log line: %s\n' "$path" >&2; false; }
    [ -f "$path" ] && grep -qF -- "$2" "$path" || { printf 'no %s in %s\n' "$2" "$path" >&2; false; }
}

@test "check writes its log and prints the path" {
    happy_path_rules
    deploy check 35
    assert_success
    assert_one_log check
    grep -qF "READY" "$HOME"/.local/state/claude-runs/footy-deploy-check-*.log
}

@test "staging writes its log and prints the path" {
    happy_path_rules
    deploy staging 35
    assert_success
    assert_one_log staging
    grep -qF "DONE" "$HOME"/.local/state/claude-runs/footy-deploy-staging-*.log
}

@test "production writes its log and prints the path" {
    happy_path_rules
    deploy production
    assert_success
    assert_one_log production
}

@test "a failed run prints the log path too" {
    stub_when gh "run view 101 -R $REPO --json status,conclusion *" 0 "completed failure"
    happy_path_rules
    deploy staging 35
    assert_failure 1
    assert_one_log staging
}

@test "--help and -h print the header and exit 0, logged" {
    deploy --help
    assert_success
    assert_output_contains "deploy.sh check <issue-id> [--pr <n>] [--force]"
    assert_output_contains "Exit codes:"
    assert_logged --help "Exit codes:"
    deploy -h
    assert_success
    assert_output_contains "deploy.sh production [--tag vX.Y.Z]"
    assert_logged -h "deploy.sh production [--tag vX.Y.Z]"
    [ "$(stub_count gh)" = 0 ]
}

@test "--help or -h anywhere among the options prints the header and exits 0" {
    local args
    for args in "staging --help" "staging 35 -h" "check 35 --pr 12 --help" "production --tag v1.2.3 -h" \
        "production --help --bogus" "staging abc --help"; do
        # shellcheck disable=SC2086  # split on purpose
        deploy $args
        assert_success
        assert_output_contains "deploy.sh check <issue-id> [--pr <n>] [--force]"
        refute_output_contains "FAIL    "
    done
    [ "$(stub_count gh)" = 0 ]
    refute_log_contains curl "/up"
}

@test "a bare call prints the header and exits 2, logged as none" {
    deploy
    assert_failure 2
    assert_output_contains "deploy.sh check <issue-id>"
    assert_logged none "deploy.sh check <issue-id>"
}

@test "argument errors exit 2" {
    deploy deploy 35
    assert_failure 2
    assert_output_contains "unknown command: deploy"
    deploy staging abc
    assert_failure 2
    assert_output_contains "not a number: abc"
    deploy staging
    assert_failure 2
    assert_output_contains "usage: deploy.sh staging <issue-id>"
    deploy check 35 --pr x
    assert_failure 2
    deploy check 35 --pr
    assert_failure 2
    deploy staging 35 --bogus
    assert_failure 2
    assert_output_contains "unknown option: --bogus"
    deploy staging 35 36
    assert_failure 2
    [ "$(stub_count gh)" = 0 ]
}

# assert_usage_error <text> <args...>: exit 2 with <text>, no GitHub call, logged under the first argument.
assert_usage_error() {
    local text="$1"
    shift
    deploy "$@"
    assert_failure 2
    assert_output_contains "$text"
    [ "$(stub_count gh)" = 0 ]
    assert_logged "$1" "$text"
}

@test "options outside their command exit 2, logged" {
    happy_path_rules
    assert_usage_error "--issue is only for production" check 35 --issue 35
    assert_usage_error "--issue is only for production" staging 35 --issue 36
    assert_usage_error "--tag is only for production" staging 35 --tag v1.2.3
    assert_usage_error "--tag is only for production" check 35 --tag v1.2.3
    assert_usage_error "--pr is only for check and staging" production --pr 12
    assert_usage_error "--force is only for check and staging" production --force
    assert_usage_error "production takes no issue id; use --issue <id>" production 35
    assert_usage_error "production takes no issue id; use --issue <id>" production 35 --issue 35
    assert_usage_error "production takes no issue id; use --issue <id>" production --issue 35 36
}

@test "a --tag that is not vX.Y.Z exits 2 before any GitHub call, logged" {
    happy_path_rules
    assert_usage_error "tag 1.2 is not vX.Y.Z" production --tag 1.2
}

@test "every argument error is logged and prints the log path" {
    assert_usage_error "unknown command: deploy" deploy 35
    assert_usage_error "not a number: abc" staging abc
    assert_usage_error "usage: deploy.sh staging <issue-id>" staging
    assert_usage_error "--pr needs a value" check 35 --pr
    assert_usage_error "unknown option: --bogus" staging 35 --bogus
}

@test "a first argument outside [a-z-] is logged as none" {
    deploy 'Staging/../x' 35
    assert_failure 2
    assert_output_contains "unknown command: Staging/../x"
    assert_logged none "unknown command: Staging/../x"
    deploy ''
    assert_failure 2
    assert_logged none "deploy.sh check <issue-id>"
    ! compgen -G "$HOME/.local/state/claude-runs/footy-deploy-Staging*" >/dev/null
}

@test "the header names every tool the script needs" {
    run grep -E '^# Needs .*gh.*jq.*curl.*python3' "$SCRIPT"
    assert_success
}
