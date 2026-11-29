---
name: footy-deploy
description: Deploys a GitHub issue of the Footy Knowledge quiz repo (abekarovski/footy-knowledge) end to end — checks its PR can be merged, merges it on GitHub (merge commit), follows the "Deploy to staging" workflow run until it finishes, verifies the run's "deployed <sha>" line and /up on staging, makes sure the issue is closed and Done on the board, comments the result on the issue and removes the issue's worktree and Docker stack. With --production it then publishes the next release (vX.Y.Z patch + 1) and verifies the "Deploy to production" run and /up on production; --production alone releases main. Use whenever the user wants a footy-knowledge issue or PR merged, deployed, shipped or released, or main released to production ("deploy 33", "merge and deploy 33", "ship 33 to production", "release main to production"). Not for North Plan Digital or Zoho Sprints tickets.
argument-hint: <issue-id> [--production] [--force] [--tag vX.Y.Z] [--pr <n>] [--dry-run] | --production
---

# footy-deploy

Deploys issue `$ARGUMENTS` of `abekarovski/footy-knowledge`. Steps in order.

Staging deploys every push to `main`, production every published release (README "Deploy"). All the GitHub
work runs through one script, `deploy.sh` in this skill's `scripts/` (header: `--help`); its output also goes to
`~/.local/state/claude-runs/footy-deploy-<command>-<time>.log`, the path printed at the end.

## Arguments

- `<issue-id>`: merge its PR and deploy to staging.
- `--production`: after staging, release to production. Without an issue id: release main's head to production
  only (steps 0, 4 and 5).
- `--force`: merge although the issue is not `Ready for merge` on the board. Only when the user typed it or
  answered so in step 1.
- `--tag vX.Y.Z`: the release tag instead of the latest release's patch + 1.
- `--pr <n>`: the PR to merge when the issue has several open ones.
- `--dry-run`: steps 0, 1 and, with `--production`, `deploy.sh production --dry-run`. Changes nothing.

## Rules

- Invoking the skill is the go to merge and, with `--production`, to publish the release. Nothing else needs a
  question except a `DECIDE` line or several PRs (step 1).
- Merge and release only through `deploy.sh`: it merges with a merge commit at the head commit it checked
  (`--match-head-commit`), never `--admin`, never `--squash`. Never `gh pr merge`, `gh release create`,
  `gh run rerun`, `gh workflow run` or `deploy/deploy.sh` by hand.
- A failed deploy is reported, never retried on its own. The user decides between a fix (`/footy-resume-issue`)
  and a rerun (`gh run rerun <run-id> -R abekarovski/footy-knowledge`).
- `deploy.sh` waits up to 55 minutes for a run (15 min lock wait, 30 min job). Run `staging` and `production`
  with Bash `run_in_background: true` and wait for the notification; never poll its output.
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

It finds the PR on branch `<issue-id>-*` (the open one, else the last merged one) and prints one line per check:
base `main`, not a draft, no conflicts, merge state, checks, requested changes, the staging runner online, and the
issue's board status.

| Exit | Meaning | Do |
|---|---|---|
| 0 `READY` | can be merged | step 2 |
| 0, PR already merged | nothing to merge | step 2 follows its deploy run |
| 1 `FAIL` | blocked | Stop. Show the `FAIL` lines. A conflict or a red check: `/footy-resume-issue <issue-id>`. Runner offline: README "Runners". |
| 3 `DECIDE` | the board is not `Ready for merge` (review or QA has not passed) | `AskUserQuestion`: **Stop (Recommended)** or **Merge anyway** (then `--force`) |
| 3, several open PRs | | `AskUserQuestion` with the PRs; then `--pr <n>` |

A `WARN branch is behind main` line does not block: say it in the report.

`--dry-run` stops here (with `--production`: run `bash <D> production --dry-run` and show it too).

## 2. Merge and deploy to staging

```bash
bash <D> staging <issue-id> [--pr <n>] [--force]      # run_in_background: true
```

It re-runs the step 1 checks, merges, finds the "Deploy to staging" run of the merge commit and follows it. When a
newer push to `main` replaced the waiting run (concurrency group `deploy-staging`), it follows the newer run whose
commit contains the merge. Success needs all of: the run concluded `success`, its log has
`deployed <sha>`, and `https://footy-knowledge.tail19737d.ts.net/up` answers 200. Then it closes the issue when
the PR body did not (`Closes #<id>`), waits for the board's own move to `Done` (or sets it), and comments the result
on the issue. On a failure it comments the failure with the run's failed log lines and exits 1.

- Exit 0 `DONE`: step 3.
- Exit 1 `FAILED`: the PR is merged but staging did not deploy it. Stop; report the `FAIL` line, the run URL and
  the failed log lines from the output. No cleanup, no production.

## 3. Remove the worktree and stack

```bash
bash <REPO_ROOT>/.claude/skills/_shared/cleanup-issue.sh <issue-id>
```

It removes the `footy-work-issue` worktree and its stack, a left-over `qa-<id>` one, and the local branch. `no
worktree for issue` is fine. A `SKIP` (uncommitted changes) or `KEPT` line goes into the report as is; never force
it.

## 4. Production (only with `--production`)

```bash
bash <D> production --issue <issue-id> [--tag vX.Y.Z]    # run_in_background: true; without an issue: no --issue
```

It refuses when main's head has no successful staging run (it waits while that run is still going), when the tag
exists, or when the production runner is offline. It prints the merged PRs since the latest release, publishes the
release at main's head with generated notes, follows the "Deploy to production" run, and checks `deployed <sha>`
and `https://footy-knowledge.com/up`. `NOTHING` (main already released) is exit 0: say so. Exit 1: stop and report
as in step 2.

## 5. Report

A few lines: the PR and merge commit, the staging run URL and result, the cleanup result, and with `--production`
the release tag, the PRs it ships, the production run URL and result. A failure first, with its cause from the
output and the choice in Rules. The log path(s) at the end.
