#!/usr/bin/env python3
"""agent-clock.py: the planning time limit of the footy-planner agent, and the state of a session's agents.

Usage: python3 -I .claude/skills/_shared/agent-clock.py hook
       python3 -I .claude/skills/_shared/agent-clock.py status --scratchpad <scratchpad dir> [<agent-id> ...]

hook: the PreToolUse hook of .claude/agents/footy-planner.md. Reads the hook input JSON on stdin (session_id, agent_id,
missing: "main", tool_name, transcript_path). Only Bash, Read, Glob, Grep and Write are counted and refused; any other
tool (the report) passes and leaves the clock alone.

Planning time is the sum of the gaps between an agent's calls. A gap counts for at most the pause, so a long command
counts and a long stop (a stopped run, the wait for the owner) costs no more than that. A gap adds nothing when the
agent's transcript has a usage limit row after the last call: <transcript_path without .jsonl>/subagents/
agent-<agent_id>.jsonl, or transcript_path itself when its file name starts with "agent-", read from the end, 256 kB or
as much more as reaches back to the last call. Without that file every gap counts, up to the pause.

Decisions, with the planning time used:
  below the warning time   allowed
  from the warning time    the first call that is not Write is refused once as the notice
  from the limit           every call but Write is refused; a few Writes are allowed, then Write is refused too
A refusal prints the hookSpecificOutput JSON with permissionDecision "deny"; an allowed call prints nothing. The exit
code is always 0, and any error (bad input, unwritable state directory) allows the call.

State: one JSON file per agent, <state dir>/<session_id>.<agent_id>.json with active (seconds), last (epoch), warned,
denied (refusals at the limit), writes (Writes allowed at the limit) and limit (seconds). Every refusal appends a line
to <state dir>/clock.log: <ISO time> <session_id> <agent_id> <warn|deny|over> active=<s> tool=<name>.

status: one line per agent of the session the scratchpad directory (<tmp>/<slug>/<session-id>/scratchpad) belongs to,
all of them or only the ids given, oldest first, from <projects>/<slug>/<session-id>/subagents/agent-<id>.jsonl and
.meta.json:
  agent   <id> <agentType> <state> <detail> clock=<active>s/<limit>s "<description>"
"clock=-" without a state record. The state comes from the last assistant or user row in the last 256 kB:
  limit    resets=<local ISO time, or unknown>   cut off by the usage limit
  error    <apiError>                            cut off by another API error
  active   idle=<seconds>s                       anything else
Without transcripts, and for a given id without one: "agents  unknown: ...".

Environment:
  FOOTY_PLANNER_LIMIT    planning time in seconds (1800)
  FOOTY_PLANNER_WARN     warning time in seconds (the limit minus 360, at least four fifths of the limit)
  FOOTY_PLANNER_WRITES   Writes allowed at the limit (3)
  FOOTY_PLANNER_PAUSE    the most one gap counts, in seconds (300)
  FOOTY_CLOCK_STATE      state directory (${XDG_STATE_HOME:-~/.local/state}/footy-knowledge/agent-clock)
  FOOTY_CLOCK_PROJECTS   directory of the session transcripts (~/.claude/projects)
  FOOTY_CLOCK_NOW        the time as an epoch, for tests

Exit 0 answered (hook: always), 2 usage.
"""
import datetime
import fcntl
import glob
import json
import os
import pathlib
import sys
import tempfile
import time

TOOLS = {"Bash", "Read", "Glob", "Grep", "Write"}
TAIL = 256 * 1024
USAGE_LIMIT = "usage_limit_reached"
REASONS = {
    "warn": "Planning time: {used} of {total} minutes used. Start writing the plan file now. This call was refused "
            "once as the notice; repeat it only if the plan cannot be written without it.",
    "deny": "Planning limit reached: {total} minutes of planning time are used. Write the plan file now from what you "
            "have read; a fact you could not settle becomes a work plan task or an open question. Only Write is "
            "allowed, then end with your report.",
    "over": "Planning time is over. Make no more tool calls: end the run with your report and say whether the plan "
            "file is complete.",
}


def setting(name, default):
    return int(os.environ.get(name) or default)


def clock_now():
    return float(os.environ.get("FOOTY_CLOCK_NOW") or time.time())


def state_dir():
    if os.environ.get("FOOTY_CLOCK_STATE"):
        return pathlib.Path(os.environ["FOOTY_CLOCK_STATE"])
    base = os.environ.get("XDG_STATE_HOME") or pathlib.Path.home() / ".local" / "state"
    return pathlib.Path(base) / "footy-knowledge" / "agent-clock"


def tail_rows(path, window=TAIL):
    """The JSON objects in the last `window` bytes of a transcript (none when it can't be read), and whether those
    bytes are the whole file."""
    try:
        with open(path, "rb") as file:
            size = file.seek(0, os.SEEK_END)
            file.seek(max(0, size - window))
            data = file.read()
    except OSError:
        return [], True
    rows = []
    # A line cut at the start of the tail, or one still being written, is no valid JSON and is skipped.
    for line in data.split(b"\n"):
        try:
            row = json.loads(line)
        except ValueError:
            continue
        if isinstance(row, dict):
            rows.append(row)
    return rows, size <= window


def row_time(row):
    """The row's timestamp as an epoch, None without a readable one."""
    try:
        stamp = datetime.datetime.fromisoformat(row["timestamp"].replace("Z", "+00:00"))
    except (KeyError, AttributeError, ValueError):
        return None
    if stamp.tzinfo is None:
        stamp = stamp.replace(tzinfo=datetime.timezone.utc)
    return stamp.timestamp()


def rows_back_to(path, since):
    """The rows at the end of a transcript, far enough back that the first dated one is older than `since`."""
    window = TAIL
    while True:
        rows, whole = tail_rows(path, window)
        oldest = next((stamp for stamp in map(row_time, rows) if stamp is not None), None)
        if whole or (oldest is not None and oldest < since):
            return rows
        window *= 2


def hit_usage_limit(transcript_path, agent, since):
    """Whether the agent's transcript has a usage limit row at or after `since`."""
    if not transcript_path:
        return False
    path = pathlib.Path(transcript_path)
    if not path.name.startswith("agent-"):
        path = path.with_suffix("") / "subagents" / f"agent-{agent}.jsonl"
    for row in rows_back_to(path, since):
        if row.get("apiError") == USAGE_LIMIT:
            stamp = row_time(row)
            if stamp is not None and stamp >= since:
                return True
    return False


def hook():
    event = json.load(sys.stdin)
    tool = event["tool_name"]
    if tool not in TOOLS:
        return
    session, agent = event["session_id"], event.get("agent_id") or "main"
    limit = setting("FOOTY_PLANNER_LIMIT", 1800)
    warn = setting("FOOTY_PLANNER_WARN", max(limit - 360, limit * 4 // 5))
    allowed_writes = setting("FOOTY_PLANNER_WRITES", 3)
    pause = setting("FOOTY_PLANNER_PAUSE", 300)

    folder = state_dir()
    folder.mkdir(parents=True, exist_ok=True)
    # Calls made side by side run their hooks side by side: one at a time on the state, until the process ends.
    fcntl.flock(os.open(folder, os.O_RDONLY), fcntl.LOCK_EX)
    now = clock_now()
    record = folder / f"{session}.{agent}.json"
    if record.exists():
        state = json.loads(record.read_text())
    else:
        state = {"active": 0.0, "last": now, "warned": False, "denied": 0, "writes": 0}

    gap = now - state["last"]
    if gap > 0 and not hit_usage_limit(event.get("transcript_path"), agent, state["last"]):
        state["active"] += min(gap, pause)
    state["last"] = now
    state["limit"] = limit

    refusal = None
    if state["active"] >= limit:
        if tool != "Write":
            state["denied"] += 1
            refusal = "deny"
        elif state["writes"] < allowed_writes:
            state["writes"] += 1
        else:
            refusal = "over"
    elif state["active"] >= warn and tool != "Write" and not state["warned"]:
        state["warned"] = True
        refusal = "warn"

    with tempfile.NamedTemporaryFile("w", dir=folder, suffix=".tmp", delete=False) as file:
        json.dump(state, file)
    os.replace(file.name, record)
    if refusal is None:
        return

    stamp = datetime.datetime.fromtimestamp(now, datetime.timezone.utc).isoformat(timespec="seconds")
    with open(folder / "clock.log", "a") as log:
        log.write(f"{stamp} {session} {agent} {refusal} active={int(state['active'])} tool={tool}\n")
    reason = REASONS[refusal].format(used=int(state["active"] // 60), total=limit // 60)
    print(json.dumps({"hookSpecificOutput": {"hookEventName": "PreToolUse", "permissionDecision": "deny",
                                             "permissionDecisionReason": reason}}))


def agent_state(transcript, now):
    """The state and its detail, as the status line shows them."""
    rows, _ = tail_rows(transcript)
    turns = [row for row in rows if row.get("type") in ("assistant", "user")]
    last = turns[-1] if turns else None
    if last and last["type"] == "assistant" and last.get("apiError"):
        if last["apiError"] != USAGE_LIMIT:
            return "error", str(last["apiError"])
        try:
            resets = datetime.datetime.fromtimestamp(last["apiErrorParams"]["rate_limit_info"]["resetsAt"])
            return "limit", f"resets={resets.astimezone().isoformat(timespec='seconds')}"
        except (KeyError, TypeError, ValueError, OverflowError, OSError):
            return "limit", "resets=unknown"
    # Without a turn in the tail (large request rows of a running call) the newest row of any type dates it.
    stamps = [stamp for stamp in map(row_time, [last] if last else rows) if stamp is not None]
    return "active", f"idle={max(0, int(now - stamps[-1]))}s" if stamps else "idle=unknown"


def started(transcript):
    """When the agent started: the first timestamp of its transcript, else the file's modification time."""
    with open(transcript, "rb") as file:
        for line in file:
            try:
                stamp = row_time(json.loads(line))
            except (ValueError, TypeError):
                continue
            if stamp is not None:
                return stamp
    return transcript.stat().st_mtime


def read_object(path):
    try:
        value = json.loads(path.read_text())
    except (OSError, ValueError):
        return {}
    return value if isinstance(value, dict) else {}


def clock_of(session, agent):
    folder = state_dir()
    record = folder / f"{session}.{agent}.json"
    if not record.exists():
        others = sorted(folder.glob(f"*.{glob.escape(agent)}.json"), key=lambda path: path.stat().st_mtime)
        if not others:
            return "-"
        record = others[-1]
    state = read_object(record)
    try:
        return f"{int(state['active'])}s/{int(state['limit'])}s"
    except (KeyError, TypeError, ValueError):
        return "-"


def status(scratchpad, wanted):
    scratchpad = pathlib.Path(os.path.abspath(scratchpad))
    session, slug = scratchpad.parent.name, scratchpad.parent.parent.name
    projects = os.environ.get("FOOTY_CLOCK_PROJECTS") or pathlib.Path.home() / ".claude" / "projects"
    folder = pathlib.Path(projects) / slug / session / "subagents"
    transcripts = {path.stem.removeprefix("agent-"): path for path in folder.glob("agent-*.jsonl")}
    if not transcripts:
        print(f"agents  unknown: no transcripts at {folder}")
        return
    listed = [agent for agent in dict.fromkeys(wanted or transcripts) if agent in transcripts]
    now = clock_now()
    for agent in sorted(listed, key=lambda name: (started(transcripts[name]), name)):
        meta = read_object(transcripts[agent].with_suffix(".meta.json"))
        state, detail = agent_state(transcripts[agent], now)
        description = " ".join(str(meta.get("description", "")).split())
        print(f"agent   {agent} {meta.get('agentType', '-')} {state} {detail} clock={clock_of(session, agent)} "
              f'"{description}"')
    for agent in dict.fromkeys(wanted):
        if agent not in transcripts:
            print(f"agents  unknown: no transcript of {agent} at {folder}")


def main(argv):
    if argv[:1] == ["hook"]:
        # A broken clock never blocks a planner: whatever goes wrong, the call is allowed.
        try:
            hook()
        except Exception:
            pass
        return 0
    if argv[:2] == ["status", "--scratchpad"] and len(argv) > 2 and not any(a.startswith("-") for a in argv[2:]):
        status(argv[2], argv[3:])
        return 0
    print("usage: agent-clock.py hook\n       agent-clock.py status --scratchpad <scratchpad dir> [<agent-id> ...]",
          file=sys.stderr)
    return 2


if __name__ == "__main__":
    sys.exit(main(sys.argv[1:]))
