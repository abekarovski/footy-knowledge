---
name: footy-refine-issue
description: Updates an existing GitHub issue's description and implementation plan in the Footy Knowledge quiz repo (abekarovski/footy-knowledge) from new input — use whenever the user wants to refine, revise, update, or change the scope/description/plan of an existing footy-knowledge GitHub issue by number, e.g. after descoping something, adding a requirement, or reacting to feedback. Not for North Plan Digital or Zoho Sprints tickets.
argument-hint: <issue-id> <what should change>
---

# footy-refine-issue

Revises an existing issue's **description** and **implementation plan** in
`abekarovski/footy-knowledge` to reflect new input. For "the ticket needs to change", not for a
new ticket (`footy-create-issue` does that).

**Never run `git checkout`/`switch`/`pull`/`stash`/`worktree` or `docker compose` as part of this
skill.** It only reads and edits an issue through `gh`.

## 0. Locate the checkout

```bash
bash "$(readlink -f ~/.claude/skills/footy-refine-issue)/../_shared/repo-root.sh" 2>/dev/null \
  || bash .claude/skills/_shared/repo-root.sh
```

If both fail, stop (no checkout on this machine). Otherwise the printed path is `$REPO_ROOT`;
write it out literally. Every `gh` command takes `-R abekarovski/footy-knowledge`.

## 1. Parse the arguments

The first whitespace-separated token of `$ARGUMENTS` is the issue id; the rest is the refinement
instructions. If it doesn't start with a number, stop and ask for the issue id.

## 2. Pull the current state

```
gh issue view <issue-id> -R abekarovski/footy-knowledge --json number,title,body,comments,labels,url
```

Extract the title and body, and the most recent plan comment (headed "Context" / "Recommended
approach" / "Critical files to modify" / "Tests" / "Verification", or "Revised Implementation
Plan"). No plan comment: revise only the description and skip step 4.

## 3. Revise the description

One Agent call, `subagent_type: "general-purpose"`, `model: "haiku"`, with a self-contained
prompt: the current title and body in full, the refinement instructions verbatim, and the
instruction to **edit, not replace**: keep everything the instructions don't touch, change only
what they call for. Output: `TITLE: ...` on its own line, then the complete revised body. Plain,
direct, no emojis, no AI attribution.

Write the body to a scratchpad file and update the issue (this replaces the body outright, so it
must be the complete description):
```
gh issue edit <issue-id> -R abekarovski/footy-knowledge --title "<title>" --body-file <file>
```

## 4. Revise the plan (skip when step 2 found none)

One Agent call, `subagent_type: "footy-planner"` (Opus, read only), with: the current plan in
full, the revised description from step 3, the refinement instructions verbatim, `$REPO_ROOT`
written out, and the instruction to re-check the plan's assumptions against the current code
(it may have changed since) and return a complete revised plan in the same structure, not a diff.

Post it as a **new** comment (the old one stays as history), headed
`## Revised Implementation Plan (refinement: <one-line reason>)`:
```
gh issue comment <issue-id> -R abekarovski/footy-knowledge --body-file <file>
```

## 5. Report, and leave the status alone

Report what changed (description, plan or no plan to revise) and the issue URL. **Never move the
status**: a ticket can be refined in any column.
