---
name: footy-review-issue
description: Runs a code review on the pull request of a GitHub issue in the Footy Knowledge quiz repo (abekarovski/footy-knowledge) and posts the findings as PR comments. Use whenever the user asks to review, code-review, or check the PR for a specific footy-knowledge GitHub issue by number. Not for North Plan Digital or Zoho Sprints tickets.
argument-hint: <issue-id>
---

You are running `footy-review-issue` for issue `$ARGUMENTS` in `abekarovski/footy-knowledge`.

Treat `$ARGUMENTS` as the issue id. Don't skip steps and don't invent data (PR numbers, findings,
status names): when a step can't be done as written, stop and say why.

**Never run `git checkout`/`switch`/`pull`/`stash`/`worktree` or `docker compose` as part of this
skill.** It only reads a PR through `gh`. Review runs no tests (no Pest, Pint, Larastan,
typecheck or build); it only reads the PR. A missing browser spec is never a finding.

## 0. Locate the checkout

```bash
bash "$(readlink -f ~/.claude/skills/footy-review-issue)/../_shared/repo-root.sh" 2>/dev/null \
  || bash .claude/skills/_shared/repo-root.sh
```

If both fail, stop. Otherwise the printed path is `$REPO_ROOT`; write it out literally. Every
`gh` command takes `-R abekarovski/footy-knowledge`.

## 1. Find the PR

`footy-work-issue` names branches `<issue-id>-<kebab-case-title>`:

```
gh pr list -R abekarovski/footy-knowledge --search "head:$ARGUMENTS-" --json number,headRefName,url,title
```

Keep only results whose `headRefName` starts with `$ARGUMENTS-` (the search also matches longer
numbers). None: stop and tell the user the issue has no open PR (run `footy-work-issue` first).
Never fall back to another PR, branch or the working tree. More than one: ask which.

## 2. Run the review with the `code-review` skill

Skill tool, `skill: "code-review"`, `args: "<pr-url> --comment"` (the full URL, so it can't
resolve against another repo). It posts its findings as inline PR comments. Then go to step 4.

## 3. Fallback, only when `code-review` is unusable (missing or errors out)

One Agent call, `subagent_type: "footy-reviewer"` (defined in
`$REPO_ROOT/.claude/agents/footy-reviewer.md`), with the PR number and URL, the issue's title,
body and latest plan comment (`gh issue view $ARGUMENTS -R abekarovski/footy-knowledge --json title,body,comments`),
`$REPO_ROOT` written out and a scratchpad findings file for it to write. Post that file:
```
gh pr comment <pr-number> -R abekarovski/footy-knowledge --body-file <file>
```

## 4. Note the review on the issue

```
gh issue comment $ARGUMENTS -R abekarovski/footy-knowledge --body "Code review completed on #<pr-number>: <pr-url>"
```

## Report

The PR reviewed, which path ran (skill or fallback), where the findings are, and the blocking
ones in one line each.

This skill never moves the board status. `footy-work-issue` and `footy-resume-issue` run the same
review inline and act on its outcome (`_shared/issue-status-mapping.md`).
