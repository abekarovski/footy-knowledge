#!/usr/bin/env bats
# deploy/env-keys.sh: the realtime keys in an env file (the REVERB_* keys and BROADCAST_CONNECTION) that init.sh adds to
# src/.env.

load helpers

SCRIPT="$REPO_ROOT/deploy/env-keys.sh"
KEYS=(BROADCAST_CONNECTION REVERB_APP_ID REVERB_APP_KEY REVERB_APP_SECRET REVERB_HOST REVERB_PORT REVERB_SCHEME
    REVERB_CLIENT_PORT)

setup() {
    helpers_setup
    ENV_FILE="$BATS_TEST_TMPDIR/.env"
}

keys() { run bash "$SCRIPT" "$ENV_FILE"; }

# The value of KEY in the env file (the last line wins, as in Laravel's parser).
value_of() { grep "^$1=" "$ENV_FILE" | tail -n 1 | cut -d= -f2-; }

# An env file as src/.env.example has it after the realtime keys (empty app id, key and secret).
example_env() {
    printf '%s\n' 'APP_NAME="Footy Knowledge"' 'APP_KEY=base64:SENTINEL-APP-KEY' 'DB_PASSWORD=SENTINEL-DB-PW' \
        'BROADCAST_CONNECTION=reverb' 'QUEUE_CONNECTION=database' \
        'REVERB_APP_ID=' 'REVERB_APP_KEY=' 'REVERB_APP_SECRET=' \
        'REVERB_HOST=reverb' 'REVERB_PORT=8080' 'REVERB_SCHEME=http' 'REVERB_CLIENT_PORT=' > "$ENV_FILE"
}

@test "empty app id, key and secret are generated with the shapes reverb:install writes, and never printed" {
    example_env
    keys
    assert_success
    id="$(value_of REVERB_APP_ID)"
    key="$(value_of REVERB_APP_KEY)"
    secret="$(value_of REVERB_APP_SECRET)"
    [[ "$id" =~ ^[0-9]{6}$ ]]
    [[ "$key" =~ ^[a-z0-9]{20}$ ]]
    [[ "$secret" =~ ^[a-z0-9]{20}$ ]]
    [ "$(printf '%s\n' "$output" | grep -c ': generated ')" = 3 ]
    assert_output_contains "$ENV_FILE: generated REVERB_APP_ID"
    assert_output_contains "$ENV_FILE: generated REVERB_APP_KEY"
    assert_output_contains "$ENV_FILE: generated REVERB_APP_SECRET"
    refute_output_contains "$id"
    refute_output_contains "$key"
    refute_output_contains "$secret"
    refute_output_contains "SENTINEL"
    # The other lines are untouched.
    grep -qx 'APP_KEY=base64:SENTINEL-APP-KEY' "$ENV_FILE"
    grep -qx 'DB_PASSWORD=SENTINEL-DB-PW' "$ENV_FILE"
    grep -qx 'REVERB_HOST=reverb' "$ENV_FILE"
}

@test "two runs on a fresh file generate different values for different files" {
    example_env
    keys
    first="$(value_of REVERB_APP_SECRET)"
    ENV_FILE="$BATS_TEST_TMPDIR/other.env"
    example_env
    keys
    [ "$(value_of REVERB_APP_SECRET)" != "$first" ]
}

@test "a file without any realtime key gets every key, with its example value and an added line" {
    printf '%s\n' 'APP_NAME=x' 'QUEUE_CONNECTION=database' > "$ENV_FILE"
    keys
    assert_success
    grep -qx 'BROADCAST_CONNECTION=reverb' "$ENV_FILE"
    grep -qx 'REVERB_HOST=reverb' "$ENV_FILE"
    grep -qx 'REVERB_PORT=8080' "$ENV_FILE"
    grep -qx 'REVERB_SCHEME=http' "$ENV_FILE"
    grep -qx 'REVERB_CLIENT_PORT=' "$ENV_FILE"
    [[ "$(value_of REVERB_APP_ID)" =~ ^[0-9]{6}$ ]]
    [[ "$(value_of REVERB_APP_KEY)" =~ ^[a-z0-9]{20}$ ]]
    [[ "$(value_of REVERB_APP_SECRET)" =~ ^[a-z0-9]{20}$ ]]
    for k in BROADCAST_CONNECTION REVERB_HOST REVERB_PORT REVERB_SCHEME REVERB_CLIENT_PORT; do
        assert_output_contains "$ENV_FILE: added $k"
    done
    for k in REVERB_APP_ID REVERB_APP_KEY REVERB_APP_SECRET; do
        assert_output_contains "$ENV_FILE: generated $k"
    done
    for k in "${KEYS[@]}"; do
        [ "$(grep -c "^$k=" "$ENV_FILE")" = 1 ]
    done
    grep -qx 'APP_NAME=x' "$ENV_FILE"
    refute_output_contains "$(value_of REVERB_APP_SECRET)"
}

@test "a last line without a newline does not swallow the first added key" {
    printf 'APP_NAME=x' > "$ENV_FILE"
    keys
    assert_success
    grep -qx 'APP_NAME=x' "$ENV_FILE"
    grep -qx 'BROADCAST_CONNECTION=reverb' "$ENV_FILE"
}

@test "BROADCAST_CONNECTION=log becomes reverb and says so" {
    example_env
    sed -i 's/^BROADCAST_CONNECTION=.*/BROADCAST_CONNECTION=log/' "$ENV_FILE"
    keys
    assert_success
    grep -qx 'BROADCAST_CONNECTION=reverb' "$ENV_FILE"
    [ "$(grep -c '^BROADCAST_CONNECTION=' "$ENV_FILE")" = 1 ]
    assert_output_contains "$ENV_FILE: BROADCAST_CONNECTION log -> reverb"
}

@test "BROADCAST_CONNECTION=pusher and a set REVERB_HOST stay unchanged" {
    example_env
    sed -i -e 's/^BROADCAST_CONNECTION=.*/BROADCAST_CONNECTION=pusher/' -e 's/^REVERB_HOST=.*/REVERB_HOST=other/' \
        -e 's/^REVERB_PORT=.*/REVERB_PORT=9000/' -e 's/^REVERB_CLIENT_PORT=.*/REVERB_CLIENT_PORT=40037/' "$ENV_FILE"
    keys
    assert_success
    grep -qx 'BROADCAST_CONNECTION=pusher' "$ENV_FILE"
    grep -qx 'REVERB_HOST=other' "$ENV_FILE"
    grep -qx 'REVERB_PORT=9000' "$ENV_FILE"
    grep -qx 'REVERB_CLIENT_PORT=40037' "$ENV_FILE"
    refute_output_contains "BROADCAST_CONNECTION"
    refute_output_contains "REVERB_HOST"
}

@test "BROADCAST_CONNECTION=logger is not rewritten (only exactly log)" {
    example_env
    sed -i 's/^BROADCAST_CONNECTION=.*/BROADCAST_CONNECTION=logger/' "$ENV_FILE"
    keys
    assert_success
    grep -qx 'BROADCAST_CONNECTION=logger' "$ENV_FILE"
}

@test "set app id, key and secret are kept" {
    example_env
    sed -i -e 's/^REVERB_APP_ID=.*/REVERB_APP_ID=111111/' -e 's/^REVERB_APP_KEY=.*/REVERB_APP_KEY=mykey/' \
        -e 's/^REVERB_APP_SECRET=.*/REVERB_APP_SECRET=mysecret/' "$ENV_FILE"
    keys
    assert_success
    grep -qx 'REVERB_APP_ID=111111' "$ENV_FILE"
    grep -qx 'REVERB_APP_KEY=mykey' "$ENV_FILE"
    grep -qx 'REVERB_APP_SECRET=mysecret' "$ENV_FILE"
    refute_output_contains "generated"
}

@test "a second run changes nothing and prints nothing about keys" {
    printf '%s\n' 'APP_NAME=x' 'BROADCAST_CONNECTION=log' > "$ENV_FILE"
    keys
    assert_success
    before="$(sha256sum "$ENV_FILE")"
    keys
    assert_success
    [ "$(sha256sum "$ENV_FILE")" = "$before" ]
    [ -z "$output" ]
}

@test "a changed file keeps its mode (644 from init.sh's cp stays 644), an unchanged one is left alone" {
    printf '%s\n' 'APP_NAME=x' > "$ENV_FILE"
    chmod 644 "$ENV_FILE"
    keys
    assert_success
    [ "$(stat -c %a "$ENV_FILE")" = 644 ]
    grep -q '^REVERB_APP_KEY=' "$ENV_FILE"

    chmod 640 "$ENV_FILE"
    keys
    assert_success
    [ "$(stat -c %a "$ENV_FILE")" = 640 ]
}

@test "a leftover temp file is not left next to the env file" {
    printf '%s\n' 'APP_NAME=x' > "$ENV_FILE"
    keys
    assert_success
    [ "$(find "$BATS_TEST_TMPDIR" -maxdepth 1 -name '.env*' | wc -l | tr -d ' ')" = 1 ]
}

@test "a missing file or no argument stops with a message" {
    run bash "$SCRIPT" "$BATS_TEST_TMPDIR/no-such.env"
    assert_failure 1
    assert_output_contains "no such file"
    run bash "$SCRIPT"
    assert_failure
    assert_output_contains "env-keys.sh <env-file>"
}

@test "a commented key does not count as set" {
    printf '%s\n' '# REVERB_APP_ID=999999' '# BROADCAST_CONNECTION=log' > "$ENV_FILE"
    keys
    assert_success
    [[ "$(value_of REVERB_APP_ID)" =~ ^[0-9]{6}$ ]]
    grep -qx '# REVERB_APP_ID=999999' "$ENV_FILE"
    grep -qx 'BROADCAST_CONNECTION=reverb' "$ENV_FILE"
}
