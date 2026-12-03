#!/usr/bin/env python3
"""plan-status.py: whether a footy-knowledge issue already has an implementation plan that is still current.

Usage: python3 -I .claude/skills/_shared/plan-status.py <issue-id> --out <dir>

Only comments of the repository owner count: the repository is public and the footy skills run unattended.
The plan is the latest such comment that starts with the marker "<!-- footy-plan base=<sha> -->" or with a plan
heading ("# Plan...", "## Implementation plan", "## Revised Implementation Plan...", "## Context").

First line of the output:
  plan    none               no plan comment
  plan    current <url>      reuse it
  plan    stale <url>        plan again; the "reason" lines say why:
      the issue description was edited after the plan
      the issue was refined after the plan        (a later comment starting "<!-- footy-refine -->")
      the plan names no file of the repository
      changed since the plan: <files>             files the plan names (full path, path without src/, or a file
                                                  name only one file has) that differ between the plan's base and
                                                  origin/main. CLAUDE.md and README.md don't count.
The base is the marker's sha, else origin/main as it was when the comment was posted.

Written into <dir>: issue.md (title, state, URL, description), followups.md (the owner's comments after the plan,
or all of them without a plan) and, when there is a plan, plan.md.

Exit 0 answered, 1 a git or GitHub read failed, 2 usage. Changes nothing but <dir> and refs (git fetch).
"""
import json
import pathlib
import re
import subprocess
import sys

MARKER = re.compile(r"\A\s*<!--\s*footy-plan\s+base=([0-9a-f]{7,40})\s*-->")
HEADING = re.compile(r"\A#{1,3}\s+(plan\b|implementation plan\b|revised implementation plan\b|context\b)", re.I)
REFINE = re.compile(r"\A\s*<!--\s*footy-refine\s*-->")
NEVER_STALE = {"CLAUDE.md", "README.md"}
QUERY = """query($owner: String!, $name: String!, $id: Int!) {
  repository(owner: $owner, name: $name) { issue(number: $id) {
    title body state url lastEditedAt
    comments(last: 100) { nodes { authorAssociation createdAt url body } }
  } }
}"""


class ReadFailed(Exception):
    pass


def run(*args):
    done = subprocess.run(args, capture_output=True, text=True)
    if done.returncode != 0:
        raise ReadFailed(f"{' '.join(args[:4])} failed: {done.stderr.strip()}")
    return done.stdout


def is_plan(body):
    return bool(MARKER.match(body) or HEADING.match(body.lstrip()))


def named_files(text, files):
    """The files of the repository the text names."""
    names = {}
    for path in files:
        names.setdefault(path.rsplit("/", 1)[-1], []).append(path)

    def mentions(token, boundary):
        return re.search(rf"(?<![{boundary}]){re.escape(token)}(?![\w-])", text) is not None

    found = set()
    for path in files:
        short = path.removeprefix("src/")
        name = path.rsplit("/", 1)[-1]
        if mentions(path, r"\w.-") or (short != path and "/" in short and mentions(short, r"\w.-")):
            found.add(path)
        elif "." in name and len(names[name]) == 1 and mentions(name, r"\w./-"):
            found.add(path)
    return found


def main(argv):
    if len(argv) != 3 or not argv[0].isdigit() or argv[1] != "--out":
        print("usage: plan-status.py <issue-id> --out <dir>", file=sys.stderr)
        return 2
    issue_id, out = argv[0], pathlib.Path(argv[2])
    here = pathlib.Path(__file__).resolve().parent
    owner, name = json.loads((here / "github-project-config.json").read_text())["repo"].split("/")

    def git(*args):
        return run("git", "-C", str(here), *args)

    answer = json.loads(run("gh", "api", "graphql", "-f", f"query={QUERY}", "-f", f"owner={owner}",
                            "-f", f"name={name}", "-F", f"id={issue_id}"))
    issue = answer["data"]["repository"]["issue"]
    comments = [c for c in issue["comments"]["nodes"] if c["authorAssociation"] == "OWNER"]
    plans = [i for i, c in enumerate(comments) if is_plan(c["body"])]
    plan = comments[plans[-1]] if plans else None
    later = comments[plans[-1] + 1:] if plans else comments

    out.mkdir(parents=True, exist_ok=True)
    (out / "plan.md").unlink(missing_ok=True)
    (out / "issue.md").write_text(
        f"# #{issue_id} {issue['title']}\n\nState: {issue['state']}\n{issue['url']}\n\n{issue['body']}\n")
    (out / "followups.md").write_text(
        "".join(f"## Owner comment, {c['createdAt']}\n\n{c['body']}\n\n" for c in later))
    if plan is None:
        print("plan    none")
        return 0
    (out / "plan.md").write_text(plan["body"] + "\n")

    git("fetch", "--quiet", "origin", "main")
    marker = MARKER.match(plan["body"])
    if marker:
        base = git("rev-parse", "--verify", f"{marker.group(1)}^{{commit}}").strip()
    else:
        base = git("rev-list", "-1", "--first-parent", f"--before={plan['createdAt']}", "origin/main").strip()
        if not base:
            raise ReadFailed(f"origin/main has no commit before {plan['createdAt']}")

    reasons = []
    # GitHub's timestamps are all UTC "YYYY-MM-DDTHH:MM:SSZ", so they compare as text.
    if issue["lastEditedAt"] and issue["lastEditedAt"] > plan["createdAt"]:
        reasons.append("the issue description was edited after the plan")
    if any(REFINE.match(c["body"]) for c in later):
        reasons.append("the issue was refined after the plan")
    files = set()
    for ref in (base, "origin/main"):
        files.update(git("ls-tree", "-r", "--name-only", "--full-tree", ref).splitlines())
    named = named_files(plan["body"], files) - NEVER_STALE
    if not named:
        reasons.append("the plan names no file of the repository")
    changed = set(git("diff", "--name-only", "--no-renames", base, "origin/main").splitlines())
    if named & changed:
        reasons.append("changed since the plan: " + " ".join(sorted(named & changed)))

    print(f"plan    {'stale' if reasons else 'current'} {plan['url']}")
    for reason in reasons:
        print(f"reason  {reason}")
    print(f"base    {base[:12]}")
    return 0


if __name__ == "__main__":
    try:
        sys.exit(main(sys.argv[1:]))
    except (ReadFailed, KeyError, TypeError, ValueError) as error:
        print(f"FAIL    {error}", file=sys.stderr)
        sys.exit(1)
