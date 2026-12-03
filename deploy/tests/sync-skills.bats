#!/usr/bin/env bats
#
# .claude/skills/footy-deploy/scripts/sync-skills.sh (the post-deploy step of deploy.sh) against a fixture: a bare
# origin repository, a main checkout holding the script and a .claude/skills/install.sh stub, and a second clone that
# pushes the deployed commit. The stub logs "<args> | head=<sha of the main checkout>" to $STUB_LOG/install.log and
# exits with the number in $STUB_LOG/install.exit, or $STUB_LOG/check.exit for --check (default 0).

load helpers

setup() {
    helpers_setup
    ORIGIN="$BATS_TEST_TMPDIR/origin.git"
    ROOT="$BATS_TEST_TMPDIR/footy"
    OTHER="$BATS_TEST_TMPDIR/other"
    SCRIPT="$ROOT/.claude/skills/footy-deploy/scripts/sync-skills.sh"
    git init -q --bare "$ORIGIN"
    git init -q "$ROOT"
    mkdir -p "$ROOT/.claude/skills/footy-deploy/scripts" "$ROOT/.claude/agents"
    cp "$REPO_ROOT/.claude/skills/footy-deploy/scripts/sync-skills.sh" "$ROOT/.claude/skills/footy-deploy/scripts/"
    cat > "$ROOT/.claude/skills/install.sh" <<STUB
#!/bin/bash
printf '%s | head=%s\n' "\$*" "\$(git -C "$ROOT" rev-parse HEAD)" >> "$STUB_LOG/install.log"
echo "install stub \$*"
if [ "\${1:-}" = --check ]; then exit "\$(cat "$STUB_LOG/check.exit" 2>/dev/null || echo 0)"; fi
exit "\$(cat "$STUB_LOG/install.exit" 2>/dev/null || echo 0)"
STUB
    echo app > "$ROOT/app.txt"
    git -C "$ROOT" add -A
    git -C "$ROOT" commit -q -m base
    git -C "$ROOT" remote add origin "$ORIGIN"
    git -C "$ROOT" push -q origin main
    OLD_SHA="$(git -C "$ROOT" rev-parse HEAD)"
    git clone -q "$ORIGIN" "$OTHER"
}

# ship <path>: commits a change of <path> in the second clone and pushes it to origin's main; SHA is that commit.
ship() {
    mkdir -p "$OTHER/$(dirname "$1")"
    echo "change of $1" >> "$OTHER/$1"
    git -C "$OTHER" add -A
    git -C "$OTHER" commit -q -m "change $1"
    git -C "$OTHER" push -q origin main
    SHA="$(git -C "$OTHER" rev-parse HEAD)"
}
sync_skills() { run bash "$SCRIPT" "$@" </dev/null; }
head_of_root() { git -C "$ROOT" rev-parse HEAD; }
installs() { sed 's/ | head=.*//' "$STUB_LOG/install.log" 2>/dev/null || true; }
last_line() { grep '^skills  ' <<<"$output" | tail -n 1; }
refute_install() { [ ! -e "$STUB_LOG/install.log" ] || { cat "$STUB_LOG/install.log" >&2; false; }; }

@test "a shipped skill change: main is fast-forwarded, then install and check run on it" {
    ship .claude/skills/footy-deploy/SKILL.md
    sync_skills "$SHA"
    assert_success
    [ "$(head_of_root)" = "$SHA" ]
    [ "$(installs)" = "$(printf '\n--check')" ]
    [ "$(grep -c "head=$SHA$" "$STUB_LOG/install.log")" = 2 ]
    [ "$(last_line)" = "skills  done: main at ${SHA:0:12}, skills installed and checked; running sessions keep the old skill text until restarted, the scripts changed at once" ]
}

@test "a shipped agent change counts as a skill change" {
    ship .claude/agents/footy-coder.md
    sync_skills "$SHA"
    assert_success
    [ "$(head_of_root)" = "$SHA" ]
}

@test "without a sha: skill changes main has not pulled yet are pulled and installed" {
    ship .claude/skills/footy-deploy/SKILL.md
    sync_skills
    assert_success
    [ "$(head_of_root)" = "$SHA" ]
    [ "$(installs)" = "$(printf '\n--check')" ]
}

@test "no skill change: nothing is pulled or installed" {
    ship app.txt
    sync_skills "$SHA"
    assert_success
    [ "$(head_of_root)" = "$OLD_SHA" ]
    refute_install
    [ "$(last_line)" = "skills  unchanged: nothing to pull or reinstall" ]
}

@test "the shipped commit changed skills and main already has it: install and check still run" {
    ship .claude/skills/footy-deploy/SKILL.md
    git -C "$ROOT" pull -q --ff-only origin main
    sync_skills "$SHA"
    assert_success
    [ "$(installs)" = "$(printf '\n--check')" ]
}

@test "main checkout on another branch: left alone, exit 1" {
    ship .claude/skills/footy-deploy/SKILL.md
    git -C "$ROOT" checkout -q -b work
    sync_skills "$SHA"
    assert_failure 1
    [ "$(head_of_root)" = "$OLD_SHA" ]
    [ "$(git -C "$ROOT" symbolic-ref --short HEAD)" = work ]
    refute_install
    assert_output_contains "skills  FAIL: $ROOT is on work, not main: nothing was pulled or installed"
}

@test "local change in the way of the fast-forward: kept, nothing installed, exit 1" {
    ship app.txt
    ship .claude/skills/footy-deploy/SKILL.md
    echo mine > "$ROOT/app.txt"
    sync_skills "$SHA"
    assert_failure 1
    [ "$(head_of_root)" = "$OLD_SHA" ]
    [ "$(cat "$ROOT/app.txt")" = mine ]
    [ -z "$(git -C "$ROOT" stash list)" ]
    refute_install
    assert_output_contains "skills  FAIL: $ROOT cannot be fast-forwarded to origin/main: nothing was installed"
}

@test "an uncommitted file the pull does not touch stays and the skills are installed" {
    ship .claude/skills/footy-deploy/SKILL.md
    echo mine > "$ROOT/app.txt"
    sync_skills "$SHA"
    assert_success
    [ "$(cat "$ROOT/app.txt")" = mine ]
    [ "$(head_of_root)" = "$SHA" ]
}

@test "merge.autoStash set: a local change in the way is still not stashed" {
    ship app.txt
    ship .claude/skills/footy-deploy/SKILL.md
    git -C "$ROOT" config merge.autoStash true
    echo mine > "$ROOT/app.txt"
    sync_skills "$SHA"
    assert_failure 1
    [ "$(head_of_root)" = "$OLD_SHA" ]
    [ "$(cat "$ROOT/app.txt")" = mine ]
    [ -z "$(git -C "$ROOT" stash list)" ]
    refute_install
}

@test "after a failed check a later run without a skill change installs again, until one passes" {
    ship .claude/skills/footy-deploy/SKILL.md
    printf '1' > "$STUB_LOG/check.exit"
    sync_skills
    assert_failure 1
    rm "$STUB_LOG/check.exit" "$STUB_LOG/install.log"
    sync_skills
    assert_success
    [ "$(installs)" = "$(printf '\n--check')" ]
    rm "$STUB_LOG/install.log"
    sync_skills
    assert_success
    refute_install
}

@test "after a refused checkout a pull by hand does not lose the install" {
    ship .claude/skills/footy-deploy/SKILL.md
    git -C "$ROOT" checkout -q -b work
    sync_skills
    assert_failure 1
    git -C "$ROOT" checkout -q main
    git -C "$ROOT" pull -q --ff-only origin main
    sync_skills
    assert_success
    [ "$(installs)" = "$(printf '\n--check')" ]
}

@test "the pull also moved files outside the skills: said, with the count" {
    ship app.txt
    ship .claude/skills/footy-deploy/SKILL.md
    sync_skills "$SHA"
    assert_success
    assert_output_contains "skills  note: the pull also changed 1 file(s) outside .claude/; the local app stack was not rebuilt or migrated"
}

@test "a pull of skill files only: no note" {
    ship .claude/skills/footy-deploy/SKILL.md
    sync_skills "$SHA"
    assert_success
    refute_output_contains "skills  note:"
}

@test "an ignored file in the way is not overwritten" {
    ship local.env
    ship .claude/skills/footy-deploy/SKILL.md
    echo local.env >> "$ROOT/.git/info/exclude"
    echo mine > "$ROOT/local.env"
    sync_skills "$SHA"
    assert_failure 1
    [ "$(cat "$ROOT/local.env")" = mine ]
    [ "$(head_of_root)" = "$OLD_SHA" ]
    refute_install
}

@test "a release suite is running: nothing is pulled, the next run does it" {
    ship .claude/skills/footy-deploy/SKILL.md
    mkdir -p "$ROOT-worktrees/.stacks"
    flock "$ROOT-worktrees/.stacks/release-gate.lock" /bin/sleep 30 3>&- &
    holder=$!
    until ! flock -n "$ROOT-worktrees/.stacks/release-gate.lock" true; do /bin/sleep 0.1; done
    sync_skills "$SHA"
    assert_failure 1
    [ "$(head_of_root)" = "$OLD_SHA" ]
    refute_install
    assert_output_contains "skills  FAIL: a release suite is running (it holds $ROOT-worktrees/.stacks/release-gate.lock): nothing was pulled or installed"
    pkill -P "$holder" || true
    wait "$holder" || true
    sync_skills
    assert_success
    [ "$(head_of_root)" = "$SHA" ]
}

@test "after a failed fetch a pull by hand does not lose the install" {
    ship .claude/skills/footy-deploy/SKILL.md
    git -C "$ROOT" remote set-url origin "$BATS_TEST_TMPDIR/nowhere.git"
    sync_skills
    assert_failure 1
    git -C "$ROOT" remote set-url origin "$ORIGIN"
    git -C "$ROOT" pull -q --ff-only origin main
    sync_skills
    assert_success
    [ "$(installs)" = "$(printf '\n--check')" ]
}

@test "diverged main: not merged, exit 1" {
    ship .claude/skills/footy-deploy/SKILL.md
    git -C "$ROOT" commit -q --allow-empty -m local
    local_head="$(head_of_root)"
    sync_skills "$SHA"
    assert_failure 1
    [ "$(head_of_root)" = "$local_head" ]
    refute_install
}

@test "a failing check: exit 1" {
    ship .claude/skills/footy-deploy/SKILL.md
    printf '1' > "$STUB_LOG/check.exit"
    sync_skills "$SHA"
    assert_failure 1
    assert_output_contains "skills  FAIL: install.sh --check failed; main at ${SHA:0:12}"
}

@test "a failed fetch: exit 1" {
    git -C "$ROOT" remote set-url origin "$BATS_TEST_TMPDIR/nowhere.git"
    sync_skills
    assert_failure 1
    assert_output_contains "skills  FAIL: could not fetch origin/main"
}

@test "a sha that is not in the repository: exit 1" {
    sync_skills 0123456789012345678901234567890123456789
    assert_failure 1
    assert_output_contains "skills  FAIL: could not read the changes of 012345678901"
}

@test "usage: a second argument or something that is not a sha: exit 2" {
    sync_skills a b
    assert_failure 2
    sync_skills main
    assert_failure 2
    assert_output_contains "log: "
    refute_output_contains "skills  FAIL"
    refute_install
}
