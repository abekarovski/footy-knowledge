---
name: footy-resume-issue
description: Resumes work on a GitHub issue in the Footy Knowledge quiz repo (abekarovski/footy-knowledge) that's On hold (its PR failed review and/or QA) — picks the existing branch back up in its worktree and Docker stack, has footy-coder agents fix exactly what failed (test first), verifies with targeted Pest tests and static checks for the changed files and a code review of the fix (no full suite: it runs only before a production release), pushes to the existing PR and posts that review (review and targeted QA run again on the PR only when the code changed after the verification), sends every new failure back to development (up to 3 fix rounds, each verified again) and finally merges and deploys the issue to staging through footy-deploy, so it ends live on staging. Use whenever the user says to resume, retry, fix up, or pick back up an on-hold footy-knowledge GitHub issue by number. Not for North Plan Digital or Zoho Sprints tickets.
argument-hint: <issue-id>
model: claude-sonnet-5-5
---

# footy-resume-issue

Resumes issue `$ARGUMENTS` of `abekarovski/footy-knowledge` after `footy-work-issue` (or an earlier
`footy-resume-issue`) put it `On hold` because review or QA failed. Not a fresh start: the branch,
PR and probably the worktree and stack exist; the job is to fix exactly what was flagged. Steps in
order; don't write the fix yourself (step 6).

**You are the Sonnet orchestrator**, as in `footy-work-issue`: agents are picked and briefed by
`$REPO_ROOT/.claude/skills/_shared/agents.md` (read it after step 0).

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

## Phase times

As "Phase times" in `$REPO_ROOT/.claude/skills/footy-work-issue/SKILL.md`: at each boundary append
`<date -Is> <phase> start|end` to `<F>/phases.log` (`<F>` of step 2, one Bash call). This run's
phases: `coding` (first coder dispatched to last coder result of step 6), `verification` (step 7
without the walk, plus steps 13 and 14), `walk`, `deploy` (step 16) and `waiting` (around every
`AskUserQuestion`). `planning` is absent: this run plans nothing. Fix rounds add to `coding` and
`verification`. The report of step 17, and the one of "Give up", has the phase time table of that
section, without the `Planning` row. `Total without waiting for the owner` is the time from the first
line of the log to the last line minus the waits, not the sum of the phase rows; a wait is subtracted
only while nothing else of the run is working.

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

Run `plan-status.py` as in `footy-work-issue` step 1 (`<F>` there): it writes `issue.md`,
`followups.md` and `plan.md`. Fixing a work order needs no new plan, whatever the script says. Then
the **most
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
Agent calls in one message**, each `subagent_type: "footy-coder"`. A failure whose cause the work
order doesn't show goes to a `footy-investigator` first. One fix: one agent, still
delegated. Each prompt is self-contained:
- The worktree, port and stack script, written out.
- The failure(s) this agent owns, **verbatim** from the work order, not a paraphrase and not the
  whole issue.
- Read the existing code first: this is a patch, not greenfield work.
- The files it owns (no two agents share one).
- Test first: every API or server change starts with a failing Pest test, then the code. A
  player-facing change has no browser test: it is verified by the browser walk. When the finding is
  a bug or a missing test in API or server code, that Pest test reproduces the failure and fails
  before the fix.
- Run only the tests you wrote or changed. A failing Playwright spec named in an old work order is
  not run and no spec is written: fix the behaviour; the walk of step 7 checks it.
- The answer rule, verbatim: "Answers never reach the browser before they are revealed:
  `Puzzle::$solution` and `Round::$secret` are hidden from serialisation (tested). Keep it that
  way for every new field and endpoint."

## 7. Verify the fix yourself

Every failure in this step that goes back to a footy-coder agent starts a fix round (3 per run,
`ship-to-staging.md`); with no round left, "Give up" there.

The same order and agents as `footy-work-issue` step 6, on `<WORKTREE>`: `up`, then the
targeted loop and the code review of the local fix at the same time, then the review of the work
order, the build and the walk, then the verified tree. No full suite: `checks` and `e2e` belong to
the production gate (`full-suite.sh`), which runs only before a production release, in
`footy-deploy --production`.

```
bash <S> up <WORKTREE> <port>
```

**Targeted loop.** List the files the branch changed and pick the Pest test files, Pint, Larastan
and vue-tsc runs from that list by the rules of "Targeted runs" in
`$REPO_ROOT/.claude/skills/_shared/worktree-conventions.md`, with `<worktree>` = `<WORKTREE>`.
Add every Pest test the work order names as failing. A failing Playwright spec named in an old
work order is not run: its behaviour goes to the walk. Only those run; the loop never runs
`checks`, `e2e`, Pest without a test file or `--filter`, or Pint without a PHP file (`artisan test`
without either, with or without `--parallel`, or a bare `pint --test` is a full run). Before the
first command of the loop, run `bash <S> tree <WORKTREE> <port>` and note the hash as
`<tree-before>` (see "Verified tree"). The commands go to `footy-runner` agents as in
`footy-work-issue` step 6.

Test selection is the written mapping of 'Targeted runs' and nothing else: Pest test files and
static checks. Never add a test file, a check or a run beyond it, not to be safe and not because
it is cheap.

No test or static check runs twice on unchanged code in one run. A coder runs only the tests it
wrote or changed. The verification runs the affected set once. After a fix, only the commands
whose input changed run again: a Pest file when it or a file the mapping maps to it changed, Pint
on the PHP files changed since its pass, Larastan when a PHP file under `src/app/` or
`src/database/` changed, vue-tsc and the build when a frontend file changed (no separate build when
a successful `up` ran after that change).

**Code review.** In the same message, one Agent call `subagent_type: "footy-reviewer"` with the
worktree path `<WORKTREE>`, the files of `<F>`, the work order, `$REPO_ROOT` and the findings file
`<F>/review.md` (`<review-file>`; step 13 posts it on the PR); it reads the change with
`git -C <WORKTREE> diff $(git -C <WORKTREE> merge-base origin/main HEAD)` and
`git -C <WORKTREE> ls-files --others --exclude-standard`. The verdict rule, the joint fix round
and the re-review by the same reviewer are those of `footy-work-issue` step 6.

**Review and walk.** Check every item of the work order is addressed.
A player-facing acceptance criterion is verified by the browser walk (`browser-walk.md`),
also when an older issue or plan asks for a Playwright spec. A missing browser spec is never a
finding.

**Build.** `up` already runs `npm run build`: a successful `up` on the unchanged tree counts as the
build check, and no separate build runs then. A separate build only when a frontend file changed
after the last `up` (the files it applies to: "Targeted runs"), before the walk:
`bash <S> compose <WORKTREE> <port> run --rm -T --no-deps npm run build`; it is then the build check
and runs once per tree. An `up` that fails at its `npm run build` is a failed build.

When the failure or the fix is player-facing, walk the flow on `http://localhost:<port>` with the
`claude-in-chrome` skill (an `@e2e.test` account). For that walk, the detection rule in
`$REPO_ROOT/.claude/skills/_shared/browser-walk.md` picks the method: the Chrome extension when it
finds it connected, otherwise that file's headless Playwright fallback; record its
`Walk method:` line. A failure goes back to a footy-coder agent (step 6) with the exact output;
then the targeted commands whose input changed and the code review of the fix again, the build when
a frontend file changed after the last `up`, and the walk again when the fix is player-facing. Any
code change after the code review goes through the code review again before the tree is recorded.

**Verified tree.** Only when the loop, the code review, and the review and walk pass, run the
tree command again, after the last targeted command and the walk:

```
bash <S> tree <WORKTREE> <port>    # note the hash as <verified-tree>
```

`<tree-before>` (taken before the first command of the last passing loop; after a fix, before the
first command that runs again) and `<verified-tree>` must be the same hash. When they differ, a
file git doesn't ignore changed while the commands ran (a build or test output that is not ignored,
a late edit): find the cause, take a new `<tree-before>`, then run again the commands whose input
that change touched, the code review of it and, when it is player-facing, the walk. Never record a
hash that differs.

Note `<verified-tree>`, the exact targeted commands that passed and their totals for steps 13 and
14. A command that passed before a fix and whose input the fix did not change counts for
`<verified-tree>` and does not run again.

## 8. Pre-commit checks

As `footy-work-issue` step 7: no secrets, `.env` content or generated files staged; no AI
attribution.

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
- **Any of them differs (code changed since the verification):** in one message, the
  `footy-runner` agents (the targeted commands rebuilt by the rules of "Targeted runs" in
  `worktree-conventions.md`, only those whose input changed since their pass) and the
  `footy-reviewer` on the PR, as in `footy-work-issue` step 12.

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

"Final report" in `ship-to-staging.md`, with the phase time table ("Phase times" above). When the
run did not end with `DONE`: say first that the issue is not on staging and why, then the PR URL,
the worktree path, `http://localhost:<port>` and the next command.
