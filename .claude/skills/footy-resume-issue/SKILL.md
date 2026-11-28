---
name: footy-resume-issue
description: Resumes work on a GitHub issue in the Footy Knowledge quiz repo (abekarovski/footy-knowledge) that's On hold (its PR failed review and/or QA) — picks the existing branch back up in its worktree and Docker stack, has footy-coder agents fix exactly what failed (test first), verifies, pushes to the existing PR, then re-runs review and QA. Use whenever the user says to resume, retry, fix up, or pick back up an on-hold footy-knowledge GitHub issue by number. Not for North Plan Digital or Zoho Sprints tickets.
argument-hint: <issue-id>
---

# footy-resume-issue

Resumes issue `$ARGUMENTS` of `abekarovski/footy-knowledge` after `footy-work-issue` (or an earlier
`footy-resume-issue`) put it `On hold` because review or QA failed. Not a fresh start: the branch,
PR and probably the worktree and stack exist; the job is to fix exactly what was flagged. Steps in
order; don't write the fix yourself (step 6).

**Runs concurrently with other footy-* runs.** Same rules as `footy-work-issue`
(`_shared/worktree-conventions.md`): never `git checkout`/`switch`/`pull`/`stash` in the main
checkout, never `docker compose` against the main stack; from step 3 on, everything happens in
this issue's worktree and through `issue-stack.sh` on its port.

## 0. Locate the checkout

```bash
bash "$(readlink -f ~/.claude/skills/footy-resume-issue)/../_shared/repo-root.sh" 2>/dev/null \
  || bash .claude/skills/_shared/repo-root.sh
```

If both fail, stop. Otherwise the printed path is `$REPO_ROOT`; write it out literally. Every
`gh` command takes `-R abekarovski/footy-knowledge`. The issue id must be below 10000; the port is
`10000 + <issue-id>` (the same as `footy-work-issue`'s). `WORKTREES_DIR` and `S` as there.

## 1. Find the PR and branch

```
gh pr list -R abekarovski/footy-knowledge --search "head:$ARGUMENTS-" --json number,headRefName,url,title
```

Keep only results whose `headRefName` starts with `$ARGUMENTS-`. None: stop (nothing to resume;
`footy-work-issue` is the one to run, or the PR is merged or closed). More than one: ask which.
Record the PR number, URL and branch.

## 2. Pull the issue's context and why it is on hold

```
gh issue view $ARGUMENTS -R abekarovski/footy-knowledge --json number,title,body,comments,labels,url
```

Take the title, body and latest plan comment as in `footy-work-issue` step 1. Then the **most
recent On hold comment** (posted by step 14/15 of the work or resume skill): that is the work
order, fix exactly what it lists. Comments the user or a reviewer added after it are part of the
work order too. When there is no such comment, rebuild the list from
`gh pr view <n> -R abekarovski/footy-knowledge --json comments,reviews` and
`gh pr checks <n> -R abekarovski/footy-knowledge` and state what you found before going on.

## 3. Reuse or recreate the worktree and stack — never a new branch

`WORKTREE=<WORKTREES_DIR>/<branch>`.

- **Exists:** bring it up to date with the remote:
  `git -C <WORKTREE> fetch origin` then `git -C <WORKTREE> pull --ff-only origin <branch>`.
  A non-fast-forward means local and remote differ: stop and report.
- **Missing:** `git -C <REPO_ROOT> fetch origin <branch>` then
  `git -C <REPO_ROOT> worktree add <WORKTREE> <branch>` (no `-b`, no `origin/main`).

Then `bash <S> up <WORKTREE> <port>` (restarts the existing stack on the current code, or builds
a new one).

## 4. Check for leftover state

`git -C <WORKTREE> status`: uncommitted changes that this run didn't make mean someone was fixing
it by hand. Stop and tell the user instead of overwriting them.

## 5. Mark the issue In progress

Via `$REPO_ROOT/.claude/skills/_shared/issue-status-mapping.md`, the `footy-resume-issue` "picked
back up" row (`In progress`).

## 6. Dispatch the fixes to parallel footy-coder agents — don't write them yourself

Split the work order into independent fixes (a review finding, a failing test) and send **all
Agent calls in one message**, each `subagent_type: "footy-coder"`. One fix: one agent, still
delegated. Each prompt is self-contained:
- The worktree, port and stack script, written out.
- The failure(s) this agent owns, **verbatim** from the work order, not a paraphrase and not the
  whole issue.
- Read the existing code first: this is a patch, not greenfield work.
- The files it owns (no two agents share one).
- Test first: a test that reproduces the failure and fails before the fix (when the finding is a
  bug or a missing test).
- The answer rule, verbatim: "Answers never reach the browser before they are revealed:
  `Puzzle::$solution` and `Round::$secret` are hidden from serialisation (tested). Keep it that
  way for every new field and endpoint."

## 7. Verify the fix yourself

```
bash <S> up     <WORKTREE> <port>
bash <S> checks <WORKTREE> <port>
bash <S> e2e    <WORKTREE> <port>
```

The whole suite, not only the touched tests: a fix can break something else. Check every item of
the work order is addressed. When the failure or the fix is player-facing, walk the flow on
`http://localhost:<port>` with the `claude-in-chrome` skill (an `@e2e.test` account).

## 8. Pre-commit checks

As `footy-work-issue` step 7: no secrets, `.env` content or generated files staged; no AI
attribution.

## 9. Commit

Stage files by name. Subject `[<issue-id>] <what was fixed>` (e.g.
`[42] Hide the round secret from the game resource`), not the original feature; body: what was
fixed and why, referring to the work order. No `Co-Authored-By` or other attribution line.

## 10. Leave the app running

`bash <S> up <WORKTREE> <port>` after the commit, check `curl -fsS http://localhost:<port>/up`,
give the user `http://localhost:<port>`. Never push failing checks.

## 11. Push to the existing branch — no new PR

```
git -C <WORKTREE> push origin <branch>
```

The PR updates itself; never run `gh pr create` here.

## 12. Note the fix on the PR and the issue

```
gh pr comment <pr-number> -R abekarovski/footy-knowledge --body "Pushed a fix for the on-hold findings: <short summary>."
gh issue comment $ARGUMENTS -R abekarovski/footy-knowledge --body "Resumed and pushed a fix: <short summary>. Re-running review and QA."
```

## 13. Review and QA together, in parallel

Exactly as `footy-work-issue` step 12: in one message, the Haiku QA agent (`checks` + `e2e` on
this worktree and port, precise report) and the `code-review` skill on `<pr-url> --comment`
(footy-reviewer fallback). Decide both verdicts yourself; unclear is a failure.

## 14. A short comment for each gate that passed

As `footy-work-issue` step 13.

## 15. Move the status by the combined outcome

- **Both passed:** `Ready for merge`.
- **Either failed again:** `On hold`, with one issue comment listing exactly what still fails, for
  the next run. Don't fix it again in this run; report to the user.

## 16. Leave the worktree and stack; give the cleanup line

As `footy-work-issue` step 15: path, URL, and the cleanup line on the clipboard:

```
! bash <REPO_ROOT>/.claude/skills/_shared/cleanup-issue.sh <issue-id>
```
