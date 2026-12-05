#!/usr/bin/env bats
#
# .claude/skills/footy-deploy/scripts/full-suite.sh (the production gate of deploy.sh) against a fixture: a bare origin
# repository, a main checkout built from the repository's files (/repo is not a usable git repository in the container)
# holding the script and a _shared/issue-stack.sh stub, and a second clone that pushes the commit under test, which the
# main checkout does not have. The stub logs "<command> <worktree> <port> <args> | head=<sha of the worktree or absent>"
# to $STUB_LOG/stack.log and exits with the number in $STUB_LOG/stack.<command>.exit (default 0). When
# $STUB_LOG/e2e.sleep exists, its e2e creates $STUB_LOG/e2e.started and then sleeps for a minute. No Docker runs.

load helpers

setup() {
    helpers_setup
    ORIGIN="$BATS_TEST_TMPDIR/origin.git"
    ROOT="$BATS_TEST_TMPDIR/footy"
    WTS="$ROOT-worktrees"
    WT="$WTS/release-gate"
    SCRIPT="$ROOT/.claude/skills/footy-deploy/scripts/full-suite.sh"
    git init -q --bare "$ORIGIN"
    git init -q "$ROOT"
    mkdir -p "$ROOT/.claude/skills/footy-deploy/scripts" "$ROOT/.claude/skills/_shared" "$ROOT/docker/compose"
    cp "$REPO_ROOT/.claude/skills/footy-deploy/scripts/full-suite.sh" "$ROOT/.claude/skills/footy-deploy/scripts/"
    : > "$ROOT/docker/compose/docker-compose.local.yml"
    cat > "$ROOT/.claude/skills/_shared/issue-stack.sh" <<EOF
#!/bin/bash
head="\$(git -C "\$2" rev-parse HEAD 2>/dev/null || echo absent)"
printf '%s | head=%s\n' "\$*" "\$head" >> "$STUB_LOG/stack.log"
echo "stack stub \$1"
if [ "\$1" = e2e ] && [ -e "$STUB_LOG/e2e.sleep" ]; then touch "$STUB_LOG/e2e.started"; exec /bin/sleep 60; fi
exit "\$(cat "$STUB_LOG/stack.\$1.exit" 2>/dev/null || echo 0)"
EOF
    git -C "$ROOT" add -A
    git -C "$ROOT" commit -q -m base
    git -C "$ROOT" remote add origin "$ORIGIN"
    git -C "$ROOT" push -q origin main
    OLD_SHA="$(git -C "$ROOT" rev-parse HEAD)"
    # The commit under test exists on origin only.
    git clone -q "$ORIGIN" "$BATS_TEST_TMPDIR/other"
    echo change > "$BATS_TEST_TMPDIR/other/changed.txt"
    git -C "$BATS_TEST_TMPDIR/other" add -A
    git -C "$BATS_TEST_TMPDIR/other" commit -q -m under-test
    git -C "$BATS_TEST_TMPDIR/other" push -q origin main
    SHA="$(git -C "$BATS_TEST_TMPDIR/other" rev-parse HEAD)"
}

teardown() {
    [ -z "${holder:-}" ] || kill "$holder" 2>/dev/null || true
    [ -z "${runner:-}" ] || kill -KILL "$runner" 2>/dev/null || true
}

suite() { run bash "$SCRIPT" "$@" </dev/null; }

# stack_calls: the stub's log, without the " | head=..." tail.
stack_calls() { sed 's/ | head=.*//' "$STUB_LOG/stack.log" 2>/dev/null || true; }
stack_log() { cat "$STUB_LOG/stack.log" 2>/dev/null || true; }
stack_exit() { printf '%s' "$2" > "$STUB_LOG/stack.$1.exit"; }
last_output_line() { printf '%s\n' "$output" | tail -n 1; }

@test "pass: up, checks and e2e without arguments on the release-gate worktree at the sha, then the cleanup" {
    suite "$SHA"
    assert_success
    [ "$(stack_calls)" = "$(printf 'up %s 30000\nchecks %s 30000\ne2e %s 30000\ndown %s 30000' "$WT" "$WT" "$WT" "$WT")" ]
    # Every call saw the worktree at the sha; `down` ran before the worktree was removed.
    [ "$(stack_log | grep -c "head=$SHA$")" = 4 ]
    [ ! -e "$WT" ]
    ! git -C "$ROOT" worktree list | grep -q release-gate
    [ "$(last_output_line)" = "suite   pass ${SHA:0:12}" ]
}

@test "pass: prints a start and an end time for every step" {
    suite "$SHA"
    assert_success
    for step in up checks e2e; do
        printf '%s\n' "$output" | grep -Eq "^step    $step start [0-9]{4}-[0-9]{2}-[0-9]{2}T"
        printf '%s\n' "$output" | grep -Eq "^step    $step end [0-9]{4}-[0-9]{2}-[0-9]{2}T[^ ]* exit=0$"
    done
}

@test "checks fails: e2e does not run, the stack is stopped, the worktree is kept, the removal command is printed, exit 1" {
    stack_exit checks 1
    suite "$SHA"
    assert_failure 1
    [ "$(stack_calls)" = "$(printf 'up %s 30000\nchecks %s 30000\ndown %s 30000' "$WT" "$WT" "$WT")" ]
    [ -d "$WT" ]
    assert_output_contains "suite   e2e not run: checks failed"
    assert_output_contains "suite   worktree kept: $WT"
    assert_output_contains "git -C $ROOT worktree remove --force $WT"
    ! printf '%s\n' "$output" | grep -q "issue-stack.sh down"
    [ "$(last_output_line)" = "suite   FAIL ${SHA:0:12}: checks failed" ]
}

@test "e2e fails: the stack is stopped, the worktree is kept, exit 1" {
    stack_exit e2e 1
    suite "$SHA"
    assert_failure 1
    [ "$(stack_calls)" = "$(printf 'up %s 30000\nchecks %s 30000\ne2e %s 30000\ndown %s 30000' "$WT" "$WT" "$WT" "$WT")" ]
    [ -d "$WT" ]
    assert_output_contains "git -C $ROOT worktree remove --force $WT"
    assert_output_contains "$WT/src/storage/e2e/report/index.html"
    [ "$(last_output_line)" = "suite   FAIL ${SHA:0:12}: e2e failed" ]
}

@test "up fails: checks and e2e do not run, the stack is stopped, the worktree is kept, exit 1" {
    stack_exit up 1
    suite "$SHA"
    assert_failure 1
    [ "$(stack_calls)" = "$(printf 'up %s 30000\ndown %s 30000' "$WT" "$WT")" ]
    [ -d "$WT" ]
    [ "$(last_output_line)" = "suite   FAIL ${SHA:0:12}: up failed" ]
}

@test "a failed run whose down fails too: warns, keeps the worktree, still ends with the FAIL line and exit 1" {
    stack_exit e2e 1
    stack_exit down 1
    suite "$SHA"
    assert_failure 1
    assert_output_contains "WARN    issue-stack.sh down failed"
    [ -d "$WT" ]
    [ "$(last_output_line)" = "suite   FAIL ${SHA:0:12}: e2e failed" ]
}

@test "a pass whose down fails: warns, removes the worktree, passes" {
    stack_exit down 1
    suite "$SHA"
    assert_success
    assert_output_contains "WARN    issue-stack.sh down failed"
    [ ! -e "$WT" ]
    [ "$(last_output_line)" = "suite   pass ${SHA:0:12}" ]
}

@test "a sha the repository does not have: exit 2, no stack call, no worktree" {
    suite aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa
    assert_failure 2
    [ ! -e "$STUB_LOG/stack.log" ]
    [ ! -e "$WT" ]
    assert_output_contains "aaaaaaaaaaaa"
}

@test "no argument, a second argument or a name that is not a hex sha: exit 2, no stack call" {
    suite
    assert_failure 2
    suite "$SHA" extra
    assert_failure 2
    suite main
    assert_failure 2
    suite "--bogus"
    assert_failure 2
    [ ! -e "$STUB_LOG/stack.log" ]
}

@test "--help prints the header and exits 0" {
    suite --help
    assert_success
    assert_output_contains "full-suite.sh"
    assert_output_contains "Usage"
    assert_output_contains "browser smoke set with the bundle budget checks"
    [ ! -e "$STUB_LOG/stack.log" ]
}

@test "a missing issue-stack.sh: exit 2" {
    rm "$ROOT/.claude/skills/_shared/issue-stack.sh"
    suite "$SHA"
    assert_failure 2
    [ ! -e "$WT" ]
}

@test "a leftover release-gate worktree: its stack is stopped and the worktree removed before the new one is made" {
    git -C "$ROOT" worktree add -q --detach "$WT" "$OLD_SHA"
    echo "leftover" > "$WT/leftover.txt"
    suite "$SHA"
    assert_success
    [ "$(stack_log | sed -n 1p)" = "down $WT 30000 | head=$OLD_SHA" ]
    [ "$(stack_log | sed -n 2p)" = "up $WT 30000 | head=$SHA" ]
    [ ! -e "$WT" ]
}

@test "a leftover worktree directory git does not know: removed, the run goes on" {
    mkdir -p "$WT"
    echo stale > "$WT/stale.txt"
    suite "$SHA"
    assert_success
    [ "$(stack_log | grep -c "head=$SHA$")" = 4 ]
    [ ! -e "$WT" ]
}

@test "the main checkout keeps its HEAD, branch, working tree and local refs" {
    git -C "$ROOT" branch other-branch
    refs_before="$(git -C "$ROOT" for-each-ref refs/heads)"
    head_before="$(git -C "$ROOT" rev-parse HEAD)"
    suite "$SHA"
    assert_success
    [ "$(git -C "$ROOT" rev-parse HEAD)" = "$head_before" ]
    [ "$(git -C "$ROOT" symbolic-ref HEAD)" = refs/heads/main ]
    [ "$(git -C "$ROOT" for-each-ref refs/heads)" = "$refs_before" ]
    [ -z "$(git -C "$ROOT" status --porcelain)" ]
    [ ! -e "$ROOT/changed.txt" ]
}

@test "the same holds after a failed run" {
    stack_exit e2e 1
    head_before="$(git -C "$ROOT" rev-parse HEAD)"
    suite "$SHA"
    assert_failure 1
    [ "$(git -C "$ROOT" rev-parse HEAD)" = "$head_before" ]
    [ -z "$(git -C "$ROOT" status --porcelain)" ]
}

@test "a run after a failed run clears the kept worktree first" {
    stack_exit checks 1
    suite "$SHA"
    assert_failure 1
    rm -f "$STUB_LOG/stack.log" "$STUB_LOG/stack.checks.exit"
    suite "$SHA"
    assert_success
    [ "$(stack_calls | head -n 1)" = "down $WT 30000" ]
    [ "$(stack_calls | tail -n 1)" = "down $WT 30000" ]
    [ ! -e "$WT" ]
}

@test "an abbreviated sha is resolved and the last line names its first 12 characters" {
    suite "${SHA:0:9}"
    assert_success
    [ "$(last_output_line)" = "suite   pass ${SHA:0:12}" ]
    [ "$(stack_log | grep -c "head=$SHA$")" = 4 ]
}

@test "writes its own log and prints the path first" {
    suite "$SHA"
    assert_success
    logs=("$HOME"/.local/state/claude-runs/footy-suite-*.log)
    [ "${#logs[@]}" = 1 ] && [ -f "${logs[0]}" ]
    assert_output_contains "log     ${logs[0]}"
    grep -qF "suite   pass ${SHA:0:12}" "${logs[0]}"
}

# wait_for <file>: up to 10 s for the file to exist (the sleep stub of helpers does not sleep, so /bin/sleep).
wait_for() {
    local i
    for i in $(seq 1 100); do [ -e "$1" ] && return 0; /bin/sleep 0.1; done
    return 1
}

@test "a second run while another holds the release-gate lock: exit 2, nothing started, the live worktree untouched" {
    mkdir -p "$WTS/.stacks"
    git -C "$ROOT" worktree add -q --detach "$WT" "$OLD_SHA"
    echo live > "$WT/live.txt"
    flock -F "$WTS/.stacks/release-gate.lock" /bin/sleep 60 &
    holder=$!
    wait_for "$WTS/.stacks/release-gate.lock"
    suite "$SHA"
    assert_failure 2
    assert_output_contains "suite   another full-suite.sh run holds $WTS/.stacks/release-gate.lock; nothing started"
    [ ! -e "$STUB_LOG/stack.log" ]
    [ -f "$WT/live.txt" ]
}

@test "the lock is released when a run ends: the next run starts" {
    suite "$SHA"
    assert_success
    [ -f "$WTS/.stacks/release-gate.lock" ]
    suite "$SHA"
    assert_success
}

@test "a leftover state directory without a worktree: the stack is stopped before the run starts" {
    mkdir -p "$WTS/.stacks/footy-30000"
    [ ! -e "$WT" ]
    suite "$SHA"
    assert_success
    [ "$(stack_calls | sed -n 1p)" = "down $WT 30000" ]
    [ "$(stack_calls | sed -n 2p)" = "up $WT 30000" ]
    [ ! -e "$WT" ]
}

@test "a TERM during e2e: the stack is stopped, the worktree kept, exit 130" {
    touch "$STUB_LOG/e2e.sleep"
    bash "$SCRIPT" "$SHA" </dev/null >"$BATS_TEST_TMPDIR/term.out" 2>&1 &
    runner=$!
    wait_for "$STUB_LOG/e2e.started"
    kill -TERM "$runner"
    code=0
    wait "$runner" || code=$?
    runner=""
    [ "$code" = 130 ]
    [ "$(stack_calls | tail -n 1)" = "down $WT 30000" ]
    [ -d "$WT" ]
    grep -qxF "suite   interrupted: stack stopped, worktree kept: $WT" "$BATS_TEST_TMPDIR/term.out"
    ! grep -q "suite   pass\|suite   FAIL" "$BATS_TEST_TMPDIR/term.out"
}

@test "an INT during e2e: the stack is stopped, the worktree kept, exit 130" {
    touch "$STUB_LOG/e2e.sleep"
    # A shell starts a background job with SIGINT ignored, and an ignored signal cannot be trapped; a terminal's
    # Ctrl-C reaches the script with the default action, so the script gets that here too.
    python3 -c 'import os, signal, sys; signal.signal(signal.SIGINT, signal.SIG_DFL); os.execvp("bash", ["bash"] + sys.argv[1:])' \
        "$SCRIPT" "$SHA" </dev/null >"$BATS_TEST_TMPDIR/int.out" 2>&1 &
    runner=$!
    wait_for "$STUB_LOG/e2e.started"
    kill -INT "$runner"
    code=0
    wait "$runner" || code=$?
    runner=""
    [ "$code" = 130 ]
    [ "$(stack_calls | tail -n 1)" = "down $WT 30000" ]
    [ -d "$WT" ]
}
