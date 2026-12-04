#!/usr/bin/env bats
#
# .claude/skills/_shared/agent-clock.py: the 30 minute planning limit of the footy-planner agent (`hook`, its PreToolUse
# hook, driven here with a fixed clock) and the state of a session's agents (`status`, against fixture transcripts under
# $FOOTY_CLOCK_PROJECTS). The last tests check the files that name the script: the planner definition, the agents table
# and footy-work-issue.

load helpers

T0=1796300000

setup() {
    helpers_setup
    SCRIPT="$REPO_ROOT/.claude/skills/_shared/agent-clock.py"
    PLANNER="$REPO_ROOT/.claude/agents/footy-planner.md"
    AGENTS_DOC="$REPO_ROOT/.claude/skills/_shared/agents.md"
    WORK_SKILL="$REPO_ROOT/.claude/skills/footy-work-issue/SKILL.md"
    export FOOTY_CLOCK_STATE="$BATS_TEST_TMPDIR/state"
    export FOOTY_CLOCK_PROJECTS="$BATS_TEST_TMPDIR/projects"
    export TZ=UTC
    unset FOOTY_CLOCK_NOW FOOTY_PLANNER_LIMIT FOOTY_PLANNER_WARN FOOTY_PLANNER_WRITES FOOTY_PLANNER_PAUSE
    SESSIONS="$BATS_TEST_TMPDIR/sessions"
    AGENT=a1
    SCRATCHPAD="$BATS_TEST_TMPDIR/tmp/slug/sess/scratchpad"
    SUBAGENTS="$FOOTY_CLOCK_PROJECTS/slug/sess/subagents"
    mkdir -p "$SCRATCHPAD" "$SESSIONS"
}

# hook_input <tool> [transcript_path]
hook_input() {
    jq -nc --arg a "$AGENT" --arg t "$1" --arg p "${2:-$SESSIONS/s1.jsonl}" \
        '{session_id: "s1", agent_id: $a, tool_name: $t, transcript_path: $p, hook_event_name: "PreToolUse"}'
}

# clock_hook <stdin> <epoch>
clock_hook() { printf '%s' "$1" | FOOTY_CLOCK_NOW="$2" python3 -I "$SCRIPT" hook; }

# hook_at <seconds after T0> <tool> [transcript_path]: runs the hook for $AGENT.
hook_at() { run clock_hook "$(hook_input "$2" "${3:-}")" "$((T0 + $1))"; }

# advance_to <seconds>: Write calls (never the notice) up to, not including, <seconds>, at most 300 s apart, so that
# the next call at <seconds> sees exactly that much planning time. <seconds> must not exceed the limit.
advance_to() {
    local t=0
    while [ "$t" -lt "$1" ]; do
        hook_at "$t" Write
        assert_allowed
        t=$((t + 300))
    done
}

state() { jq -r "$1" "$FOOTY_CLOCK_STATE/s1.$AGENT.json"; }

assert_allowed() {
    assert_success && [ -z "$output" ] && return 0
    printf 'expected a plain allow, got exit %s and:\n%s\n' "$status" "$output" >&2
    return 1
}

assert_denied() {
    assert_success || return 1
    [ "$(printf '%s' "$output" | jq -r '.hookSpecificOutput.hookEventName')" = PreToolUse ] \
        && [ "$(printf '%s' "$output" | jq -r '.hookSpecificOutput.permissionDecision')" = deny ] \
        && assert_output_contains "$1" && return 0
    printf 'expected a refusal containing "%s", got:\n%s\n' "$1" "$output" >&2
    return 1
}

reason() { printf '%s' "$output" | jq -r '.hookSpecificOutput.permissionDecisionReason'; }

iso() { date -u -d "@$1" +%Y-%m-%dT%H:%M:%S.000Z; }

# limit_row <epoch> [resetsAt]: the assistant row a transcript ends with when the usage limit cuts an agent off.
limit_row() {
    jq -nc --arg t "$(iso "$1")" --argjson r "${2:-null}" '{type: "assistant", agentId: "a1", timestamp: $t,
        message: {model: "<synthetic>", content: [{type: "text", text: "You have hit your 5-hour limit"}]},
        apiError: "usage_limit_reached"}
        + (if $r == null then {} else {apiErrorParams: {rate_limit_info: {resetsAt: $r}}} end)'
}

# row <type> <epoch>
row() {
    jq -nc --arg k "$1" --arg t "$(iso "$2")" '{type: $k, timestamp: $t, message: {content: "x"}}'
}

# agent <id> <agentType> <description> <row>...: a transcript of the session of $SCRATCHPAD with its meta file.
agent() {
    local id="$1" type="$2" description="$3"
    shift 3
    mkdir -p "$SUBAGENTS"
    jq -nc --arg t "$type" --arg d "$description" '{agentType: $t, description: $d}' > "$SUBAGENTS/agent-$id.meta.json"
    printf '%s\n' "$@" > "$SUBAGENTS/agent-$id.jsonl"
}

# clock_status [agent-id...]: with the clock at T0 + 1000.
clock_status() { FOOTY_CLOCK_NOW="$((T0 + 1000))" python3 -I "$SCRIPT" status --scratchpad "$SCRATCHPAD" "$@"; }

# --- hook ------------------------------------------------------------------------------------------------------------

@test "hook: the first call is allowed and starts the clock at 0" {
    hook_at 0 Read
    assert_allowed
    [ "$(state '.active | floor')" = 0 ]
    [ "$(state '.last | floor')" = "$T0" ]
    [ "$(state .warned)" = false ]
    [ "$(state .denied)" = 0 ]
    [ "$(state .writes)" = 0 ]
    [ "$(state .limit)" = 1800 ]
    [ ! -e "$FOOTY_CLOCK_STATE/clock.log" ]
    # No agent_id: the session's own agent.
    run clock_hook '{"session_id":"s2","tool_name":"Read"}' "$T0"
    assert_allowed
    [ -e "$FOOTY_CLOCK_STATE/s2.main.json" ]
}

@test "hook: calls 60 s apart add up" {
    local i
    for i in 0 1 2 3 4 5 6 7 8 9; do
        hook_at $((i * 60)) Read
        assert_allowed
    done
    [ "$(state '.active | floor')" = 540 ]
}

@test "hook: a gap counts for at most 300 s" {
    hook_at 0 Read
    hook_at 100 Read
    hook_at 5000 Read
    assert_allowed
    [ "$(state '.active | floor')" = 400 ]
    hook_at 5300 Read
    [ "$(state '.active | floor')" = 700 ]
    hook_at 5601 Read
    [ "$(state '.active | floor')" = 1000 ]
}

@test "hook: a call of 600 s without a usage limit row adds 300 s" {
    local transcript="$SESSIONS/s1/subagents/agent-a1.jsonl"
    mkdir -p "${transcript%/*}"
    row user "$T0" > "$transcript"
    hook_at 0 Bash
    hook_at 60 Bash
    hook_at 120 Bash
    row assistant $((T0 + 120)) >> "$transcript"
    row user $((T0 + 720)) >> "$transcript"
    hook_at 720 Bash
    assert_allowed
    [ "$(state '.active | floor')" = 420 ]
}

@test "hook: a gap with a usage limit row in the agent transcript inside it adds nothing" {
    local transcript="$SESSIONS/s1/subagents/agent-a1.jsonl"
    mkdir -p "${transcript%/*}"
    row user "$T0" > "$transcript"
    hook_at 0 Read
    limit_row $((T0 + 60)) $((T0 + 100)) >> "$transcript"
    hook_at 120 Read
    assert_allowed
    [ "$(state '.active | floor')" = 0 ]
    # The same row now lies before the last call: the next gap counts.
    hook_at 240 Read
    [ "$(state '.active | floor')" = 120 ]
    # The same gap without a usage limit row.
    row user $((T0 + 300)) > "$transcript"
    hook_at 360 Read
    [ "$(state '.active | floor')" = 240 ]
    # transcript_path may be the agent's own transcript.
    limit_row $((T0 + 400)) >> "$transcript"
    hook_at 480 Read "$transcript"
    [ "$(state '.active | floor')" = 240 ]
    # A long wait for the reset.
    limit_row $((T0 + 500)) >> "$transcript"
    row user $((T0 + 8990)) >> "$transcript"
    hook_at 9000 Read
    [ "$(state '.active | floor')" = 240 ]
}

@test "hook: a usage limit row is found however much the transcript holds after it" {
    local transcript="$SESSIONS/s1/subagents/agent-a1.jsonl"
    mkdir -p "${transcript%/*}"
    row user "$T0" > "$transcript"
    hook_at 0 Read
    limit_row $((T0 + 60)) >> "$transcript"
    row user $((T0 + 8000)) >> "$transcript"
    # Request rows carry no timestamp and can be large.
    local i
    for i in 1 2 3; do
        printf '{"type":"api-request-blob","blob":"%s"}\n' "$(head -c 100000 /dev/zero | tr '\0' x)" >> "$transcript"
    done
    row assistant $((T0 + 8001)) >> "$transcript"
    hook_at 8002 Read
    assert_allowed
    [ "$(state '.active | floor')" = 0 ]
    # The same bulk without a usage limit row since the last call: the gap counts.
    hook_at 8102 Read
    [ "$(state '.active | floor')" = 100 ]
}

@test "hook: a missing transcript and a transcript of invalid lines leave the gap rule alone" {
    hook_at 0 Read "$SESSIONS/nowhere.jsonl"
    hook_at 120 Read "$SESSIONS/nowhere.jsonl"
    assert_allowed
    [ "$(state '.active | floor')" = 120 ]
    mkdir -p "$SESSIONS/s1/subagents"
    printf '%s\n' 'not json' '[1, 2]' '"apiError":"usage_limit_reached"' \
        '{"apiError":"usage_limit_reached"}' '{"apiError":"usage_limit_reached","timestamp":"soon"}' \
        > "$SESSIONS/s1/subagents/agent-a1.jsonl"
    hook_at 240 Read
    assert_allowed
    [ "$(state '.active | floor')" = 240 ]
}

@test "hook: at the warning time one call is refused once as the notice, never a Write" {
    advance_to 1440
    hook_at 1440 Read
    assert_denied "Start writing the plan file now"
    [ "$(reason)" = "Planning time: 24 of 30 minutes used. Start writing the plan file now. This call was refused once as the notice; repeat it only if the plan cannot be written without it." ]
    [ "$(state .warned)" = true ]
    [ "$(state .denied)" = 0 ]
    hook_at 1441 Read
    assert_allowed
    hook_at 1442 Bash
    assert_allowed
    AGENT=a2
    advance_to 1440
    hook_at 1440 Write
    assert_allowed
    [ "$(state .warned)" = false ]
    hook_at 1441 Grep
    assert_denied "Start writing the plan file now"
}

@test "hook: at the limit every research tool is refused" {
    advance_to 1800
    local tool t=1800
    for tool in Bash Read Glob Grep; do
        hook_at "$t" "$tool"
        assert_denied "Planning limit reached: 30 minutes"
        t=$((t + 1))
    done
    [ "$(reason)" = "Planning limit reached: 30 minutes of planning time are used. Write the plan file now from what you have read; a fact you could not settle becomes a work plan task or an open question. Only Write is allowed, then end with your report." ]
    [ "$(state .denied)" = 4 ]
    [ "$(state '.active | floor')" = 1803 ]
}

@test "hook: at the limit three Writes are allowed, the fourth is refused" {
    advance_to 1800
    local t
    for t in 1800 1801 1802; do
        hook_at "$t" Write
        assert_allowed
    done
    [ "$(state .writes)" = 3 ]
    hook_at 1803 Write
    assert_denied "Planning time is over."
    [ "$(reason)" = "Planning time is over. Make no more tool calls: end the run with your report and say whether the plan file is complete." ]
    grep -qE ' s1 a1 over active=1803 tool=Write$' "$FOOTY_CLOCK_STATE/clock.log"
}

@test "hook: a tool outside the five is always allowed and does not move the clock" {
    hook_at 0 Read
    hook_at 250 SubagentHandback
    assert_allowed
    [ "$(state '.last | floor')" = "$T0" ]
    [ "$(state '.active | floor')" = 0 ]
    AGENT=a2
    advance_to 1800
    hook_at 1800 Read
    assert_denied "Planning limit reached"
    hook_at 1900 SubagentHandback
    assert_allowed
    [ "$(state '.last | floor')" = "$((T0 + 1800))" ]
}

@test "hook: the limit, the warning time, the writes and the pause come from the environment" {
    export FOOTY_PLANNER_LIMIT=120 FOOTY_PLANNER_WARN=60
    hook_at 0 Read
    assert_allowed
    hook_at 60 Read
    assert_denied "Planning time: 1 of 2 minutes used."
    hook_at 119 Read
    assert_allowed
    hook_at 120 Read
    assert_denied "Planning limit reached: 2 minutes"
    [ "$(state .limit)" = 120 ]
    export FOOTY_PLANNER_WRITES=1
    hook_at 121 Write
    assert_allowed
    hook_at 122 Write
    assert_denied "Planning time is over."
    export FOOTY_PLANNER_PAUSE=30 AGENT=a2
    hook_at 0 Read
    hook_at 100 Read
    [ "$(state '.active | floor')" = 30 ]
}

@test "hook: without FOOTY_PLANNER_WARN the notice comes 360 s before the limit, at four fifths of a short one" {
    export FOOTY_PLANNER_LIMIT=120
    hook_at 0 Read
    assert_allowed
    hook_at 95 Read
    assert_allowed
    hook_at 96 Read
    assert_denied "Planning time: 1 of 2 minutes used."
    export FOOTY_PLANNER_LIMIT=360 AGENT=a2
    hook_at 0 Read
    assert_allowed
    hook_at 287 Read
    assert_allowed
    hook_at 288 Read
    assert_denied "Planning time: 4 of 6 minutes used."
    export FOOTY_PLANNER_LIMIT=3600 AGENT=a3
    advance_to 3240
    hook_at 3239 Read
    assert_allowed
    hook_at 3240 Read
    assert_denied "Planning time: 54 of 60 minutes used."
}

@test "hook: invalid input and an unwritable state directory never refuse a call" {
    run clock_hook 'not json' "$T0"
    assert_allowed
    run clock_hook '[1]' "$T0"
    assert_allowed
    run clock_hook '{}' "$T0"
    assert_allowed
    : > "$BATS_TEST_TMPDIR/a-file"
    export FOOTY_CLOCK_STATE="$BATS_TEST_TMPDIR/a-file/state"
    hook_at 0 Read
    assert_allowed
    export FOOTY_CLOCK_STATE="$BATS_TEST_TMPDIR/state" FOOTY_PLANNER_LIMIT=soon
    hook_at 0 Read
    assert_allowed
}

@test "hook: agents of one session keep separate clocks, the log has one line per refusal" {
    advance_to 1440
    hook_at 1440 Read
    assert_denied "Start writing"
    hook_at 1441 Read
    assert_allowed
    AGENT=a2
    hook_at 1441 Read
    assert_allowed
    [ "$(state '.active | floor')" = 0 ]
    AGENT=a1
    [ "$(state '.active | floor')" = 1441 ]
    hook_at 1740 Read
    hook_at 1800 Read
    assert_denied "Planning limit reached"
    run cat "$FOOTY_CLOCK_STATE/clock.log"
    [ "${#lines[@]}" -eq 2 ]
    [ "${lines[0]}" = "$(date -u -d "@$((T0 + 1440))" +%Y-%m-%dT%H:%M:%S+00:00) s1 a1 warn active=1440 tool=Read" ]
    [ "${lines[1]}" = "$(date -u -d "@$((T0 + 1800))" +%Y-%m-%dT%H:%M:%S+00:00) s1 a1 deny active=1800 tool=Read" ]
}

# --- status ----------------------------------------------------------------------------------------------------------

@test "status: a transcript that ends in a usage limit row is limit, with the reset time" {
    agent a1 footy-planner "Plan issue 90" "$(row user "$T0")" "$(limit_row $((T0 + 100)) 1796345400)"
    run clock_status
    assert_success
    [ "$output" = 'agent   a1 footy-planner limit resets=2026-12-04T00:50:00+00:00 clock=- "Plan issue 90"' ]
    # The reset time is local time.
    TZ=XXX-2 run clock_status
    assert_output_contains "limit resets=2026-12-04T02:50:00+02:00"
    agent a1 footy-planner "Plan issue 90" "$(limit_row $((T0 + 100)))"
    run clock_status
    assert_output_contains "a1 footy-planner limit resets=unknown"
}

@test "status: a later user row makes the agent active again" {
    agent a1 footy-planner "Plan issue 90" "$(limit_row $((T0 + 100)) 1796345400)" "$(row user $((T0 + 940)))" \
        "$(jq -nc --arg t "$(iso $((T0 + 990)))" '{type: "api-request", timestamp: $t}')" 'half a li'
    run clock_status
    assert_success
    [ "$output" = 'agent   a1 footy-planner active idle=60s clock=- "Plan issue 90"' ]
    # Only the last 256 kB are read; without an assistant or user row in them the agent is at work.
    printf '{"type":"api-request-blob","timestamp":"%s","blob":"%s"}\n' "$(iso $((T0 + 995)))" \
        "$(head -c 100000 /dev/zero | tr '\0' x)" > "$BATS_TEST_TMPDIR/blob"
    cat "$BATS_TEST_TMPDIR/blob" "$BATS_TEST_TMPDIR/blob" "$BATS_TEST_TMPDIR/blob" >> "$SUBAGENTS/agent-a1.jsonl"
    run clock_status
    assert_output_contains "a1 footy-planner active idle=5s"
}

@test "status: any other API error is error with its name" {
    local other
    other="$(jq -nc --arg t "$(iso $((T0 + 100)))" '{type: "assistant", timestamp: $t, apiError: "overloaded_error"}')"
    agent a1 footy-coder "W1" "$(row user "$T0")" "$other"
    run clock_status
    assert_success
    [ "$output" = 'agent   a1 footy-coder error overloaded_error clock=- "W1"' ]
}

@test "status: all agents oldest first, or only the ids given, each with its clock" {
    agent b2 footy-coder "Second" "$(row user $((T0 + 500)))" "$(row assistant $((T0 + 900)))"
    agent c3 footy-planner "First" "$(row user "$T0")" "$(row assistant $((T0 + 700)))"
    export FOOTY_PLANNER_LIMIT=900
    mkdir -p "$FOOTY_CLOCK_STATE"
    printf '{"active": 65.7, "limit": 900}' > "$FOOTY_CLOCK_STATE/sess.c3.json"
    run clock_status
    assert_success
    [ "${#lines[@]}" -eq 2 ]
    [ "${lines[0]}" = 'agent   c3 footy-planner active idle=300s clock=65s/900s "First"' ]
    [ "${lines[1]}" = 'agent   b2 footy-coder active idle=100s clock=- "Second"' ]
    run clock_status b2
    assert_success
    [ "$output" = 'agent   b2 footy-coder active idle=100s clock=- "Second"' ]
    run clock_status b2 zz9
    assert_success
    assert_output_contains "agent   b2 footy-coder"
    assert_output_contains "agents  unknown: no transcript of zz9 at $SUBAGENTS"
}

@test "status: without transcripts it says unknown, without --scratchpad it is a usage error" {
    run clock_status
    assert_success
    [ "$output" = "agents  unknown: no transcripts at $SUBAGENTS" ]
    run python3 -I "$SCRIPT" status
    assert_failure 2
    run python3 -I "$SCRIPT" status a1
    assert_failure 2
    run python3 -I "$SCRIPT" status --scratchpad
    assert_failure 2
    run python3 -I "$SCRIPT"
    assert_failure 2
}

# --- the files that name the script ----------------------------------------------------------------------------------

@test "footy-planner runs on Fable 5.2 at high effort, plans only and carries the clock hook" {
    grep -qx 'model: claude-fable-5-2' "$PLANNER"
    grep -qx 'effort: high' "$PLANNER"
    grep -qF '30 minutes' "$PLANNER"
    grep -qF 'prototype' "$PLANNER"
    grep -qF 'work plan task' "$PLANNER"
    ! grep -qi 'opus' "$PLANNER"
    ! grep -qF 'effort: max' "$PLANNER"
    local hook command
    hook="$(python3 -c '
import json, sys, yaml
print(json.dumps(yaml.safe_load(open(sys.argv[1]).read().split("---")[1])["hooks"]["PreToolUse"][0]))' "$PLANNER")"
    [ "$(printf '%s' "$hook" | jq -r .matcher)" = "Bash|Read|Glob|Grep|Write" ]
    command="$(printf '%s' "$hook" | jq -r '.hooks[0].command')"
    [[ "$command" == *'agent-clock.py"'*'"$f" hook'* ]]
    # The command itself finds the script in the session's project and runs the hook.
    CLAUDE_PROJECT_DIR="$REPO_ROOT" FOOTY_CLOCK_NOW="$T0" run bash -c "$command" <<< "$(hook_input Read)"
    assert_allowed
    [ "$(state '.active | floor')" = 0 ]
    # Without the script anywhere it allows the call.
    CLAUDE_PROJECT_DIR="$BATS_TEST_TMPDIR/empty" run bash -c "$command" <<< "$(hook_input Read)"
    assert_allowed
}

@test "agents.md gives the planner Fable 5.2 and keeps two Opus rows" {
    grep -E '^\|.*`footy-planner`' "$AGENTS_DOC" | grep -qF 'Fable 5.2, high effort'
    ! grep -qF 'max effort' "$AGENTS_DOC"
    grep -qF 'Opus only for the two Opus rows' "$AGENTS_DOC"
    [ "$(grep '^|' "$AGENTS_DOC" | grep -cF 'Opus 5.5')" -eq 2 ]
}

@test "footy-work-issue names the new planner, the clock and the resume tick" {
    ! grep -qF 'Opus, max effort' "$WORK_SKILL"
    grep -qF 'CronCreate' "$WORK_SKILL"
    grep -qF 'CronDelete' "$WORK_SKILL"
    grep -qF 'The resume tick' "$WORK_SKILL"
    grep -qiF 'planning did not finish' "$WORK_SKILL"
    grep -qF 'agent-clock.py' "$WORK_SKILL"
}
