#!/bin/bash
#
# Adds the realtime keys to an env file (init.sh runs it on src/.env):
#
#   bash deploy/env-keys.sh <env-file>
#
#   BROADCAST_CONNECTION=reverb, REVERB_HOST=reverb, REVERB_PORT=8080, REVERB_SCHEME=http and an empty
#   REVERB_CLIENT_PORT are appended when the key is missing; a set value is never changed.
#   REVERB_APP_ID, REVERB_APP_KEY and REVERB_APP_SECRET are generated when missing or empty (the shapes
#   `artisan reverb:install` writes: 6 digits, two times 20 characters of a-z and 0-9) and kept after that.
#   BROADCAST_CONNECTION=log, exactly, becomes reverb: it is the value src/.env.example had before Reverb. Any other
#   value (pusher, null, ...) stays.
#
# Prints one line per change: "<file>: added <KEY>", "<file>: generated <KEY>" and
# "<file>: BROADCAST_CONNECTION log -> reverb". Never prints a value. Writes through a temp file next to the env file
# (mode 600 while it is written, the file holds a secret; the env file's own mode is put back before the move) and
# moves it into place; a file that needs no change is not touched. A second
# run changes nothing and prints nothing.

set -euo pipefail

die() { printf 'ERROR: %s\n' "$*" >&2; exit 1; }

[ $# -eq 1 ] || die "usage: bash deploy/env-keys.sh <env-file>"
file="$1"
[ -f "$file" ] || die "no such file: $file"

# 32 characters of A-Za-z0-9, like deploy/server-deploy.sh.
secret() { head -c 64 /dev/urandom | base64 -w0 | tr -dc 'A-Za-z0-9' | head -c 32; }

tmp="$(umask 077; mktemp "$file.XXXXXX")"
trap 'rm -f "$tmp"' EXIT
cat "$file" > "$tmp"

value_of() { { grep "^$1=" "$tmp" || true; } | tail -n 1 | cut -d= -f2-; }
has_key() { grep -q "^$1=" "$tmp"; }

# KEY=value: every line of the key is replaced, or one is appended (after a newline when the file lacks one at the
# end). awk reads both from the environment: -v would turn backslashes in the value into escapes.
put() {
    local key="$1" value="$2" next
    if has_key "$key"; then
        next="$(mktemp "$file.XXXXXX")"
        SET_ENV_KEY="$key" SET_ENV_VALUE="$value" awk '
            index($0, ENVIRON["SET_ENV_KEY"] "=") == 1 { print ENVIRON["SET_ENV_KEY"] "=" ENVIRON["SET_ENV_VALUE"]; next }
            { print }' "$tmp" > "$next"
        cat "$next" > "$tmp" && rm -f "$next"
    else
        if [ -s "$tmp" ] && [ -n "$(tail -c 1 "$tmp")" ]; then
            printf '\n' >> "$tmp"
        fi
        printf '%s=%s\n' "$key" "$value" >> "$tmp"
    fi
}

# A key with a fixed example value: appended when missing, never changed.
add_default() {
    has_key "$1" && return 0
    put "$1" "$2"
    echo "$file: added $1"
}

# A key with a generated value: filled when missing or empty.
generate() {
    [ -z "$(value_of "$1")" ] || return 0
    put "$1" "$2"
    echo "$file: generated $1"
}

if [ "$(value_of BROADCAST_CONNECTION)" = log ]; then
    put BROADCAST_CONNECTION reverb
    echo "$file: BROADCAST_CONNECTION log -> reverb"
fi
add_default BROADCAST_CONNECTION reverb
generate REVERB_APP_ID "$(( $(od -An -N4 -tu4 /dev/urandom) % 900000 + 100000 ))"
generate REVERB_APP_KEY "$(secret | tr '[:upper:]' '[:lower:]' | head -c 20)"
generate REVERB_APP_SECRET "$(secret | tr '[:upper:]' '[:lower:]' | head -c 20)"
add_default REVERB_HOST reverb
add_default REVERB_PORT 8080
add_default REVERB_SCHEME http
add_default REVERB_CLIENT_PORT ""

if cmp -s "$tmp" "$file"; then
    exit 0
fi
# mktemp made it 600: put the file's own mode back (init.sh's cp leaves src/.env 644, which the containers read).
chmod --reference="$file" "$tmp"
mv "$tmp" "$file"
