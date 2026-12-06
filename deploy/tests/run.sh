#!/bin/bash
#
# Runs the tests of deploy/, .github/workflows/, .claude/skills/_shared/issue-stack.sh,
# .claude/skills/_shared/browser-walk.cjs, .claude/skills/_shared/agent-clock.py, src/e2e/step-lookup.mjs and
# .claude/skills/footy-deploy/scripts/{deploy,full-suite,sync-skills}.sh in containers (deploy/tests/compose.yml),
# from any checkout:
#
#   bash deploy/tests/run.sh [file.bats ...]
#
#   file.bats   run only these bats files (deploy/tests/x.bats or x.bats); default: every deploy/tests/*.bats
#
# What it runs, each without network, on the repository mounted read-only:
#   1. shellcheck on deploy/*.sh, deploy/tests/*.sh, deploy/tests/helpers.bash,
#      .claude/skills/_shared/issue-stack.sh and .claude/skills/footy-deploy/scripts/deploy.sh, full-suite.sh and
#      sync-skills.sh;
#   2. bats, one check per .bats file;
#   3. node --test deploy/tests/browser-walk.test.cjs (the walk driver without a browser) and
#      deploy/tests/step-lookup.test.mjs (the smoke helper's Step by Step lookup over the committed content files);
#   4. actionlint on .github/workflows/*.yml (with .github/actionlint.yaml), skipped when there are no workflows.
# Prints one line per check (pass or FAIL, with the output of a failing check before it) and exits non-zero when any
# check fails. Builds the test image the first time (and when the dockerfile changes).

set -euo pipefail

die() { printf 'ERROR: %s\n' "$*" >&2; exit 2; }
usage() { sed -n '3,/^[^#]/p' "${BASH_SOURCE[0]}" | sed '$d' | sed 's/^# \{0,1\}//'; exit "${1:-2}"; }

here="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
root="$(cd "$here/../.." && pwd)"
compose=(docker compose -f "$here/compose.yml")

bats_files=()
for a in "$@"; do
    case "$a" in
        -h|--help) usage 0 ;;
        -*) die "unknown argument: $a (see --help)" ;;
    esac
    f="deploy/tests/$(basename "$a")"
    [ -f "$root/$f" ] || die "no such bats file: $f"
    bats_files+=("$f")
done
if [ ${#bats_files[@]} -eq 0 ]; then
    for f in "$root"/deploy/tests/*.bats; do
        [ -e "$f" ] && bats_files+=("deploy/tests/${f##*/}")
    done
fi

build_out="$("${compose[@]}" build --quiet deploy-test 2>&1)" \
    || { printf '%s\n' "$build_out"; die "could not build the deploy-test image"; }

failed=0
# check <name> <command...>: runs the command, prints its output only when it fails.
check() {
    local name="$1" out rc=0
    shift
    out="$("$@" 2>&1)" || rc=$?
    if [ "$rc" -eq 0 ]; then
        printf 'pass  %s\n' "$name"
    else
        printf '%s\n' "$out"
        printf 'FAIL  %s (exit %s)\n' "$name" "$rc"
        failed=1
    fi
}

shell_files=()
for f in "$root"/deploy/*.sh "$root"/deploy/tests/*.sh "$root"/deploy/tests/helpers.bash \
    "$root"/.claude/skills/_shared/issue-stack.sh "$root"/.claude/skills/footy-deploy/scripts/deploy.sh \
    "$root"/.claude/skills/footy-deploy/scripts/full-suite.sh \
    "$root"/.claude/skills/footy-deploy/scripts/sync-skills.sh; do
    [ -e "$f" ] && shell_files+=("${f#"$root/"}")
done
check "shellcheck (${#shell_files[@]} files)" "${compose[@]}" run --rm -T deploy-test shellcheck -x "${shell_files[@]}"

for f in "${bats_files[@]}"; do
    out="$("${compose[@]}" run --rm -T deploy-test bats --tap "$f" 2>&1)" && rc=0 || rc=$?
    total="$(printf '%s\n' "$out" | sed -n 's/^1\.\.\([0-9]*\)$/\1/p' | head -n 1)"
    notok="$(printf '%s\n' "$out" | grep -c '^not ok ' || true)"
    if [ "$rc" -eq 0 ]; then
        printf 'pass  bats %s (%s tests)\n' "$f" "${total:-?}"
    else
        printf '%s\n' "$out"
        printf 'FAIL  bats %s (%s of %s tests failed, exit %s)\n' "$f" "$notok" "${total:-?}" "$rc"
        failed=1
    fi
done

check "node --test deploy/tests/browser-walk.test.cjs" "${compose[@]}" run --rm -T deploy-test \
    node --test deploy/tests/browser-walk.test.cjs

check "node --test deploy/tests/step-lookup.test.mjs" "${compose[@]}" run --rm -T deploy-test \
    node --test deploy/tests/step-lookup.test.mjs

workflows=()
for f in "$root"/.github/workflows/*.yml "$root"/.github/workflows/*.yaml; do
    [ -e "$f" ] && workflows+=("${f#"$root/"}")
done
if [ ${#workflows[@]} -eq 0 ]; then
    printf 'skip  actionlint (no workflows)\n'
else
    check "actionlint (${#workflows[@]} files)" "${compose[@]}" run --rm -T actionlint "${workflows[@]}"
fi

exit "$failed"
