# shellcheck shell=bash
# status, output and lines are set by bats' run.
# shellcheck disable=SC2154
#
# Shared fixtures for the bats files in deploy/tests/. Use from a .bats file:
#
#   load helpers                     # defines setup() as helpers_setup
#
#   setup() {                        # or, when the file needs more setup, its own setup() calling it first
#       helpers_setup
#       ...
#   }
#
# helpers_setup gives every test:
#   REPO_ROOT   the repository (read-only in the container, /repo; not a git repository there when the
#               checkout is a worktree, so build fixture repos from its files instead)
#   HOME        an empty temp dir (also the cwd); git reads $GIT_CONFIG_GLOBAL, a file outside it
#   STUB_BIN    a temp dir first on PATH with the stubs docker, curl, sleep, ssh and gh
#   STUB_LOG    a temp dir with what the stubs saw: $STUB_LOG/<cmd>.log, one line ("$*") per call
#   GIT_AUTHOR_*/GIT_COMMITTER_*  a fixed identity, so tests can commit
#
# A stub logs its argv, then prints its output and exits with its code. By default that is no output and exit 0.
# Per test:
#   stub_output <cmd> <text>             print <text> (and a newline) on every call
#   stub_exit <cmd> <code>               exit with <code> on every call
#   stub_when <cmd> <glob> <code> [text] calls whose "$*" matches the bash glob <glob> (e.g. '*migrate --force*')
#                                        print [text] and exit <code>; the first matching rule wins, rules are
#                                        checked before stub_output/stub_exit
#   stub_capture_stdin <cmd>             save each call's stdin to $STUB_LOG/<cmd>.stdin.<n> (n = 1, 2, ...);
#                                        without it the stub never reads stdin
#   stub_reset <cmd>                     drop the output, exit code and rules set so far (the log stays)
#   stub_add <cmd>                       create a logging stub for another command (same behaviour as above)
#   stub_calls <cmd>                     print the logged calls (empty when there were none)
#   stub_count <cmd>                     print the number of calls
# To replace a stub with a custom script: write an executable to "$STUB_BIN/<cmd>" (it may append to
# "$STUB_LOG/<cmd>.log" itself to keep stub_calls working).
#
# Assertions (print what they got on failure):
#   assert_success / assert_failure [code]   on $status after `run`
#   assert_output_contains <text>            $output contains <text> (fixed string)
#   refute_output_contains <text>            $output does not contain <text>
#   assert_log_contains <cmd> <text>         a logged call of <cmd> contains <text>
#   refute_log_contains <cmd> <text>         no logged call of <cmd> contains <text>

REPO_ROOT="$(cd "$BATS_TEST_DIRNAME/../.." && pwd)"

helpers_setup() {
    export REPO_ROOT
    export HOME="$BATS_TEST_TMPDIR/home"
    export STUB_BIN="$BATS_TEST_TMPDIR/stub-bin"
    export STUB_LOG="$BATS_TEST_TMPDIR/stub-log"
    mkdir -p "$HOME" "$STUB_BIN" "$STUB_LOG"
    # Before any git call: /repo is not a git repository in the container when it is a worktree.
    cd "$HOME" || return 1
    export PATH="$STUB_BIN:$PATH"
    export GIT_CONFIG_GLOBAL="$BATS_TEST_TMPDIR/gitconfig"
    export GIT_CONFIG_NOSYSTEM=1
    git config --global init.defaultBranch main
    git config --global advice.detachedHead false
    export GIT_AUTHOR_NAME=test GIT_AUTHOR_EMAIL=test@example.test
    export GIT_COMMITTER_NAME=test GIT_COMMITTER_EMAIL=test@example.test
    local c
    for c in docker curl sleep ssh gh; do
        stub_add "$c"
    done
}

setup() {
    helpers_setup
}

stub_add() {
    local cmd="$1"
    cat > "$STUB_BIN/$cmd" <<'STUB'
#!/bin/bash
name="${0##*/}"
printf '%s\n' "$*" >> "$STUB_LOG/$name.log"
if [ -e "$STUB_LOG/$name.capture" ]; then
    n=$(( $(cat "$STUB_LOG/$name.capture") + 1 ))
    printf '%s' "$n" > "$STUB_LOG/$name.capture"
    cat > "$STUB_LOG/$name.stdin.$n"
fi
rules="$STUB_LOG/$name.rules"
if [ -d "$rules" ]; then
    for r in $(cd "$rules" && ls | sed -n 's/\.glob$//p' | sort -n); do
        glob="$(cat "$rules/$r.glob")"
        # shellcheck disable=SC2053
        if [[ "$*" == $glob ]]; then
            [ -e "$rules/$r.out" ] && cat "$rules/$r.out"
            exit "$(cat "$rules/$r.exit")"
        fi
    done
fi
[ -e "$STUB_LOG/$name.out" ] && cat "$STUB_LOG/$name.out"
exit "$(cat "$STUB_LOG/$name.exit" 2>/dev/null || echo 0)"
STUB
    chmod +x "$STUB_BIN/$cmd"
}

stub_output() { printf '%s\n' "$2" > "$STUB_LOG/$1.out"; }
stub_exit() { printf '%s' "$2" > "$STUB_LOG/$1.exit"; }
stub_capture_stdin() { [ -e "$STUB_LOG/$1.capture" ] || printf '0' > "$STUB_LOG/$1.capture"; }

stub_when() {
    local cmd="$1" glob="$2" code="$3" dir n
    dir="$STUB_LOG/$cmd.rules"
    mkdir -p "$dir"
    n=$(( $(find "$dir" -name '*.glob' | wc -l) + 1 ))
    printf '%s' "$glob" > "$dir/$n.glob"
    printf '%s' "$code" > "$dir/$n.exit"
    [ $# -lt 4 ] || printf '%s\n' "$4" > "$dir/$n.out"
}

stub_reset() { rm -rf "$STUB_LOG/$1.out" "$STUB_LOG/$1.exit" "$STUB_LOG/$1.rules"; }

stub_calls() { cat "$STUB_LOG/$1.log" 2>/dev/null || true; }
stub_count() { stub_calls "$1" | wc -l | tr -d ' '; }

assert_success() {
    [ "$status" -eq 0 ] && return 0
    printf 'expected exit 0, got %s; output:\n%s\n' "$status" "$output" >&2
    return 1
}

assert_failure() {
    if [ $# -eq 0 ]; then
        [ "$status" -ne 0 ] && return 0
    else
        [ "$status" -eq "$1" ] && return 0
    fi
    printf 'expected exit %s, got %s; output:\n%s\n' "${1:-non-zero}" "$status" "$output" >&2
    return 1
}

assert_output_contains() {
    [[ "$output" == *"$1"* ]] && return 0
    printf 'output does not contain: %s\noutput:\n%s\n' "$1" "$output" >&2
    return 1
}

refute_output_contains() {
    [[ "$output" != *"$1"* ]] && return 0
    printf 'output contains: %s\noutput:\n%s\n' "$1" "$output" >&2
    return 1
}

assert_log_contains() {
    stub_calls "$1" | grep -qF -- "$2" && return 0
    printf '%s was not called with: %s\ncalls:\n%s\n' "$1" "$2" "$(stub_calls "$1")" >&2
    return 1
}

refute_log_contains() {
    ! stub_calls "$1" | grep -qF -- "$2" && return 0
    printf '%s was called with: %s\ncalls:\n%s\n' "$1" "$2" "$(stub_calls "$1" | grep -F -- "$2")" >&2
    return 1
}
