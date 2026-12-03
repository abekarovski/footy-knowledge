---
name: footy-resume-issue
description: Resumes work on a GitHub issue in the Footy Knowledge quiz repo (abekarovski/footy-knowledge) that's On hold (its PR failed review and/or QA) — picks the existing branch back up in its worktree and Docker stack, has footy-coder agents fix exactly what failed (test first), verifies with targeted tests and static checks for the changed files and a code review of the fix (no full suite: it runs only before a production release), pushes to the existing PR and posts that review (review and targeted QA run again on the PR only when the code changed after the verification), sends every new failure back to development (up to 3 fix rounds, each verified again) and finally merges and deploys the issue to staging through footy-deploy, so it ends live on staging. Use whenever the user says to resume, retry, fix up, or pick back up an on-hold footy-knowledge GitHub issue by number. Not for North Plan Digital or Zoho Sprints tickets.
argument-hint: <issue-id>
---

# footy-resume-issue

Resumes issue `$ARGUMENTS` of `abekarovski/footy-knowledge` after `footy-work-issue` (or an earlier
`footy-resume-issue`) put it `On hold` because review or QA failed. Not a fresh start: the branch,
PR and probably the worktree and stack exist; the job is to fix exactly what was flagged. Steps in
order; don't write the fix yourself (step 6).

**Unattended to the end.** As `footy-work-issue`: invoking this skill is the go to fix, push, merge
and deploy to staging (never production). Fix rounds (3 per run; fixing the work order is not one),
giving up, merging main and the deploy are defined in
`$REPO_ROOT/.claude/skills/_shared/ship-to-staging.md`: read it after step 0. The PR may be a draft
(a run that gave up); it stays one until both checks pass.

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
recent On hold comment** (posted by "Give up" of `ship-to-staging.md` in an earlier work or resume run): that is the work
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

Every failure in this step that goes back to a footy-coder agent starts a fix round (3 per run,
`ship-to-staging.md`); with no round left, "Give up" there.

The same order and commands as `footy-work-issue` step 6, on `<WORKTREE>`: `up`, then the
targeted loop, then the code review of the local fix, the review of the work order and the walk,
then the verified tree. No full suite: it runs only before a production release, in
`footy-deploy --production`.

```
bash <S> up <WORKTREE> <port>
```

**Targeted loop.** List the files the branch changed and pick the Pest test files, spec files,
Pint, Larastan and vue-tsc runs from that list by the rules of "Targeted runs" in
`$REPO_ROOT/.claude/skills/_shared/worktree-conventions.md`, with `<worktree>` = `<WORKTREE>`.
Add every test and spec the work order names as failing. Only those run; the loop never runs
`checks`, an `e2e` without spec files, Pest without a test file or Pint without a PHP file (a
bare `artisan test` or `pint --test` is a full run). Note each command and its result totals.
Before the first command of the loop, run `bash <S> tree <WORKTREE> <port>` and note the hash as
`<tree-before>` (see "Verified tree"). A
failure goes back to a footy-coder agent (step 6) with the exact output; then the loop again.

**Code review.** When the loop passes, review the local fix as in `footy-work-issue` step 6.
First mark the untracked files intent-to-add; the review reads `git diff HEAD`, which leaves
untracked files out, and coders never commit, so every new file would go unreviewed:

```
git -C <WORKTREE> ls-files -z --others --exclude-standard | xargs -0 -r git -C <WORKTREE> add -N --
```

Nothing new is committed or pushed yet, so no `--comment`: Skill tool, `skill: "code-review"`,
`args: "<WORKTREE>"`. Its summary says what it reviewed: that scope must name `<WORKTREE>` and a
non-empty change. A review of anything else (such as the main checkout `$REPO_ROOT`) or of an
empty diff doesn't count: run the footy-reviewer fallback instead. Only if that skill is
unusable, or its review doesn't count: one Agent call
`subagent_type: "footy-reviewer"` with the worktree path `<WORKTREE>`, the issue and plan, the
work order and `$REPO_ROOT`; the prompt tells it to read the change with
`git -C <WORKTREE> diff $(git -C <WORKTREE> merge-base origin/main HEAD)` and
`git -C <WORKTREE> ls-files --others --exclude-standard`. Decide the verdict with the rule of
`footy-work-issue` step 6: it passes when there are no correctness bugs, security issues,
answer-rule leaks, missing tests or other high-severity findings; style and simplification
suggestions don't block. When unsure, it blocks. Blocking findings go to a footy-coder agent
(step 6) with the findings verbatim; then the targeted loop, then the code review again on the new
diff. Write every finding of the last review, blocking or not, each with its `file:line`, to a
scratchpad file, noted as `<review-file>` ("No findings." when there are none); step 13 posts it
on the PR.

**Review and walk.** Check every item of the work order is addressed. When the failure or the
fix is player-facing, walk the flow on `http://localhost:<port>` with the `claude-in-chrome`
skill (an `@e2e.test` account). For that walk, the detection rule in
`$REPO_ROOT/.claude/skills/_shared/browser-walk.md` picks the method: the Chrome extension when it
finds it connected, otherwise that file's headless Playwright fallback; record its
`Walk method:` line. When no spec ran in the loop since the last frontend change,
build first: `bash <S> compose <WORKTREE> <port> run --rm -T --no-deps npm run build`. A failure
goes back to a footy-coder agent (step 6) with the exact output; then the targeted loop, then the
code review again on the new diff (it rewrites `<review-file>`), then the review and walk again.
Any code change after the code review goes through the code review again before the tree is
recorded.

**Verified tree.** Only when the loop, the code review, and the review and walk pass, run the
tree command again, after the last targeted command and the walk:

```
bash <S> tree <WORKTREE> <port>    # note the hash as <verified-tree>
```

`<tree-before>` (taken before the first command of the last passing loop) and `<verified-tree>`
must be the same hash. When they differ, a file git doesn't ignore changed while the commands ran
(a build or test output that is not ignored, a late edit): find the cause, then run the loop, the
code review and the walk again with a new `<tree-before>`. Never record a hash that differs.

Note `<verified-tree>`, the exact targeted commands that ran and their totals for steps 13 and 14.
The commands are the ones of the last passing loop: when a later change reran only part of it,
rerun the rest first, so every noted command passed on `<verified-tree>`.

## 8. Pre-commit checks

As `footy-work-issue` step 7: no secrets, `.env` content or generated files staged; an
intent-to-add file from step 7 that must not be committed is unmarked with
`git -C <WORKTREE> rm --cached -- <file>`; no AI attribution.

## 9. Commit

Stage files by name. Subject `[<issue-id>] <what was fixed>` (e.g.
`[42] Hide the round secret from the game resource`), not the original feature; body: what was
fixed and why, referring to the work order. No `Co-Authored-By` or other attribution line.

## 10. Leave the app running

`bash <S> up <WORKTREE> <port>` after the commit, check `curl -fsS http://localhost:<port>/up`,
give the user `http://localhost:<port>`. Never push failing checks (the one exception is "Give up",
`ship-to-staging.md`).

## 11. Push to the existing branch — no new PR

```
git -C <WORKTREE> push origin <branch>
```

The PR updates itself; never run `gh pr create` here.

## 12. Note the fix on the PR and the issue

```
gh pr comment <pr-number> -R abekarovski/footy-knowledge --body "Pushed a fix for the on-hold findings: <short summary>."
gh issue comment $ARGUMENTS -R abekarovski/footy-knowledge --body "Resumed and pushed a fix: <short summary>. Review and QA results follow."
```

For a player-facing fix the PR comment also carries the step 7 walk's `Walk method:` line and
the `Browser walk:` result line of `browser-walk.md`: write the body to a scratchpad file and post
it with `--body-file` instead of `--body`. No AI attribution or "generated with" line.

## 13. Post the step 7 review; review and QA again only when the code changed

Exactly as `footy-work-issue` step 12, with the step 7 review and verified tree. Check:

```
git -C <WORKTREE> rev-parse 'HEAD^{tree}'            # equals <verified-tree>
git -C <WORKTREE> status --porcelain                 # prints nothing
git -C <WORKTREE> rev-parse HEAD origin/<branch>     # the same commit twice
```

- **All three hold (code unchanged since the verification):** no QA agent and no new review. Post
  the step 7 review on the PR:
  `gh pr comment <pr-number> -R abekarovski/footy-knowledge --body-file <review-file>`.
  Both verdicts come from step 7: the review verdict from its last code review, the QA verdict
  from the targeted runs (the noted commands and totals, `<verified-tree>`).
- **Any of them differs (code changed since the verification):** in one message, the Haiku QA
  agent (the targeted commands rebuilt by the rules of "Targeted runs" in `worktree-conventions.md`,
  listed verbatim in its prompt, run on this worktree and port, never `checks` or an `e2e` without
  spec files, precise report) and the `code-review` skill on `<pr-url> --comment`
  (footy-reviewer fallback), as in `footy-work-issue` step 12.

Decide both verdicts yourself; unclear is a failure.

## 14. A short comment for each check that passed

As `footy-work-issue` step 13; without a QA agent the QA comment cites the step 7 targeted runs
and `<verified-tree>`.

## 15. Act on the combined outcome

- **Both passed:** when the PR is a draft, `gh pr ready <pr-number> -R abekarovski/footy-knowledge`.
  Move the status to `Ready for merge`, then step 16.
- **Either failed, a fix round left:** the status stays `In progress`. Send exactly what failed to
  footy-coder agents (step 6), then steps 7 to 10 again (a new commit), step 11, and steps 13 to 15
  again.
- **Either failed, no round left:** "Give up" in `ship-to-staging.md` (draft PR, `On hold`, one
  comment listing exactly what still fails, for the next run). The run ends there.

## 16. Merge main in and deploy to staging

"Bring the branch up to date with main", then "Deploy to staging", both in `ship-to-staging.md`.

## 17. Report

"Final report" in `ship-to-staging.md`. When the run did not end with `DONE`: say first that the
issue is not on staging and why, then the PR URL, the worktree path, `http://localhost:<port>` and
the next command.
