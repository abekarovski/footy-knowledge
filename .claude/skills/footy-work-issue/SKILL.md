---
name: footy-work-issue
description: Implements a GitHub issue end-to-end for the Footy Knowledge quiz repo (abekarovski/footy-knowledge) — creates an isolated git worktree off main with its own Docker stack, dispatches parallel footy-coder agents (Sonnet) to write the tests first and then the code, verifies with targeted tests and static checks for the changed files, a code review of the local change and a browser walk (no full suite: it runs only before a production release), then commits, opens a PR and posts that review on it (review and targeted QA run again on the PR only when the code changed after the verification), sends every failure back to development (up to 3 fix rounds, each verified again) and finally merges and deploys the issue to staging through footy-deploy, so it ends live on staging. Use whenever the user says to work on, implement, or pick up a footy-knowledge GitHub issue by number. Safe to run concurrently on several issues. Not for North Plan Digital or Zoho Sprints tickets.
argument-hint: <issue-id>
---

# footy-work-issue

Implements issue `$ARGUMENTS` of `abekarovski/footy-knowledge`, from a worktree off `main` with
its own Docker stack to a reviewed, QA'd, merged pull request that is deployed on staging. Steps
in order; don't skip or reorder them, and don't write the implementation yourself (step 5).

**Unattended to the end.** Invoking this skill is the go to implement, fix, push, merge and deploy
to staging (never production). Don't stop at an open PR and don't ask for permission on the way.
The only questions are open plan questions (step 1) and the ones `footy-deploy` itself asks. Fix
rounds (3 per run), giving up, merging main and the deploy are defined in
`$REPO_ROOT/.claude/skills/_shared/ship-to-staging.md`: read it after step 0.

**Runs concurrently with other footy-* runs.** Read
`$REPO_ROOT/.claude/skills/_shared/worktree-conventions.md` after step 0. The core rules: never
run `git checkout`/`switch`/`pull`/`stash` in the main checkout (it carries the user's
uncommitted work), and never run `docker compose` against the main stack. From step 3 on,
everything happens in this run's worktree and through `issue-stack.sh` on this run's port.

## 0. Locate the checkout

```bash
bash "$(readlink -f ~/.claude/skills/footy-work-issue)/../_shared/repo-root.sh" 2>/dev/null \
  || bash .claude/skills/_shared/repo-root.sh
```

If both fail, stop. Otherwise the printed path is `$REPO_ROOT`; write it out literally in every
command and prompt. Every `gh` command takes `-R abekarovski/footy-knowledge`.

The issue id must be below 10000; stop otherwise. This run's port is `10000 + <issue-id>`.
`WORKTREES_DIR` is `<parent of $REPO_ROOT>/footy-knowledge-worktrees`, `S` is
`$REPO_ROOT/.claude/skills/_shared/issue-stack.sh`.

## 1. Pull the issue's full context

```
gh issue view $ARGUMENTS -R abekarovski/footy-knowledge --json number,title,body,comments,labels,url,state
```

Stop if it is closed. Take the title and body, and the most recent plan comment (from
`footy-create-issue`, headed "Context" / "Recommended approach" / … , or a later "Revised
Implementation Plan" from `footy-refine-issue`): it is the primary technical direction. No plan:
work from the title and body. If the plan lists open questions that change what gets built, ask
the user before step 3.

Check there is no PR yet: `gh pr list -R abekarovski/footy-knowledge --search "head:$ARGUMENTS-" --state all --json number,headRefName,state`
(results whose `headRefName` starts with `$ARGUMENTS-`). An open one means the issue was already
worked: stop and point to `footy-resume-issue`.

## 2. Derive the branch name

`<issue-id>-<kebab-case-title>`: lowercase, only `a-z0-9-`, repeated hyphens collapsed, the slug
cut to about 50 characters at a hyphen. Issue 42 "Add a daily puzzle" becomes
`42-add-a-daily-puzzle`. It is also the worktree name.

## 3. Create the worktree and its stack

```
mkdir -p <WORKTREES_DIR>
git -C <REPO_ROOT> fetch origin main
git -C <REPO_ROOT> worktree add <WORKTREES_DIR>/<branch> -b <branch> origin/main
bash <S> up <WORKTREES_DIR>/<branch> <port>
```

`up` must end with `up      footy-<port>: http://localhost:<port>`. If it fails (port held by
another process, build error), stop and report; remove the worktree (nothing of value is in it
yet): `bash <S> down …` then `git -C <REPO_ROOT> worktree remove <WORKTREES_DIR>/<branch>` and
`git -C <REPO_ROOT> branch -D <branch>`.

## 4. Mark the issue In progress

Follow "How a skill moves the status" in `$REPO_ROOT/.claude/skills/_shared/issue-status-mapping.md`
for the `footy-work-issue` "work is starting" row (`In progress`). Read the ids from
`github-project-config.json` every time.

## 5. Dispatch the coding to parallel footy-coder agents — don't write the code yourself

Split the plan into workstreams that touch separate files (e.g. migration + model, game logic +
Pest tests, controller + request + route, Vue page + Playwright spec) and send **all Agent calls
in one message**, each `subagent_type: "footy-coder"` (defined in
`$REPO_ROOT/.claude/agents/footy-coder.md`: Sonnet, test first, no commits). A small or linear
change gets one agent; the coding is still delegated.

Each prompt is self-contained:
- The issue title, body and acceptance criteria, and the plan's slice for this workstream.
- The files this agent owns (no two agents share a file) and what the others are doing.
- The worktree `<WORKTREES_DIR>/<branch>`, the port, and the stack script `<S>`, written out.
- Test first: the failing Pest test / Playwright spec it writes before the code.
- The answer rule, verbatim: "Answers never reach the browser before they are revealed:
  `Puzzle::$solution` and `Round::$secret` are hidden from serialisation (tested). Keep it that
  way for every new field and endpoint."

When agents propose changes to files they didn't own, apply them through one more footy-coder
call that owns those files.

## 6. Verify it yourself

Every failure in this step that goes back to a footy-coder agent starts a fix round (3 per run,
`ship-to-staging.md`); with no round left, "Give up" there.

Don't trust an agent's "it passes". First a targeted loop over what the branch changed, then the
code review of the local change, the review against the acceptance criteria and the walk. This
run never runs the full suite (`checks`, or `e2e` without spec files): it runs only before a
production release, in `footy-deploy --production`. From the worktree's stack:

```
bash <S> up <WORKTREES_DIR>/<branch> <port>    # picks up new migrations, seeders, packages
```

**Targeted loop.** List the files the branch changed and pick the commands by the rules of
"Targeted runs" in `$REPO_ROOT/.claude/skills/_shared/worktree-conventions.md` (the changed-file
listing, Pest test files, Playwright specs, Pint, Larastan, vue-tsc, and the test files that use
a changed test support file), with `<worktree>` = `<WORKTREES_DIR>/<branch>`. Run each as its own
command and note its exact command and result totals. Before the first command of the loop, run
`bash <S> tree <WORKTREES_DIR>/<branch> <port>` and note the hash as `<tree-before>` (see "Verified
tree"). A change with no test file of its own and
none found by those rules (CSS only, config, docs, skill files) gets only the static checks for
its file types; the review below decides whether a test is missing. A failure goes back to a
footy-coder agent (step 5) with the exact output; then list the changed files again and rerun the
loop.

**Code review.** When the loop passes, review the local change. First mark the untracked files
intent-to-add; the review reads `git diff HEAD`, which leaves untracked files out, and coders
never commit, so every new file would go unreviewed:

```
git -C <WORKTREES_DIR>/<branch> ls-files -z --others --exclude-standard | xargs -0 -r git -C <WORKTREES_DIR>/<branch> add -N --
```

Nothing is committed or pushed yet, so no `--comment`: Skill tool, `skill: "code-review"`,
`args: "<WORKTREES_DIR>/<branch>"`. Its summary says what it reviewed: that scope must name
`<WORKTREES_DIR>/<branch>` and a non-empty change. A review of anything else (such as the main
checkout `$REPO_ROOT`) or of an empty diff doesn't count: run the footy-reviewer fallback below
instead.
Only if that skill is unusable, or its review doesn't count: one Agent call
`subagent_type: "footy-reviewer"` with the worktree path `<WORKTREES_DIR>/<branch>`, the issue
and plan, and `$REPO_ROOT`; there is no PR yet, so the prompt tells it to read the change with
`git -C <WORKTREES_DIR>/<branch> diff $(git -C <WORKTREES_DIR>/<branch> merge-base origin/main HEAD)`
and `git -C <WORKTREES_DIR>/<branch> ls-files --others --exclude-standard`. Decide the verdict
yourself: it passes when there are no correctness bugs, security issues, answer-rule leaks,
missing tests or other high-severity findings; style and simplification suggestions don't block.
When unsure, it blocks. Blocking findings go to a footy-coder agent (step 5) with the findings
verbatim; then the targeted loop, then the code review again on the new diff. Write every finding
of the last review, blocking or not, each with its `file:line`, to a scratchpad file, noted as
`<review-file>` ("No findings." when there are none); step 12 posts it on the PR.

**Review and walk.** Read the diff (`git -C <worktree> diff` and untracked files) against the
acceptance criteria: every criterion has a test, and the tests were added before or with the
code. When the change is player-facing (`src/resources/js`, `src/resources/css`, `src/e2e`, or an
API the Vue app calls), walk the flow on `http://localhost:<port>` with the `claude-in-chrome`
skill: register an `@e2e.test` account, do what the acceptance criteria describe, compare texts
with `docs/reference/artifact.html` and the look with the issue's text. For that walk, the
detection rule in `$REPO_ROOT/.claude/skills/_shared/browser-walk.md` picks the method: the Chrome
extension when it finds it connected, otherwise that file's headless Playwright fallback; record
its `Walk method:` line. When no spec ran in the loop since the last frontend change, build first:
`bash <S> compose <WORKTREES_DIR>/<branch> <port> run --rm -T --no-deps npm run build`. A failure
goes back to a footy-coder agent (step 5) with the exact output; then the targeted loop, then the
code review again on the new diff (it rewrites `<review-file>`), then the review and walk again.
Any code change after the code review goes through the code review again before the tree is
recorded.

**Verified tree.** Only when the loop, the code review, and the review and walk pass, run the
tree command again, after the last targeted command and the walk:

```
bash <S> tree   <WORKTREES_DIR>/<branch> <port>    # note the hash as <verified-tree>
```

`<tree-before>` (taken before the first command of the last passing loop) and `<verified-tree>`
must be the same hash. When they differ, a file git doesn't ignore changed while the commands ran
(a build or test output that is not ignored, a late edit): find the cause, then run the loop, the
code review and the walk again with a new `<tree-before>`. Never record a hash that differs.

Note `<verified-tree>`, the exact targeted commands that ran and their totals (Pest N/N, specs
N/N, the Pint file count, Larastan and typecheck results); steps 10, 12 and 13 use them. The
commands are the ones of the last passing loop: when a later change reran only part of it, rerun
the rest first, so every noted command passed on `<verified-tree>`.

## 7. Pre-commit checks

- `git -C <worktree> status` and the full diff: no secrets, keys, `.env` content or generated
  files (`src/public/build`, `vendor`, `node_modules`, `storage/e2e`) staged. Remove and report
  anything like that. A file step 6 marked intent-to-add (`A` in the second column of
  `git status --porcelain`) that must not be committed is unmarked with
  `git -C <worktree> rm --cached -- <file>` (the file stays on disk).
- No AI attribution in code, comments or docs.

## 8. Commit

Stage the files by name (`git -C <worktree> add <files>`), never `git add -A`. Message:
- Subject `[<issue-id>] <short imperative summary>`.
- Blank line, then what changed and why, specifically.
- No `Co-Authored-By` or any other attribution line.

## 9. Leave the app running for the user

The stack is up on this branch's code. After the commit run `bash <S> up …` once more (it
rebuilds the frontend and migrates) and check `curl -fsS http://localhost:<port>/up`. Never push
a branch whose checks fail (the one exception is the draft PR of "Give up",
`ship-to-staging.md`). Tell the user the URL: `http://localhost:<port>` (plain http, its own
database with the prototype content).

## 10. Push and open the PR

```
git -C <worktree> push -u origin <branch>
cd <worktree> && gh pr create -R abekarovski/footy-knowledge --head <branch> --base main --title "[<issue-id>] <short title>" --body-file <file>
```

The body (scratchpad file) starts with `Closes #<issue-id>`, then a summary of the change and the
verification (the targeted runs of step 6: each command's files and totals, the static checks, and
for a player-facing change the `Walk method:` line and the `Browser walk:` result line of
`browser-walk.md`; the full suite is not run here). No AI attribution or "generated with" line.

## 11. Post the PR link on the issue

```
gh issue comment $ARGUMENTS -R abekarovski/footy-knowledge --body "Opened PR #<pr-number>: <pr-url>"
```

## 12. Post the step 6 review; review and QA again only when the code changed

Step 6 reviewed and verified the local change. Don't invoke `footy-review-issue` or
`footy-qa-issue` (they would run one after the other, and QA would build a second worktree and
stack). Check whether the pushed code is exactly what step 6 verified:

```
git -C <worktree> rev-parse 'HEAD^{tree}'            # equals <verified-tree>
git -C <worktree> status --porcelain                 # prints nothing
git -C <worktree> rev-parse HEAD origin/<branch>     # the same commit twice
```

- **All three hold (code unchanged since the verification):** no QA agent and no new review. Post
  the step 6 review on the PR:
  `gh pr comment <pr-number> -R abekarovski/footy-knowledge --body-file <review-file>`.
  Both verdicts come from step 6: the review verdict from its last code review, the QA verdict
  from the targeted runs (the noted commands and totals, `<verified-tree>`).
- **Any of them differs (code changed since the verification):** the code step 6 verified is not
  the code on the PR, so the targeted runs and the review run again. In **one message**, dispatch
  the QA agent first, then invoke the review; wait for both.

**QA** (only when the code changed since the verification) — list the changed files again and
build the targeted commands by the rules of "Targeted runs" in `worktree-conventions.md`. One Agent
call, `subagent_type: "general-purpose"`, `model: "haiku"`, self-contained: the worktree and port
written out; run those commands, listed verbatim in the prompt, each as its own command, and read
the full output; never run `bash <S> checks` or `bash <S> e2e` without spec files; don't edit
files, don't run git or `docker compose` directly; report each command with its result line (test
totals, Pint and Larastan result, typecheck result) and every failure's test and error lines.
QA passes only when every listed command passed; a partial or unclear report is a failure. When no
command applies, QA says "no targeted tests: <reason>".

**Review** (only when the code changed since the verification) — Skill tool,
`skill: "code-review"`, `args: "<pr-url> --comment"`. Only if that skill is unusable: one Agent call
`subagent_type: "footy-reviewer"` with the PR, the issue and plan, and `$REPO_ROOT`; post its
findings with `gh pr comment <n> -R abekarovski/footy-knowledge --body-file <file>`.
Decide the verdict yourself: it passes when there are no correctness bugs, security issues,
answer-rule leaks, missing tests or other high-severity findings; style and simplification
suggestions don't block. When unsure, it blocks.

## 13. A short comment for each check that passed

A few lines, no report. A failure gets no comment here (step 14 covers it). After a fix round, comment only for the pushed
code that passed.
- Review passed: on the PR (`gh pr comment`) and the issue (`gh issue comment`), e.g.
  "Review passed, no blocking findings."
- QA passed: on the issue only, citing the targeted tests and the tree, e.g. "QA passed
  (targeted, tree `<first 12 characters of the tree>`): Pest tests/Feature/FooTest.php 12/12; e2e
  e2e/foo.spec.ts 8/8; Pint (3 files); Larastan; typecheck; walk: <result>. Full suite: before the
  production release (`/footy-deploy --production`)." The tree is `<verified-tree>` without a QA
  agent, the pushed tree with one. Leave out the commands that did not run, and the walk for a
  change that is not player-facing.

## 14. Act on the combined outcome

- **Both passed:** move the status to `Ready for merge` (`issue-status-mapping.md`), then step 15.
- **Either failed, a fix round left:** the status stays `In progress`. Send exactly what failed
  (the review findings with `file:line`, the failing targeted tests or checks with their errors)
  to footy-coder agents (step 5), then run steps 6 to 9 again (a new commit
  `[<issue-id>] <what was fixed>`), `git -C <worktree> push origin <branch>` (no second PR; steps
  10 and 11 are done), and steps 12 to 14 again.
- **Either failed, no round left:** "Give up" in `ship-to-staging.md` (draft PR, `On hold`, the
  work order comment). The run ends there.

## 15. Merge main in and deploy to staging

"Bring the branch up to date with main", then "Deploy to staging", both in `ship-to-staging.md`.
`footy-deploy` merges the PR, follows the staging run, verifies it, closes the issue, moves it to
`Done` and removes the worktree and stack.

## 16. Report

"Final report" in `ship-to-staging.md`. When the run did not end with `DONE`: say first that the
issue is not on staging and why, then the PR URL, the worktree path, `http://localhost:<port>` and
the next command.
