#!/usr/bin/env bats
#
# The deploy workflows run on self-hosted runners of a public repository. These tests pin what keeps that safe:
# the triggers (push to main, release published, never a pull request), the runner labels, one deploy per environment
# at a time, no token permissions, no actions pulled in with uses:, no ${{ }} expanded into a shell script, and the
# one command each workflow runs.
#
# PyYAML reads YAML 1.1, where the key "on" is the boolean True; wf() looks the triggers up under both.

setup() {
    REPO="$(cd "$BATS_TEST_DIRNAME/../.." && pwd)"
    STAGING="$REPO/.github/workflows/deploy-on-staging.yml"
    PRODUCTION="$REPO/.github/workflows/deploy-on-production.yml"
}

# wf <file> <python expression or statements>: loads the workflow as `w` (with `on` as its triggers) and its single
# job as `job`, then runs the given Python; an AssertionError fails the test with the offending value.
wf() {
    python3 -I - "$1" "$2" <<'PY'
import sys, yaml
path, code = sys.argv[1], sys.argv[2]
with open(path) as f:
    w = yaml.safe_load(f)
assert isinstance(w, dict), f"{path} is not a mapping: {w!r}"
on = w.get(True, w.get("on"))
jobs = w.get("jobs") or {}
assert list(jobs) == ["deploy"], f"jobs: {list(jobs)!r}"
job = jobs["deploy"]
steps = job.get("steps") or []
exec(code)
PY
}

@test "both workflow files exist" {
    [ -f "$STAGING" ]
    [ -f "$PRODUCTION" ]
}

@test "staging triggers only on push to main" {
    run wf "$STAGING" 'assert on == {"push": {"branches": ["main"]}}, repr(on)'
    [ "$status" -eq 0 ] || { echo "$output"; false; }
}

@test "production triggers only on a published release" {
    run wf "$PRODUCTION" 'assert on == {"release": {"types": ["published"]}}, repr(on)'
    [ "$status" -eq 0 ] || { echo "$output"; false; }
}

@test "staging runs on the self-hosted staging runner" {
    run wf "$STAGING" 'assert job["runs-on"] == ["self-hosted", "staging"], repr(job["runs-on"])'
    [ "$status" -eq 0 ] || { echo "$output"; false; }
}

@test "production runs on the self-hosted production runner" {
    run wf "$PRODUCTION" 'assert job["runs-on"] == ["self-hosted", "production"], repr(job["runs-on"])'
    [ "$status" -eq 0 ] || { echo "$output"; false; }
}

@test "each environment has its own concurrency group that queues instead of cancelling" {
    run wf "$STAGING" 'assert w.get("concurrency") == {"group": "deploy-staging", "cancel-in-progress": False}, repr(w.get("concurrency"))'
    [ "$status" -eq 0 ] || { echo "$output"; false; }
    run wf "$PRODUCTION" 'assert w.get("concurrency") == {"group": "deploy-production", "cancel-in-progress": False}, repr(w.get("concurrency"))'
    [ "$status" -eq 0 ] || { echo "$output"; false; }
}

@test "the workflows grant the token no permissions" {
    for f in "$STAGING" "$PRODUCTION"; do
        run wf "$f" '
assert "permissions" in w and w["permissions"] == {}, repr(w.get("permissions"))
assert "permissions" not in job, repr(job.get("permissions"))'
        [ "$status" -eq 0 ] || { echo "$f: $output"; false; }
    done
}

@test "the job has a timeout" {
    for f in "$STAGING" "$PRODUCTION"; do
        run wf "$f" 'assert job.get("timeout-minutes") == 30, repr(job.get("timeout-minutes"))'
        [ "$status" -eq 0 ] || { echo "$f: $output"; false; }
    done
}

@test "no step pulls in an action with uses:" {
    for f in "$STAGING" "$PRODUCTION"; do
        run wf "$f" '
assert steps, "no steps"
for s in steps:
    assert "uses" not in s, repr(s)'
        [ "$status" -eq 0 ] || { echo "$f: $output"; false; }
        run grep -nE '^[[:space:]-]*uses:' "$f"
        [ "$status" -eq 1 ] || { echo "$f: $output"; false; }
    done
}

@test "no \${{ }} expression inside a run: script" {
    for f in "$STAGING" "$PRODUCTION"; do
        run wf "$f" '
for s in steps:
    assert "run" in s, repr(s)
    assert "${{" not in s["run"], repr(s["run"])'
        [ "$status" -eq 0 ] || { echo "$f: $output"; false; }
    done
}

@test "staging runs server-deploy.sh from the runner's checkout for the pushed commit" {
    run wf "$STAGING" '
assert job.get("defaults") == {"run": {"shell": "bash"}}, repr(job.get("defaults"))
assert len(steps) == 1, repr(steps)
assert steps[0]["name"] == "Deploy ${{ github.sha }} to staging", repr(steps[0]["name"])
assert steps[0]["run"].strip() == """bash "${FOOTY_CHECKOUT:?the runner .env has no FOOTY_CHECKOUT}/deploy/server-deploy.sh" --env staging --ref "$GITHUB_SHA\"""", repr(steps[0]["run"])'
    [ "$status" -eq 0 ] || { echo "$output"; false; }
}

@test "production runs server-deploy.sh from the runner's checkout for the release's commit" {
    run wf "$PRODUCTION" '
assert job.get("defaults") == {"run": {"shell": "bash"}}, repr(job.get("defaults"))
assert len(steps) == 1, repr(steps)
assert steps[0]["name"] == "Deploy ${{ github.ref_name }} to production", repr(steps[0]["name"])
assert steps[0]["run"].strip() == """bash "${FOOTY_CHECKOUT:?the runner .env has no FOOTY_CHECKOUT}/deploy/server-deploy.sh" --env production --ref "$GITHUB_SHA\"""", repr(steps[0]["run"])'
    [ "$status" -eq 0 ] || { echo "$output"; false; }
}

@test "github.ref_name appears only in the production step name" {
    run grep -n 'github.ref_name' "$STAGING"
    [ "$status" -eq 1 ] || { echo "$output"; false; }
    run grep -c 'github.ref_name' "$PRODUCTION"
    [ "$output" = "1" ]
    run grep -n 'name: Deploy \${{ github.ref_name }} to production' "$PRODUCTION"
    [ "$status" -eq 0 ]
}

@test "neither workflow mentions pull_request, workflow_run or issue_comment" {
    [ -f "$STAGING" ]
    [ -f "$PRODUCTION" ]
    run grep -nE 'pull_request|workflow_run|issue_comment' "$STAGING" "$PRODUCTION"
    [ "$status" -eq 1 ] || { echo "$output"; false; }
}

@test "actionlint knows the self-hosted runner labels" {
    run python3 -I -c '
import sys, yaml
c = yaml.safe_load(open(sys.argv[1]))
assert c == {"self-hosted-runner": {"labels": ["staging", "production"]}}, repr(c)' "$REPO/.github/actionlint.yaml"
    [ "$status" -eq 0 ] || { echo "$output"; false; }
}
