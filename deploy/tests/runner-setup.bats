#!/usr/bin/env bats
#
# deploy/runner-setup.sh, run against stubs: gh answers the release, policy, token and runner calls, ssh answers
# `uname -m` and the upload, and saves every stdin. Nothing reaches GitHub or a server.

load helpers
bats_require_minimum_version 1.5.0

SCRIPT="$REPO_ROOT/deploy/runner-setup.sh"
TOKEN=FAKETOKEN-123

setup() {
    helpers_setup
    stub_capture_stdin ssh
    stub_when ssh '*uname -m*' 0 x86_64
    stub_when ssh '*cat > "$f"; printf*' 0 /tmp/tmp.fake1234
    stub_when gh '*registration-token*' 0 "$TOKEN"
    stub_when gh '*fork-pr-contributor-approval*' 0 all_external_contributors
    stub_when gh '*releases/latest*' 0 "$(releases)"
    stub_when gh '*actions/runners --jq*' 0 "$(printf '%s\t%s\t%s' footy-knowledge-staging online self-hosted,Linux,X64,staging)"
}

# The assets of a release, as the script's --jq prints them: tag, name, url, digest.
releases() {
    local base=https://github.com/actions/runner/releases/download/v2.338.2 a
    for a in osx-x64 linux-arm linux-arm64 linux-x64 win-x64; do
        printf 'v2.338.2\tactions-runner-%s-2.338.2.tar.gz\t%s/actions-runner-%s-2.338.2.tar.gz\tsha256:%s\n' \
            "$a" "$base" "$a" "$(printf '%s' "$a" | sha256sum | cut -d' ' -f1)"
    done
}

digest_of() { printf '%s' "$1" | sha256sum | cut -d' ' -f1; }

# The captured stdin that carries the remote script (the payload), or nothing.
payload_file() { grep -l '^RUNNER_NAME=' "$STUB_LOG"/ssh.stdin.* 2>/dev/null | head -n 1; }

local_log() { cat "$HOME"/.local/state/claude-runs/runner-setup-*.log; }

# Wraps the gh stub: the first runner listing (before the server part) answers as set up, the next <n> fail like a
# GitHub outage (stderr, exit 1), later ones answer as set up again.
gh_runners_fail_after_first() {
    mkdir -p "$BATS_TEST_TMPDIR/real"
    mv "$STUB_BIN/gh" "$BATS_TEST_TMPDIR/real/gh"
    cat > "$STUB_BIN/gh" <<EOF
#!/bin/bash
if [[ "\$*" == *"actions/runners --jq"* ]]; then
    n=\$(( \$(cat "$STUB_LOG/runners.count" 2>/dev/null || echo 0) + 1 ))
    printf '%s' "\$n" > "$STUB_LOG/runners.count"
    if [ "\$n" -gt 1 ] && [ "\$n" -le \$(( $1 + 1 )) ]; then
        printf '%s\n' "\$*" >> "$STUB_LOG/gh.log"
        echo 'HTTP 502: Bad Gateway (https://api.github.com/repos/abekarovski/footy-knowledge/actions/runners)' >&2
        exit 1
    fi
fi
exec "$BATS_TEST_TMPDIR/real/gh" "\$@"
EOF
    chmod +x "$STUB_BIN/gh"
}

@test "--env is required" {
    run bash "$SCRIPT" </dev/null
    assert_failure 1
    assert_output_contains "--env"
    [ "$(stub_count ssh)" = 0 ]
    [ "$(stub_count gh)" = 0 ]
}

@test "--env accepts only staging and production" {
    run bash "$SCRIPT" --env qa </dev/null
    assert_failure 1
    assert_output_contains "--env must be staging or production"
}

@test "an unknown argument exits 1" {
    run bash "$SCRIPT" --env staging --bogus </dev/null
    assert_failure 1
    assert_output_contains "unknown argument: --bogus"
}

@test "an option without its value exits 1" {
    run bash "$SCRIPT" --env staging --user </dev/null
    assert_failure 1
    assert_output_contains "--user needs a value"
}

@test "--help prints the header and exits 0" {
    run bash "$SCRIPT" --help </dev/null
    assert_success
    assert_output_contains "runner-setup.sh --env staging|production [--host H] [--admin-user U] [--user U] [--checkout D] [--name N] [--dry-run]"
    assert_output_contains "--dry-run"
    [ "$(stub_count ssh)" = 0 ]
    [ "$(stub_count gh)" = 0 ]
}

@test "--user must be a plain lowercase name and not root" {
    local bad
    for bad in Deploy 'de ploy' 'deploy;id' '-x' '' '1deploy' 'root'; do
        run bash "$SCRIPT" --env production --user "$bad" </dev/null
        assert_failure 1
        assert_output_contains "--user"
    done
    [ "$(stub_count ssh)" = 0 ]
    [ "$(stub_count gh)" = 0 ]
}

@test "--host, --admin-user and --name are validated" {
    run bash "$SCRIPT" --env staging --host '-oProxyCommand=x' </dev/null
    assert_failure 1
    assert_output_contains "--host"
    run bash "$SCRIPT" --env staging --admin-user 'a b' </dev/null
    assert_failure 1
    assert_output_contains "--admin-user"
    run bash "$SCRIPT" --env staging --name 'a b' </dev/null
    assert_failure 1
    assert_output_contains "--name"
    [ "$(stub_count ssh)" = 0 ]
}

@test "--dry-run never asks for a registration token, never uses sudo or a tty" {
    run bash "$SCRIPT" --env staging --dry-run </dev/null
    assert_success
    refute_log_contains gh "registration-token"
    refute_log_contains gh "POST"
    refute_log_contains ssh "sudo"
    refute_log_contains ssh " -t "
    [ -n "$(payload_file)" ]
    grep -qx "TOKEN=''" "$(payload_file)"
    grep -qx "DRY_RUN=yes" "$(payload_file)"
}

@test "the token is only in the uploaded payload: never in ssh argv, stdout, stderr or the local log" {
    run bash "$SCRIPT" --env staging </dev/null
    assert_success
    assert_log_contains gh "-X POST repos/abekarovski/footy-knowledge/actions/runners/registration-token"
    refute_log_contains ssh "$TOKEN"
    refute_output_contains "$TOKEN"
    run local_log
    assert_success
    refute_output_contains "$TOKEN"
    grep -qxF "TOKEN=$TOKEN" "$(payload_file)"
    # the payload went up over a non-tty session, the run is a separate one with a tty and sudo
    assert_log_contains ssh "-o BatchMode=yes home-server"
    assert_log_contains ssh "-t home-server"
    assert_log_contains ssh "sudo bash /tmp/tmp.fake1234"
    assert_log_contains ssh "rm -f /tmp/tmp.fake1234"
}

@test "the token is also kept out of stderr" {
    run --separate-stderr bash "$SCRIPT" --env staging </dev/null
    assert_success
    [[ "$stderr" != *"$TOKEN"* ]]
    [[ "$output" != *"$TOKEN"* ]]
}

@test "the release asset matches the server's uname -m and its digest is passed on" {
    # the first matching rule wins: replace setup's x86_64 answer
    rm -rf "$STUB_LOG/ssh.rules"
    stub_when ssh '*uname -m*' 0 aarch64
    stub_when ssh '*cat > "$f"; printf*' 0 /tmp/tmp.fake1234
    run bash "$SCRIPT" --env production --dry-run </dev/null
    assert_success
    assert_output_contains "actions-runner-linux-arm64-2.338.2.tar.gz"
    local p
    p="$(payload_file)"
    grep -qx "ASSET=actions-runner-linux-arm64-2.338.2.tar.gz" "$p"
    grep -qx "ASSET_URL=https://github.com/actions/runner/releases/download/v2.338.2/actions-runner-linux-arm64-2.338.2.tar.gz" "$p"
    grep -qx "SHA256=$(digest_of linux-arm64)" "$p"
    grep -qx "RUNNER_TAG=v2.338.2" "$p"
}

@test "x86_64 picks the linux-x64 asset" {
    run bash "$SCRIPT" --env staging --dry-run </dev/null
    assert_success
    grep -qx "ASSET=actions-runner-linux-x64-2.338.2.tar.gz" "$(payload_file)"
    grep -qx "SHA256=$(digest_of linux-x64)" "$(payload_file)"
}

@test "an unsupported architecture stops before anything is uploaded" {
    rm -rf "$STUB_LOG/ssh.rules"
    stub_when ssh '*uname -m*' 0 armv7l
    run bash "$SCRIPT" --env staging </dev/null
    assert_failure
    assert_output_contains "unsupported architecture: armv7l"
    [ -z "$(payload_file)" ]
    refute_log_contains gh "registration-token"
}

@test "a release without a sha256 digest stops before anything is uploaded" {
    rm -rf "$STUB_LOG/gh.rules"
    stub_when gh '*fork-pr-contributor-approval*' 0 all_external_contributors
    stub_when gh '*releases/latest*' 0 "$(printf 'v2.338.2\tactions-runner-linux-x64-2.338.2.tar.gz\thttps://github.com/actions/runner/releases/download/v2.338.2/actions-runner-linux-x64-2.338.2.tar.gz\t')"
    run bash "$SCRIPT" --env staging </dev/null
    assert_failure
    assert_output_contains "digest"
    [ -z "$(payload_file)" ]
    refute_log_contains gh "registration-token"
}

@test "staging defaults: home-server as its own user with sudo, runner user from the checkout owner" {
    run bash "$SCRIPT" --env staging </dev/null
    assert_success
    refute_log_contains ssh "-l "
    local p
    p="$(payload_file)"
    grep -qx "RUNNER_ENV=staging" "$p"
    grep -qx "RUNNER_USER=''" "$p"
    grep -qx "CHECKOUT=Projects/footy-knowledge" "$p"
    grep -qx "RUNNER_NAME=footy-knowledge-staging" "$p"
    grep -qx "RUNNER_LABEL=staging" "$p"
    grep -qx "REPO_URL=https://github.com/abekarovski/footy-knowledge" "$p"
    grep -qx "DRY_RUN=no" "$p"
}

@test "production defaults: root@footy-prod without sudo, runner user deploy" {
    rm -rf "$STUB_LOG/gh.rules"
    stub_when gh '*registration-token*' 0 "$TOKEN"
    stub_when gh '*fork-pr-contributor-approval*' 0 all_external_contributors
    stub_when gh '*releases/latest*' 0 "$(releases)"
    stub_when gh '*actions/runners --jq*' 0 "$(printf '%s\t%s\t%s' footy-knowledge-production online self-hosted,Linux,X64,production)"
    run bash "$SCRIPT" --env production </dev/null
    assert_success
    assert_log_contains ssh "-l root footy-prod"
    assert_log_contains ssh "bash /tmp/tmp.fake1234"
    refute_log_contains ssh "sudo"
    local p
    p="$(payload_file)"
    grep -qx "RUNNER_USER=deploy" "$p"
    grep -qx "CHECKOUT=footy-knowledge" "$p"
    grep -qx "RUNNER_NAME=footy-knowledge-production" "$p"
    grep -qx "RUNNER_LABEL=production" "$p"
}

@test "the options reach the server" {
    run bash "$SCRIPT" --env staging --host other --admin-user admin --user runner --checkout /srv/footy --name n1 --dry-run </dev/null
    assert_success
    assert_log_contains ssh "-l admin other"
    local p
    p="$(payload_file)"
    grep -qx "RUNNER_USER=runner" "$p"
    grep -qx "CHECKOUT=/srv/footy" "$p"
    grep -qx "RUNNER_NAME=n1" "$p"
    grep -qx "RUNNER_LABEL=staging" "$p"
}

@test "the remote script is valid bash" {
    run bash "$SCRIPT" --env staging </dev/null
    assert_success
    bash -n "$(payload_file)"
    shellcheck -s bash "$(payload_file)"
}

@test "a real run refuses to register while fork PRs from all outside contributors don't need approval" {
    rm -rf "$STUB_LOG/gh.rules"
    stub_when gh '*fork-pr-contributor-approval*' 0 first_time_contributors
    stub_when gh '*releases/latest*' 0 "$(releases)"
    run bash "$SCRIPT" --env staging </dev/null
    assert_failure
    assert_output_contains "all_external_contributors"
    refute_log_contains gh "registration-token"
    [ -z "$(payload_file)" ]
}

@test "--dry-run only reports the approval policy" {
    rm -rf "$STUB_LOG/gh.rules"
    stub_when gh '*fork-pr-contributor-approval*' 0 first_time_contributors
    stub_when gh '*releases/latest*' 0 "$(releases)"
    run bash "$SCRIPT" --env staging --dry-run </dev/null
    assert_success
    assert_output_contains "first_time_contributors"
    refute_log_contains gh "registration-token"
}

@test "a failing server step fails the run and skips the poll" {
    rm -rf "$STUB_LOG/ssh.rules"
    stub_when ssh '*uname -m*' 0 x86_64
    stub_when ssh '*cat > "$f"; printf*' 0 /tmp/tmp.fake1234
    stub_when ssh '*-t home-server*' 7
    run bash "$SCRIPT" --env staging </dev/null
    assert_failure 7
    # the runner list is read once before the server part, never polled after a failure
    [ "$(stub_calls gh | grep -c 'actions/runners --jq')" = 1 ]
    [ "$(stub_count sleep)" = 0 ]
}

@test "a server session that never runs the payload still removes the uploaded file, keeping the exit code" {
    rm -rf "$STUB_LOG/ssh.rules"
    stub_when ssh '*uname -m*' 0 x86_64
    stub_when ssh '*cat > "$f"; printf*' 0 /tmp/tmp.fake1234
    # ssh's own exit code when the connection or the authentication fails
    stub_when ssh '*-t home-server*' 255
    run bash "$SCRIPT" --env staging </dev/null
    assert_failure 255
    assert_output_contains "log: "
    # after the -t session, a non-tty session removes the token file
    local t r
    t="$(stub_calls ssh | grep -n -- '-t home-server' | head -n 1 | cut -d: -f1)"
    r="$(stub_calls ssh | grep -nxF -- '-o BatchMode=yes -o ConnectTimeout=15 home-server rm -f -- /tmp/tmp.fake1234' | head -n 1 | cut -d: -f1)"
    [ -n "$t" ] && [ -n "$r" ] && [ "$r" -gt "$t" ] || { echo "no removal after the -t session:"; stub_calls ssh; false; }
    [ "$(stub_count sleep)" = 0 ]
}

@test "a failing removal of the uploaded file is reported and keeps the exit code" {
    rm -rf "$STUB_LOG/ssh.rules"
    stub_when ssh '*uname -m*' 0 x86_64
    stub_when ssh '*cat > "$f"; printf*' 0 /tmp/tmp.fake1234
    stub_when ssh '*-t home-server*' 130
    stub_when ssh '*rm -f -- /tmp/tmp.fake1234*' 255
    run bash "$SCRIPT" --env staging </dev/null
    assert_failure 130
    assert_output_contains "could not remove /tmp/tmp.fake1234 on home-server"
    assert_output_contains "log: "
}

@test "the removal of the uploaded file uses the admin login" {
    rm -rf "$STUB_LOG/ssh.rules"
    stub_when ssh '*uname -m*' 0 x86_64
    stub_when ssh '*cat > "$f"; printf*' 0 /tmp/tmp.fake1234
    stub_when ssh '*-t -l root footy-prod*' 255
    run bash "$SCRIPT" --env production </dev/null
    assert_failure 255
    assert_log_contains ssh "-o BatchMode=yes -o ConnectTimeout=15 -l root footy-prod rm -f -- /tmp/tmp.fake1234"
}

@test "after a successful server session the uploaded file is not removed again and nothing warns" {
    rm -rf "$STUB_LOG/ssh.rules"
    stub_when ssh '*uname -m*' 0 x86_64
    stub_when ssh '*cat > "$f"; printf*' 0 /tmp/tmp.fake1234
    stub_when ssh '*-t home-server*' 0
    # a cleanup connection would fail: the -t session already deleted the file
    stub_when ssh '*rm -f -- /tmp/tmp.fake1234*' 255
    run bash "$SCRIPT" --env staging </dev/null
    assert_success
    refute_output_contains "WARNING"
    refute_output_contains "could not remove"
    refute_log_contains ssh "ConnectTimeout=15 home-server rm -f"
    [ "$(stub_calls ssh | grep -c -- '-t home-server')" = 1 ]
}

@test "the run waits until the runner is online" {
    run bash "$SCRIPT" --env staging </dev/null
    assert_success
    assert_log_contains gh "api repos/abekarovski/footy-knowledge/actions/runners --jq"
    assert_output_contains "footy-knowledge-staging: online"
    run local_log
    assert_output_contains "log: "
}

@test "a runner that never comes online fails the run" {
    rm -rf "$STUB_LOG/gh.rules"
    stub_when gh '*registration-token*' 0 "$TOKEN"
    stub_when gh '*fork-pr-contributor-approval*' 0 all_external_contributors
    stub_when gh '*releases/latest*' 0 "$(releases)"
    stub_when gh '*actions/runners --jq*' 0 "$(printf '%s\t%s\t%s' footy-knowledge-staging offline self-hosted,Linux,X64,staging)"
    run bash "$SCRIPT" --env staging </dev/null
    assert_failure
    assert_output_contains "not online"
    [ "$(stub_count sleep)" -gt 0 ]
}

@test "a runner listing that keeps failing while waiting reports gh's error, not 'not online'" {
    gh_runners_fail_after_first 1000
    run bash "$SCRIPT" --env staging </dev/null
    assert_failure 1
    assert_output_contains "could not list the runners: HTTP 502: Bad Gateway"
    refute_output_contains "not online"
    [ "$(stub_count sleep)" -gt 0 ]
}

@test "a runner listing that fails while waiting and then recovers finds the runner online" {
    gh_runners_fail_after_first 2
    run bash "$SCRIPT" --env staging </dev/null
    assert_success
    assert_output_contains "footy-knowledge-staging: online"
    refute_output_contains "could not list the runners"
    [ "$(stub_count sleep)" = 2 ]
}

@test "the remote --dry-run reports the server and changes nothing" {
    run bash "$SCRIPT" --env staging --checkout "$HOME/checkout" --dry-run </dev/null
    assert_success
    local p
    p="$(payload_file)"
    # a checkout owned by this user, cloned from a local origin so ls-remote works offline
    git init -q --bare "$HOME/origin.git"
    git clone -q "$HOME/origin.git" "$HOME/checkout" 2>/dev/null
    git -C "$HOME/checkout" commit -q --allow-empty -m one
    git -C "$HOME/checkout" push -q origin HEAD:main
    stub_add systemctl
    local home
    home="$(getent passwd "$(id -un)" | cut -d: -f6)"
    run bash "$p" </dev/null
    # the test container has neither systemd nor a docker group: reported, and the dry run says it would stop
    assert_failure 1
    assert_output_contains "would stop"
    assert_output_contains "runner user: $(id -un)"
    assert_output_contains "checkout: $HOME/checkout"
    assert_output_contains "runner dir: $home/actions-runner-footy-knowledge"
    assert_output_contains "actions-runner-linux-x64-2.338.2.tar.gz"
    assert_output_contains "dry run"
    # the container's user is uid 1000, like the tool containers' user
    refute_output_contains "not 1000"
    [ ! -e "$home/actions-runner-footy-knowledge" ]
    refute_log_contains systemctl "restart"
    refute_log_contains systemctl "enable"
}

@test "the preflight reports a runner user that is not uid 1000" {
    run bash "$SCRIPT" --env staging --user daemon --checkout "$HOME/checkout" --dry-run </dev/null
    assert_success
    local p
    p="$(payload_file)"
    stub_add systemctl
    run bash "$p" </dev/null
    assert_failure 1
    assert_output_contains "PROBLEM: daemon has uid 1, not 1000: the tool containers (php, composer, npm) write into the checkout as uid 1000"
    assert_output_contains "would stop"
}
