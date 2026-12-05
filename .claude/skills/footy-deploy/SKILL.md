---
name: footy-deploy
description: Deploys a GitHub issue of the Footy Knowledge quiz repo (abekarovski/footy-knowledge) end to end — checks its PR can be merged, merges it on GitHub (merge commit), follows the "Deploy to staging" workflow run until it finishes, verifies the run's "deployed <sha>" line and /up on staging, makes sure the issue is closed and Done on the board, comments the result on the issue and removes the issue's worktree and Docker stack. With --production it then runs the full suite (Pest, Pint, Larastan, vue-tsc, the Vite build, the browser smoke set and the bundle budget checks) on main's head, publishes the next release (vX.Y.Z patch + 1) only when the suite passes, and verifies the "Deploy to production" run and /up on production; --production alone releases main. Use whenever the user wants a footy-knowledge issue or PR merged, deployed, shipped or released, or main released to production ("deploy 33", "merge and deploy 33", "ship 33 to production", "release main to production"). Not for North Plan Digital or Zoho Sprints tickets.
argument-hint: <issue-id> [--production] [--force] [--tag vX.Y.Z] [--pr <n>] [--dry-run] | --production
---

# footy-deploy

Deploys issue `$ARGUMENTS` of `abekarovski/footy-knowledge`. Steps in order.

Staging deploys every push to `main`, production every published release (README "Deploy"). All the GitHub
work runs through one script, `deploy.sh` in this skill's `scripts/` (header: `--help` or `-h`, also after other
arguments, exit 0); its output also goes to `~/.local/state/claude-runs/footy-deploy-<first argument>-<time>.log`
(`none` when the first argument is missing or not `[a-z-]`), the path printed at the end of every run, `--help` and
argument errors (exit 2) included.

The release gate is `full-suite.sh` in the same `scripts/` (header: `--help`): `deploy.sh production` calls it, never
the issue skills. The post-deploy step is `sync-skills.sh` there (step 2, "Skills on this machine"). Tests:
`bash deploy/tests/run.sh` shellchecks the three scripts and runs `deploy/tests/footy-deploy.bats`,
`deploy/tests/full-suite.bats` and `deploy/tests/sync-skills.bats`.

## Arguments

- `<issue-id>`: merge its PR and deploy to staging.
- `--production`: after staging, run the full suite on main's head and, when it passes, release to production.
  Without an issue id: the same for main's head only (steps 0, 3 and 4).
- `--force`: merge although the issue is not `Ready for merge` on the board. Only when the user typed it or
  answered so in step 1.
- `--tag vX.Y.Z`: the release tag instead of the patch + 1 of GitHub's latest release.
- `--pr <n>`: the PR to merge when the issue has several open ones.
- `--dry-run`: steps 0, 1 and, with `--production`, `deploy.sh production --dry-run`. Changes nothing, runs no
  cleanup, runs no suite (it prints `dry-run: would run the full suite on <sha12>`) and never waits: `production --dry-run` does not wait for main's staging run to appear, and on one still
  going prints `dry-run: staging run <id> of main's head is <status>; would wait for it, then publish <tag>`, exit 0.

## Rules

- Invoking the skill is the go to merge and, with `--production`, to publish the release. `footy-work-issue` and
  `footy-resume-issue` invoke it with the issue id only (`_shared/ship-to-staging.md`); invoking them is the go to
  merge and deploy to staging. Nothing else needs a
  question except a `DECIDE` line or several PRs (step 1).
- Merge and release only through `deploy.sh`: it merges with a merge commit at the head commit it checked
  (`--match-head-commit`), never `--admin`, never `--squash`. Never `gh pr merge`, `gh release create`,
  `gh run rerun`, `gh workflow run` or `deploy/deploy.sh` by hand.
- A failed deploy is reported, never retried on its own. The user decides between a fix (`/footy-resume-issue`)
  and a rerun (`gh run rerun <run-id> -R abekarovski/footy-knowledge`). When that rerun line is printed for the
  user, it also goes on the clipboard right after:
  `python3 -I ~/.claude/skills/clipboard/scripts/copy.py "gh run rerun <run-id> -R abekarovski/footy-knowledge"`
  (on `not copied: <reason>`, say so in one line).
- Run the skill from the main checkout or any directory outside the issue's worktree
  (`<parent of $REPO_ROOT>/footy-knowledge-worktrees/<issue-id>-*` or `qa-<issue-id>`). From inside it,
  `deploy.sh staging` skips the cleanup (step 2) so the session keeps its directory.
- `deploy.sh` waits up to 70 minutes for a run (up to 30 min queued behind another run of the same concurrency
  group, up to 30 min of job with the 15 min lock wait inside it, 10 min slack), measured by the clock. `production`
  also runs the full suite before the release: Pest, the static checks (Pint, Larastan, vue-tsc, the Vite build) and
  the browser smoke set with the bundle budget checks. The suite takes minutes and has no timeout of its own. A
  `--production` run takes the suite's time plus up to 70 min for a staging run still going plus up to 70 min for
  the production run. Run `staging` and `production` with Bash `run_in_background: true` and wait for the
  notification; never poll its output, never kill the suite for being slow.
- The suite is the only full run of the tests, and the only run of the browser smoke set and the bundle budget
  checks. Never run `issue-stack.sh checks` or `e2e`, or `full-suite.sh`, outside `deploy.sh production`, unless the
  user asks for it.
- No AI attribution in comments or anything else posted.

## 0. Locate the checkout

```bash
bash "$(readlink -f ~/.claude/skills/footy-deploy)/../_shared/repo-root.sh" 2>/dev/null \
  || bash .claude/skills/_shared/repo-root.sh
```

If both fail, stop. Otherwise the printed path is `$REPO_ROOT`; write it out literally in every command.
`D=$REPO_ROOT/.claude/skills/footy-deploy/scripts/deploy.sh`.

## 1. Check the PR

```bash
bash <D> check <issue-id> [--pr <n>] [--force]
```

It finds the PR on branch `<issue-id>-*` whose head is in this repository (a PR from a fork is never a candidate
and gets a `WARN` line): the open one; without an open one, the last merged one. For a merged PR of an open issue it
reads the issue's timeline: when the issue was reopened after that merge (the latest `reopened` event is later than
the PR's `mergedAt`), the PR belongs to the earlier work and the follow-up has no PR yet: `DECIDE` exit 3 without
`--pr`. With `--pr <n>` of that PR, step 2 follows its deploy but leaves the issue open, its board status and labels
as they are, and runs no cleanup. An open issue never reopened after the merge (a re-run after `PENDING`, or after a
failed close) and a closed issue follow the merged PR and close it as usual. It prints one line per check:
base `main`, not a draft, no conflicts, merge state, behind main, checks, requested changes, the staging runner
online (any runner with the label `staging` online passes), and the issue's board status. GitHub computes
`mergeable` and the merge state lazily: the gate reads the PR up to 7 times 5 s apart while either is `UNKNOWN`; a
merge state still `UNKNOWN` with `mergeable` `MERGEABLE` is a `WARN`, not a `FAIL`.

Board 4 wins. When the issue's item on board 4 has a Status, that Status decides: `Ready for merge` passes
(`ok      board: Ready for merge`), any other is `DECIDE`, and a leftover `status:ready-for-merge` label does not
override it. Only when the issue is not on board 4 or its item there has no Status, the label fallback of
`_shared/issue-status-mapping.md` (set by `footy-work-issue`/`footy-resume-issue` when `gh project` failed) counts:
the label `status:ready-for-merge` passes (`ok      board: Ready for merge (label status:ready-for-merge)`). Any
other label counts for nothing.

| Exit | Meaning | Do |
|---|---|---|
| 0 `READY` | can be merged (board 4 `Ready for merge`, or no Status there and the label `status:ready-for-merge`) | step 2 |
| 0, PR already merged | nothing to merge (the issue is closed, was not reopened after the merge, or `--pr` named the merged PR) | step 2 follows its deploy run (on a re-run: again, and comments on the issue again) |
| 1 `FAIL` | blocked | Stop. Show the `FAIL` lines. A conflict (also merge state `DIRTY`) or a red check: `/footy-resume-issue <issue-id>`. Runner offline: README "Runners". |
| 1 `FAIL`, `--pr` | the `--pr` PR's branch is not `<issue-id>-*`, or it is from a fork | Stop. Show the line. |
| 1 `FAIL`, PR closed | the PR is neither open nor merged | Stop. Show the line. |
| 1 `FAIL could not read the board status` / `the labels` | the GraphQL board read or the label read (only made when board 4 has no Status) failed (also with `--force`) | Stop. Show the line; `gh auth status` (the `project` scope), then run again. |
| 1 `FAIL could not read PR #<n>` / `could not list the PRs of issue #<id>` / `the state of issue #<id>` / `the timeline of issue #<id>` | a GitHub read of the PR lookup, the gate or the merged-PR check failed (a `--pr` that does not exist is `could not read PR #<n>`) | Stop. Show the line and gh's error above it; check the number, then run again. |
| 3 `DECIDE` | board 4 has another Status, or it has none and the issue has no label `status:ready-for-merge` (review or QA has not passed) | `AskUserQuestion`: **Stop (Recommended)** or **Merge anyway** (then `--force`) |
| 3, several open PRs | | `AskUserQuestion` with the PRs; then `--pr <n>` |
| 3 `DECIDE  issue #<id> is open and has no open PR; its last merged PR #<m> was merged at <t>, before the issue was reopened at <r>. ...` | the issue was reopened after its last PR was merged, has no open PR and no `--pr` was given | `AskUserQuestion`: **Stop (Recommended)** (the follow-up work still needs its PR) or **Follow PR #<m>'s deploy** (then `--pr <m>`; the issue stays open) |
| 2 | a usage error, e.g. an option outside its command (`--pr`/`--force` only for `check` and `staging`; `--issue`/`--tag` only for `production`, which takes no positional issue id) | Fix the command line; the error is in the log too. |

A `WARN    branch is behind main ...` line (merge state `BEHIND`, or `behind main by N commit(s)` from comparing
main with the PR head: `main` is unprotected, so GitHub never reports `BEHIND`) or a
`WARN    could not check whether the branch is behind main` line does not block: say it in the report.

`--dry-run` stops here (with `--production`: run `bash <D> production --dry-run` and show it too).

## 2. Merge and deploy to staging

```bash
bash <D> staging <issue-id> [--pr <n>] [--force]      # run_in_background: true
```

It re-runs the step 1 checks, merges, finds the "Deploy to staging" run of the merge commit and follows it. When a
newer push to `main` replaced the waiting run (concurrency group `deploy-staging`), it follows the newer run whose
commit contains the merge (it looks at the newest 100 runs; when all of them are newer than the cancelled run and
none contains the merge, that is no answer, below). Success needs all of: the run concluded `success`, one of its job logs has
`deployed <sha>`, and `https://footy-knowledge.tail19737d.ts.net/up` answers 200. The job logs come from the jobs
API (`actions/runs/<id>/jobs`, then `actions/jobs/<job>/logs`), not `gh run view --log` (gh 2.46.0 printed 0 lines
for run 46305765728, whose job log has the line). They are read up to 6 times 10 s apart and `/up` up to 3 times
5 s apart; these are re-reads, not a deploy retry. Then it closes the issue when
the PR body did not (`Closes #<id>`), sets `Done` on board 4 itself and reads the item back (the board's built-in
workflows are disabled: nothing else moves a closed issue), removes every `status:*` label but `status:done`,
comments the result on the issue (`PR #<n> was already merged; ...` when this run did not merge it), prints `DONE`
and runs `_shared/cleanup-issue.sh <issue-id>`. When the board move fails (item-add, item-edit or the read-back), it
uses the label fallback of `_shared/issue-status-mapping.md`: `status:done` on, every other `status:*` label off,
`WARN    board move failed; used the label fallback status:done`. A failed close still gets the `Done` move. On a
failure it comments the failure with the last 25 lines of the failed job's log (the job that concluded `failure`,
else the last job), in a code fence longer than any run of backticks in them (a failed comment is a `WARN` line),
and exits 1.

With `--pr` of a PR merged before the issue was reopened (step 1), it follows and verifies the deploy, comments the
result and prints `DONE`, but prints
`WARN    issue #<id> stays open: this run merged nothing (it followed PR #<m>'s deploy)` instead of the close and
`Done` move, and `WARN    cleanup skipped: issue #<id> stays open ...` instead of the cleanup (the worktree may hold
the follow-up work): put both into the report.

Run it from the main checkout or another directory outside the issue's worktree (Rules). When the current
directory is inside `footy-knowledge-worktrees/<issue-id>-*` or `qa-<issue-id>`, it skips the cleanup with
`WARN    cleanup skipped: the current directory <dir> is inside the issue's worktree; run cleanup-issue.sh <issue-id> from elsewhere`
and still exits 0: put the line into the report, then print the line for the developer to run from another
directory, `$REPO_ROOT` written out:

```
! bash <REPO_ROOT>/.claude/skills/_shared/cleanup-issue.sh <issue-id>
```

and put it on the clipboard right after with `python3 -I ~/.claude/skills/clipboard/scripts/copy.py "<line>"` (on
`not copied: <reason>`, say so in one line).

`cleanup-issue.sh` removes the worktrees `<issue-id>-*` and `qa-<issue-id>` and deletes their branches: with
`git branch -D` when the branch has a merged PR, else with `-d` (git refuses unmerged work). So before it,
`deploy.sh` checks the branch of each of those worktrees that has a merged PR: every commit on it must be in the
history of one of its merged PRs' heads (a head the local repository lacks is fetched from `origin pull/<n>/head`).
A branch without a merged PR is not checked; a local branch without a worktree is never touched by
`cleanup-issue.sh`. When a check fails it skips the cleanup, still exits 0, and prints one of:

- `WARN    cleanup skipped: local branch <b> has N commit(s) not in PR #<m>; push or drop them, then run cleanup-issue.sh <issue-id>`
- `WARN    cleanup skipped: the head of PR #<m> (<sha>) is not in the local repository, even after fetching pull/<m>/head; ...`
- `WARN    cleanup skipped: could not read the merged PRs of local branch <b> ...` or `could not count the commits ...`

Put the line into the report and say which commits are local only (`git -C <REPO_ROOT> log --oneline <head>..<b>`);
the developer decides. Once they are pushed or dropped, print the same `! bash ... cleanup-issue.sh <issue-id>` line
as above and put it on the clipboard.

- Exit 0 `DONE`: read the cleanup lines after `DONE`, then step 3 (with `--production`) or step 4. A
  `WARN    could not close issue ...`, `WARN    board: the item reads ...`, `WARN    board move failed; used the
  label fallback status:done`, `WARN    ... the label(s) ... from issue ...` or `WARN    could not comment ...`
  line means the deploy is verified but that GitHub write failed: the deploy counts; put the line into the report.
- Exit 1 `FAIL    merge of PR #<n> refused (head moved or GitHub refused): nothing was merged`: no `FAILED` line,
  nothing merged, deployed or commented. Stop; show the line and gh's error above it. Run the skill again (a push
  after the gate is checked anew, step 1).
- Exit 1 `FAILED`: the PR is merged but staging did not deploy it. Stop; report the `FAIL` line, the run URL and
  the failed log lines from the output. The script ran no cleanup; no production.
- Exit 1 `FAILED  PR #<n> is merged but its merge commit could not be read: follow the staging deploy by hand
  (<actions url>)` (6 reads failed or came back empty; commented on the issue): the PR is merged and staging deploys
  it, but the script did not follow the run. Stop; report the line and the URL; no production. Run the skill again
  later: it follows the merged PR's run.
- Exit 1 with a `FAIL` line and no `FAILED` line after the merge: no answer, so the deploy may be fine.
  `FAIL    no "deploy-on-staging.yml" run for <sha> appeared within 180s; GitHub may list it later: run the skill
  again to follow it`,
  `FAIL    could not list the deploy-on-staging.yml runs of <sha>`,
  `FAIL    could not read the staging run <id> (<url>)` (3 failed reads in a row),
  `FAIL    could not tell whether a newer run contains <sha> (compare failed|run list failed|all of the newest 100 ...
  runs are newer than run <id>); run <url> was cancelled`,
  `FAIL    could not read the job logs of run <id> (<url>)` (the 6th read failed too), or
  `FAIL    could not reach <url>/up from this machine (no HTTP answer); the run succeeded and its log has deployed <sha>`
  (no try answered 200 and the last one got no HTTP answer, e.g. this machine is off the tailnet that serves
  staging; a real HTTP code other than 200 on the last try is `FAILED`).
  Nothing was commented, closed or cleaned up; no production. Report the line and the errors above it. For `/up`:
  check `/up` from a machine on the tailnet (`tailscale status`); otherwise run the skill again: it follows the
  merged PR's run.
- Exit 4 `PENDING the staging run <url> is still going after 70 min; ...`: not a failure. The merge is done (when
  this run merged); nothing was commented, closed or cleaned up; no production. Report the line and the run URL and
  run the skill again with the same issue id once the run is further: the PR is merged by then, so the re-run follows
  it (no `--pr` needed: the issue was not reopened after the merge) and closes the issue and moves it to `Done`.
- Exit 1 or 3 from the step 1 checks (re-run before the merge): as in step 1.

The cleanup lines come from `cleanup-issue.sh` (it writes its own log too): it removes the `footy-work-issue`
worktree and its stack, a left-over `qa-<id>` one, and the local branch. `no worktree for issue` is fine. A `SKIP`
(uncommitted changes) or `KEPT` line and the `WARN    cleanup: ...` line go into the report as is; the deploy
still counts (exit 0). Never force the cleanup.

### Skills on this machine

Post-deployment on this machine includes the skills. After a verified deploy `deploy.sh` runs `sync-skills.sh`
(`staging`: after the cleanup, with the merge commit; `production`: after `DONE` or `NOTHING`). When the merge commit, or
`origin/main` beyond the main checkout, changes `.claude/skills/` or `.claude/agents/`, it fast-forwards the main
checkout to `origin/main` and runs `.claude/skills/install.sh` and `install.sh --check` there. It needs no question,
and it is the one pull in the main checkout the skills make. A sync that found a change and did not finish leaves
`.git/footy-sync-pending` in the main checkout, so the next run installs again. A
`skills  note: the pull also changed N file(s) outside .claude/; ...` line goes into the report too: the pull moves all
of main, and the local app stack is neither rebuilt nor migrated.

Its last `skills  ` line goes into the report:

- `skills  unchanged: nothing to pull or reinstall`
- `skills  done: main at <sha12>, skills installed and checked; ...`: say that sessions already running keep the old
  skill text until restarted, while the scripts they call changed at once.
- `skills  FAIL: ...` with `WARN    skills: sync-skills.sh exited N; the deploy itself succeeded`: the main checkout is
  not on `main`, cannot be fast-forwarded (diverged, local changes or ignored files in the way), a release suite or
  another sync holds its lock, the fetch failed or `install.sh --check` failed. Never stash, check out, reset or merge
  to get past it. Report the reason; once it is cleared, run
  `bash <REPO_ROOT>/.claude/skills/footy-deploy/scripts/sync-skills.sh` (the marker makes it install).

A failed, `PENDING` or unanswered deploy and `--dry-run` sync nothing.

## 3. Production (only with `--production`)

```bash
bash <D> production --issue <issue-id> [--tag vX.Y.Z]    # run_in_background: true; without an issue: no --issue
```

Order: main's head, the latest release, the tag, the staging run of main's head (waited for), the production runner,
then the full suite on main's head, then the release. The suite is `full-suite.sh <main's head sha>`: it fetches
`origin` (refs only), makes a detached worktree `<parent of $REPO_ROOT>/footy-knowledge-worktrees/release-gate` at
that commit, starts its stack on port 30000 through `issue-stack.sh`, and runs `checks` and then `e2e` without spec
files (no e2e when `checks` failed). `checks` is Pest, Pint, Larastan, vue-tsc and the Vite build; `e2e` without spec
files is the browser smoke set (`src/e2e/smoke.spec.ts`) and the bundle budget checks (`src/e2e/budget.spec.ts`) in
chromium. It prints each step's start and end time. It runs on the machine that runs `deploy.sh`, which needs Docker
and a main checkout that `init.sh` has set up. Its log is `~/.local/state/claude-runs/footy-suite-<time>.log` (the
path is the first line it prints). `--dry-run` prints `dry-run: would run the full suite on <sha12>` and runs nothing.

- Pass: the last suite line is `suite   pass <sha12>`; the stack and the worktree are removed. `deploy.sh` then reads the
  production runner and main's head again. A runner that went offline is `FAIL    runner production is offline`
  (nothing released). When main moved on, `WARN    main moved to <sha12> during the suite; releasing the tested
  <sha12>`: the release is still the tested commit (`--target`); the newer commit goes out with the next release. Put
  the WARN into the report.
- `FAIL    full suite failed on <sha12>: nothing was released` (exit 1, no `FAILED` line, no issue comment): the
  suite's last line is `suite   FAIL <sha12>: <up|checks|e2e> failed` (exit 2 of `full-suite.sh`, a setup error such
  as a commit the repository does not have, is the same FAIL line; so is the lock below). Nothing was published. The Docker stack is
  stopped and removed (a failing `down` is a `WARN`); only the worktree is kept: the Playwright report is
  `<parent of $REPO_ROOT>/footy-knowledge-worktrees/release-gate/src/storage/e2e/report/index.html`, the Pest and
  check output is in the suite log; the suite prints the `git worktree remove` line that removes the worktree (the
  next suite run also clears it first). Stop; report the failing step, the failing test or check lines from the
  output and the log path. After a fix is merged to `main` (`/footy-resume-issue`, then `/footy-deploy <id>`), run
  `/footy-deploy --production` again: it runs the whole suite again on the new head. Never release past a failed suite
  by hand.
- One suite at a time: `full-suite.sh` takes an exclusive lock on
  `<parent of $REPO_ROOT>/footy-knowledge-worktrees/.stacks/release-gate.lock` before it clears a leftover run, because
  every run uses the same worktree, stack and port 30000. While another run holds it, the suite prints
  `suite   another full-suite.sh run holds <lock path>; nothing started` and exits 2, so `deploy.sh` ends with
  `FAIL    full suite failed on <sha12>: nothing was released`; the run that holds the lock is not touched. Wait for
  that run to end (or stop it), then run again. A suite stopped by Ctrl-C or `kill` (INT, TERM) stops its stack, keeps
  the worktree, prints `suite   interrupted: stack stopped, worktree kept: <worktree>` and exits 130; the next run
  clears the worktree.

The latest release is GitHub's latest release (`repos/<repo>/releases/latest`, never a draft or a pre-release); a 404
there means no release yet (`latest  no release yet`), and then the default tag needs `--tag`. Another error is
`FAIL    could not read the latest release: nothing was released`. It refuses when main's head has no
successful staging run (it waits up to 180 s for that run to appear and while it is still going; still going after
70 min is `PENDING the staging run <url> of main's head ...; nothing was released`, exit 4: run the skill again
later), when the tag
exists (only a 404 counts as free; another error is `FAIL    could not read tag <x>: nothing was released`, exit 1:
run again), when the production runner is offline (any runner with the label `production` online passes), or when the
latest release tag is not `vX.Y.Z` and no `--tag` was given (`FAIL    latest release tag '<x>' is not vX.Y.Z; pass
--tag`, exit 1: ask for the tag, then run again with `--tag`). A failed read before the release (main's head, the
latest release or its commit, the staging run, 3 failed reads in a row of the staging run list or of the staging run
while waiting) is `FAIL    could not read ...: nothing was released` (or `could not list the deploy-on-staging.yml runs
of <sha>: nothing was released`), exit 1: run again. It prints the merged PRs since the latest release (`WARN    could not list the PRs since <tag>` when that read
fails; the release still goes ahead: say so in the report), publishes the release at main's head with generated
notes, follows the "Deploy to production" run, and checks `deployed <sha>` and `https://footy-knowledge.com/up`. A
`WARN    could not comment ...` line before `DONE` counts as in step 2.

When main is already the latest release, that release's own "Deploy to production" run decides (it waits up to
180 s for that run to appear, not with `--dry-run`; `FAIL    could not list the deploy-on-production.yml runs of
<sha>` after 3 failed reads in a row, exit 1: run again; with `--dry-run` and no run listed yet:
`dry-run: no "Deploy to production" run listed yet for <tag>`, exit 0):

- succeeded: `NOTHING main is already released as <tag>; ...`, exit 0: say so. With a `--tag` other than that
  release: `FAIL    main is already released as <tag>; --tag <x> not used`, exit 1 (nothing new to release).
- still queued or running: it follows and verifies that run like a fresh deploy (`DONE    <tag>: ...`, `FAILED` or
  `PENDING`), without a new release. A `--tag` other than that release is
  `FAIL    main is already released as <tag> (its run is still going); --tag <x> not used`, exit 1: run again
  without `--tag`.
- failed, cancelled or missing: `FAIL    <tag> is the latest release but its production run ended <x>: <url>` (or
  `... but it has no "Deploy to production" run`), exit 1. Stop; report the line and offer the choice in Rules (the
  rerun line for that run on the clipboard).

`FAIL    tag <tag> was taken while the suite ran: nothing was released` (exit 1, no `FAILED` line, no comment): the tag
is read again after the suite passed, with the same rule as before it (only a 404 counts as free; another error is
`FAIL    could not read tag <tag> after the suite: nothing was released`). Nothing was published. Run the skill again
(without `--tag`, or with a free one); it runs the suite again.

`FAIL    release <tag> not created: nothing was released` (exit 1, no `FAILED` line, no comment; the suite had passed): nothing was
published or deployed. Stop; show the line and gh's error above it; run the skill again (`--tag` when the tag
was the problem). `PENDING the production run <url> is still going after 70 min; ...` (exit 4, no comment): the
release is published and its run not finished; not a failure. Report it and run the skill again later: main is then
the latest release, so the re-run follows that run (above). After the release, a `FAIL` with no `FAILED` line
(`no "deploy-on-production.yml" run for <sha> appeared within 180s; ...`, `could not list the
deploy-on-production.yml runs ...`, `could not read the production run <id> ...`, `could not
tell whether a newer run contains ...`, `could not read the job logs of run <id> ...`, `could not reach
https://footy-knowledge.com/up from this machine (no HTTP answer) ...`) means no answer: no comment; report it and run
the skill again (it follows the release's run). Any other exit 1: stop and report as in step 2.

## 4. Report

A few lines: the PR and merge commit, the staging run URL and result, the cleanup result, the `skills  ` line, and with `--production`
the suite result (`suite   pass <sha12>` and the log path), the release tag, the PRs it ships, the production run URL and result. A failure first, with its cause from the
output and the choice in Rules: the printed `gh run rerun <run-id> -R abekarovski/footy-knowledge` line (the failed
run's id) goes on the clipboard right after with
`python3 -I ~/.claude/skills/clipboard/scripts/copy.py "<line>"`. The log path(s) at the end.
