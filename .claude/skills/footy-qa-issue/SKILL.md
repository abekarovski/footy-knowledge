---
name: footy-qa-issue
description: Runs targeted QA on the pull request of a GitHub issue in the Footy Knowledge quiz repo (abekarovski/footy-knowledge) — checks the branch out in its own worktree and Docker stack, runs the Pest tests the PR changed or added and the affected ones plus the static checks (Pint, Larastan, vue-tsc) for its changed files, never the full suite (that runs only before a production release), walks the changed flow in the browser when it is player-facing, and comments the result on the issue. Use whenever the user asks to QA, test, or verify a footy-knowledge GitHub issue by number. Not for North Plan Digital or Zoho Sprints tickets.
argument-hint: <issue-id>
---

# footy-qa-issue

Runs targeted QA on the PR of issue `$ARGUMENTS` in `abekarovski/footy-knowledge`: only the Pest
tests the PR changed or added and the affected ones plus the static checks of the files it changed,
by the "Targeted runs" rules of `worktree-conventions.md`. The full suite (`checks`, `e2e`) is
never run here: it runs only before a production release, in `footy-deploy --production`. Steps in
order.

Playwright is not part of issue work: `footy-work-issue`, `footy-resume-issue`,
`footy-qa-issue` and their agents write no browser spec and no screenshot baseline and run no
Playwright spec (owner decision 2026-12-05, #103). `src/e2e` holds only the smoke set
(`smoke.spec.ts`), the bundle budget checks (`budget.spec.ts`) and the build tools (`tools/`).
The smoke set and the budget checks run only in the production gate (`full-suite.sh`); the tools
are not part of it and are run by hand.

## 0. Locate the checkout

```bash
bash "$(readlink -f ~/.claude/skills/footy-qa-issue)/../_shared/repo-root.sh" 2>/dev/null \
  || bash .claude/skills/_shared/repo-root.sh
```

If both fail, stop. Otherwise the printed path is `$REPO_ROOT`; write it out literally in every
command and prompt. Every `gh` command takes `-R abekarovski/footy-knowledge`. Read
`$REPO_ROOT/.claude/skills/_shared/worktree-conventions.md`.

The issue id must be below 10000 (port scheme); stop otherwise. This run's port is
`20000 + $ARGUMENTS`, its worktree `$WORKTREES_DIR/qa-$ARGUMENTS`, where
`WORKTREES_DIR=<parent of $REPO_ROOT>/footy-knowledge-worktrees`.

## 1. Find the PR

```
gh pr list -R abekarovski/footy-knowledge --search "head:$ARGUMENTS-" --json number,headRefName,url,title
```

Keep only results whose `headRefName` starts with `$ARGUMENTS-`. None: stop, nothing to QA. More
than one: ask which. Note the PR number, URL and `headRefName`, and whether the PR is
player-facing: `gh pr diff <n> -R abekarovski/footy-knowledge --name-only` touches
`src/resources/js/`, `src/resources/css/`, `src/resources/views/`, `src/resources/sw/`, or an API
route the Vue app calls.

Then build the targeted commands: take the file list of that same `gh pr diff <n> --name-only`
and pick the Pest test files, Pint, Larastan and vue-tsc runs from it by the rules of
"Targeted runs" in `worktree-conventions.md`, with `<worktree>` = the QA worktree
`<WORKTREES_DIR>/qa-<id>` and this run's port. Write each command out in full, with absolute
paths, for step 2. The build gets no command of its own: step 2's `up` runs `npm run build` and
this run changes no file after it, so a successful `up` is the build check. When no command applies
(for example docs or skill files only), there is nothing to run: the result says
"no targeted tests: <reason>".

Test selection is the written mapping of 'Targeted runs' and nothing else: Pest test files and
static checks. Never add a test file, a check or a run beyond it, not to be safe and not because
it is cheap.

## 2. Build and run the targeted commands with one Haiku agent

One Agent call, `subagent_type: "general-purpose"`, `model: "haiku"` (a mechanical pass). Its
prompt is self-contained, with every path and number written out:

- The issue number, PR number and URL, branch name.
- Create the QA worktree, detached at the remote branch (the branch itself is usually checked out
  in the `footy-work-issue` worktree, and git won't check out one branch twice; QA never commits):
  ```
  mkdir -p <WORKTREES_DIR>
  git -C <REPO_ROOT> fetch origin <branch>
  bash <REPO_ROOT>/.claude/skills/_shared/issue-stack.sh down <WORKTREES_DIR>/qa-<id> <port> 2>/dev/null || true
  git -C <REPO_ROOT> worktree remove --force <WORKTREES_DIR>/qa-<id> 2>/dev/null || true
  git -C <REPO_ROOT> worktree add --detach <WORKTREES_DIR>/qa-<id> origin/<branch>
  ```
  (the `down` and `remove` clear what an earlier QA run left behind.)
- Bring up its stack, then run exactly the targeted commands of step 1, listed verbatim in the
  prompt, each as its own command, reading the full output:
  ```
  bash <REPO_ROOT>/.claude/skills/_shared/issue-stack.sh up <WORKTREES_DIR>/qa-<id> <port>
  <the targeted commands of step 1>
  ```
  `up` runs `npm run build`: its success is the build check, so no separate build command runs.
  Never `issue-stack.sh checks` or `e2e`, never `./e2e.sh`, never `artisan test` without a test
  file or `--filter` (with or without `--parallel`), never a bare `pint --test`. A command not in
  the list is not run. When step 1 found no command, only `up`
  runs.
- Rules, verbatim: "Never run `git checkout`, `git switch`, `git pull` or `git stash` in
  <REPO_ROOT>, and never run `docker compose` yourself: only through issue-stack.sh, only with
  this worktree and port. Don't edit any file. Leave the stack running when you finish."
- Report precisely: whether `up` succeeded (its `npm run build` is the build check); for each
  targeted command its exact text and result line (Pest `Tests: N passed`, Pint, Larastan,
  typecheck) and, for each failure, the failing test or error lines.

## 3. Walk the flow in the browser (player-facing PRs only)

A player-facing acceptance criterion is verified by the browser walk (`browser-walk.md`),
also when an older issue or plan asks for a Playwright spec. A missing browser spec is never a
finding.

When step 1 found the PR player-facing, walk the flow it changes yourself on
`http://localhost:<port>` with the `claude-in-chrome` skill: register a fresh account with an
`@e2e.test` email (`artisan e2e:prune` removes those), do what the issue's acceptance criteria
describe, and check the result against them, the texts against `docs/reference/artifact.html`
and the look against the issue's text. For that walk, the detection rule in
`$REPO_ROOT/.claude/skills/_shared/browser-walk.md` picks the method: the Chrome extension when it
finds it connected, otherwise that file's headless Playwright fallback; record its
`Walk method:` line. Note exactly what was clicked and what happened. A walk through the headless
Playwright fallback counts as a completed walk; only a walk neither method could run counts as
not done (`Browser walk: not done (<reason>)`), never as passed. Read every fallback PNG here,
before step 4's `issue-stack.sh down` deletes the stack's state directory; the result line names
the directory as it was, no copy is made.

## 4. Remove the QA worktree and stack

```
bash <REPO_ROOT>/.claude/skills/_shared/issue-stack.sh down <WORKTREES_DIR>/qa-<id> <port>
git -C <REPO_ROOT> worktree remove --force <WORKTREES_DIR>/qa-<id>
```

## 5. Post the result on the issue (not the PR)

QA passes only when `up` succeeded, every targeted command of step 1 passed, and the browser walk
(when applicable) matched the acceptance criteria. A PR with nothing to run says
"no targeted tests: <reason>" and passes on `up` and the walk. Never call something passed that
didn't pass; a partial or unclear report is a failure.

- Passed: `gh issue comment $ARGUMENTS -R abekarovski/footy-knowledge --body-file <file>` with
  one line citing the targeted tests, e.g. "QA passed (targeted, tree `<12>`): Pest
  tests/Feature/FooTest.php 12/12; Pint (3 files); Larastan; typecheck; build; walk: <result>.
  Full suite: before the production release (`/footy-deploy --production`)."
  (the tree: `git -C <REPO_ROOT> rev-parse 'origin/<branch>^{tree}'`, first 12 characters) and, for a player-facing PR, the `Walk method:` line and the `Browser walk:`
  result line of `browser-walk.md`.
- Failed: the same command with exactly what failed: which step, expected vs. actual, the failing
  tests or findings.

## 6. Leave the status alone

This skill never moves the board status. `footy-work-issue` and `footy-resume-issue` run the same
QA inline and act on the outcome (`_shared/issue-status-mapping.md`).
