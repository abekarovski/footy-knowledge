---
name: footy-refine-issue
description: Updates an existing GitHub issue's description in the Footy Knowledge quiz repo (abekarovski/footy-knowledge) from new input and records the refinement as a comment; footy-work-issue plans from it when work starts. Use whenever the user wants to refine, revise, update, or change the scope or description of an existing footy-knowledge GitHub issue by number, e.g. after descoping something, adding a requirement, or reacting to feedback. Not for North Plan Digital or Zoho Sprints tickets.
argument-hint: <issue-id> <what should change>
---

# footy-refine-issue

Revises an existing issue's **description** in `abekarovski/footy-knowledge` to reflect new input.
It writes no plan: `footy-work-issue` plans the issue when work starts. For "the ticket needs to change", not for a
new ticket (`footy-create-issue` does that).

**Never run `git checkout`/`switch`/`pull`/`stash`/`worktree` or `docker compose` as part of this
skill.** It only reads, edits and comments on an issue through `gh`.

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
gh issue view <issue-id> -R abekarovski/footy-knowledge --json number,title,body,url
```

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

## 4. Record the refinement

One comment, written to a scratchpad file, so the next plan is made from it. The first line is the
marker, exactly:

```
<!-- footy-refine -->
## Refinement: <one-line reason>
```

then the refinement instructions and any decision the user made, in full. Earlier plan comments stay;
`plan-status.py` treats them as out of date after this.

```
gh issue comment <issue-id> -R abekarovski/footy-knowledge --body-file <file>
```

## 5. Report, and leave the status alone

Report what changed in the description and the issue URL. **Never move the status**: a ticket can
be refined in any column.
