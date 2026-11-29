#!/usr/bin/env bats
# deploy/deploy.sh, the manual SSH wrapper around deploy/server-deploy.sh, with ssh stubbed (helpers.bash).

load helpers

SCRIPT="$REPO_ROOT/deploy/deploy.sh"

setup() {
    helpers_setup
    stub_capture_stdin ssh
}

wrapper() {
    run bash "$SCRIPT" "$@"
}

# The remote command of the one ssh call: everything after the host.
ssh_call() { stub_calls ssh | head -n 1; }

@test "missing --env exits 1 with a message" {
    wrapper --ref main
    assert_failure 1
    assert_output_contains "--env staging|production is required"
    [ "$(stub_count ssh)" = 0 ]
}

@test "an unknown argument exits 1 with a message" {
    wrapper --env staging --bogus
    assert_failure 1
    assert_output_contains "unknown argument: --bogus"
    [ "$(stub_count ssh)" = 0 ]
}

@test "--branch is gone: it is --ref now" {
    wrapper --env staging --branch main
    assert_failure 1
    assert_output_contains "unknown argument: --branch"
}

@test "--help exits 0 and prints the header" {
    wrapper --help
    assert_success
    assert_output_contains "deploy.sh --env staging|production"
    assert_output_contains "--ref"
    assert_output_contains "--dry-run"
    [ "$(stub_count ssh)" = 0 ]
}

@test "staging defaults: home-server, main, the SSH remote, server-deploy.sh on stdin" {
    wrapper --env staging
    assert_success
    [ "$(stub_count ssh)" = 1 ]
    call="$(ssh_call)"
    [[ "$call" == "-o BatchMode=yes home-server "* ]] || { echo "$call"; false; }
    [[ "$call" != *" -l "* ]] || { echo "$call"; false; }
    [[ "$call" == *"--env staging --ref main --dir Projects/footy-knowledge --repo git@github.com:abekarovski/footy-knowledge.git </dev/null"* ]] \
        || { echo "$call"; false; }
    [[ "$call" != *"--domain"* ]] || { echo "$call"; false; }
    cmp "$STUB_LOG/ssh.stdin.1" "$REPO_ROOT/deploy/server-deploy.sh"
}

@test "production defaults: footy-live-server, no -l, the https remote, no --ref" {
    wrapper --env production
    assert_success
    call="$(ssh_call)"
    [[ "$call" == "-o BatchMode=yes footy-live-server "* ]] || { echo "$call"; false; }
    [[ "$call" != *" -l "* ]] || { echo "$call"; false; }
    [[ "$call" == *"--env production --dir footy-knowledge --repo https://github.com/abekarovski/footy-knowledge.git </dev/null"* ]] \
        || { echo "$call"; false; }
    [[ "$call" != *"--ref"* ]] || { echo "$call"; false; }
    cmp "$STUB_LOG/ssh.stdin.1" "$REPO_ROOT/deploy/server-deploy.sh"
}

@test "--ref, --dry-run, --domain, --dir and --repo pass through" {
    wrapper --env production --ref v1.2.3 --dry-run --domain other.test --dir apps/fk --repo https://example.test/r.git
    assert_success
    call="$(ssh_call)"
    [[ "$call" == *"--env production --ref v1.2.3 --dir apps/fk --repo https://example.test/r.git --domain other.test --dry-run </dev/null"* ]] \
        || { echo "$call"; false; }
}

@test "--host and --ssh-user pick the login" {
    wrapper --env staging --host other-host --ssh-user someone
    assert_success
    call="$(ssh_call)"
    [[ "$call" == "-o BatchMode=yes -l someone other-host "* ]] || { echo "$call"; false; }
}

@test "the script runs from a temp file that is removed afterwards" {
    wrapper --env staging
    assert_success
    call="$(ssh_call)"
    [[ "$call" == *'f="$(mktemp)"'* ]] || { echo "$call"; false; }
    [[ "$call" == *'cat > "$f"'* ]] || { echo "$call"; false; }
    [[ "$call" == *'rm -f'* ]] || { echo "$call"; false; }
}

@test "an ssh failure propagates its exit code" {
    stub_exit ssh 7
    wrapper --env staging
    assert_failure 7
    refute_output_contains "deployed"
}

@test "a run writes its output to ~/.local/state/claude-runs/deploy-<time>.log and prints the path" {
    stub_output ssh "server says hello"
    wrapper --env staging
    assert_success
    local logs
    logs=("$HOME"/.local/state/claude-runs/deploy-*.log)
    [ "${#logs[@]}" = 1 ] && [ -f "${logs[0]}" ] || { ls -la "$HOME/.local/state/claude-runs" 2>&1; false; }
    assert_output_contains "log: ${logs[0]}"
    grep -qF "server says hello" "${logs[0]}"
    grep -qF "deploy (staging)" "${logs[0]}"
    grep -qF "deployed (staging) to home-server" "${logs[0]}"
}

@test "a failed run also prints the log path and keeps the exit code" {
    stub_exit ssh 7
    wrapper --env staging
    assert_failure 7
    local logs
    logs=("$HOME"/.local/state/claude-runs/deploy-*.log)
    [ -f "${logs[0]}" ]
    assert_output_contains "log: ${logs[0]}"
}

@test "--help and argument errors write no log" {
    wrapper --help
    assert_success
    wrapper --env staging --bogus
    assert_failure 1
    wrapper --ref main
    assert_failure 1
    [ ! -e "$HOME/.local/state/claude-runs" ]
}
