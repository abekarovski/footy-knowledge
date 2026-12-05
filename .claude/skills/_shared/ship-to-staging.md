# Fix rounds and shipping to staging

Shared by `footy-work-issue` and `footy-resume-issue`. A run of either ends with the issue deployed on staging, or,
when that is not possible, with a report of exactly why. The run is unattended: invoking the skill is the go to fix,
push, merge and deploy to staging. Nothing asks the user for permission on the way. Never production.

"Verify step" below means `footy-work-issue` step 6 / `footy-resume-issue` step 7. `<WORKTREE>`, `<port>`, `S` and
`REPO_ROOT` are the calling skill's.

## Fix rounds

The first implementation (work) or the first fix of the work order (resume) is not a round. A **fix round** starts
each time something fails after it and goes back to development:

- the targeted loop, the code review or the browser walk of the verify step;
- the QA runners or the review on the pushed PR (step 12 / 13);
- a red check on the PR at the deploy gate.

One round: footy-coder agents fix every failure known at that moment, verbatim (test first for a bug or a missing
Pest test), then the verification covers what the fix touches, not everything again. After a fix, only the commands
whose input changed run again: a Pest file when it or a file the mapping maps to it changed, Pint on the PHP files
changed since its pass, Larastan when a PHP file under `src/app/` or `src/database/` changed, vue-tsc and the build
when a frontend file changed (no separate build when a successful `up` ran after that change). The code review
re-reviews the fix; the walk runs again only for a player-facing fix (a walk that has not run yet still runs); then the
verified tree is taken. When the PR already exists, then also the pre-checks, commit, push and steps 12 and 13 / 13 and
14.

A run has **3 fix rounds**, counted together over all the places above. Note the count in each round
("fix round 2/3"). A failure with no round left goes to "Give up". A walk that neither method of `browser-walk.md`
could run is not a code failure: no coder can fix it, so it goes to "Give up" at once, never to a deploy.

While rounds are left the board status stays `In progress`; no On hold comment is posted.

## Give up

Only when the 3 rounds are used up and something still fails, or the walk could not run. No merge, no deploy.

1. Put the work on the PR so `footy-resume-issue` can pick it up. Run the pre-commit checks, commit what is
   uncommitted, then:
   - no PR yet: push and open it as a **draft** (`gh pr create … --draft`), with the PR link comment on the issue.
     The body says which checks fail, never that they pass.
   - PR exists: push, then `gh pr ready <n> -R abekarovski/footy-knowledge --undo` (draft).
   A draft is the only way a failing branch is pushed: `footy-deploy` refuses a draft.
2. Move the status to `On hold` (`issue-status-mapping.md`) and post one issue comment that lists exactly what still
   fails (review findings with `file:line`, the failing tests or checks with their errors, a walk that could not run
   and why) and that 3 fix rounds were used, when they were. That comment is the work order of the next
   `footy-resume-issue`.
3. A run with a resume tick (`footy-work-issue`) first ends it: 'End of run' in its SKILL.md. Leave the worktree and
   stack. Report: what still fails, the phase times (the table of "Final report"), the draft PR URL, the worktree
   path, `http://localhost:<port>`, and the line
   `/footy-resume-issue <issue-id>`, put on the clipboard with
   `python3 -I ~/.claude/skills/clipboard/scripts/copy.py "/footy-resume-issue <issue-id>"` (on
   `not copied: <reason>`, say so in one line).

## Bring the branch up to date with main

After both checks passed and the status is `Ready for merge`, and before the deploy:

```
git -C <WORKTREE> fetch origin main
git -C <WORKTREE> merge-base --is-ancestor origin/main HEAD    # exit 0: up to date, deploy
```

Behind main (another run merged first): merge it, never rebase, never force push:

```
git -C <WORKTREE> merge origin/main -m "[<issue-id>] Merge main into <branch>"
bash <S> up <WORKTREE> <port>
```

- **Conflicts:** footy-coder agents resolve them (their prompt names the conflicted files and both sides' intent;
  they edit, they don't run git), then `git -C <WORKTREE> add <files>` and
  `git -C <WORKTREE> commit --no-edit`. Run the targeted loop, and after the push a
  `footy-reviewer` on the PR (`footy-work-issue` step 12). Resolving conflicts is not a fix round; a failure of those checks starts one.
- **Clean merge:** run the targeted loop only.

The targeted loop lists the branch's files against the new merge base; add the tests the conflicted files affect. A
successful `up` on the unchanged tree counts as its build check; a separate build only when a frontend file changed
after the last `up` (a conflict resolved after it).
When it passes: `git -C <WORKTREE> push origin <branch>`, a short comment on the issue with the merged main commit and
the targeted totals, and check again that the branch is up to date.

## Deploy to staging

1. `cd <REPO_ROOT>` (a session inside the issue's worktree makes `deploy.sh` skip the cleanup).
2. Invoke the Skill tool, `skill: "footy-deploy"`, `args: "<issue-id>"`, and follow it. Never with
   `--production`, never with `--force` on your own.
3. Its outcomes inside this run:
   - `DONE`: the issue is live on staging. Go to "Final report".
   - `FAIL` before the merge for a conflict, merge state `DIRTY` or behind main: "Bring the branch up to date with
     main", then footy-deploy again.
   - `FAIL` before the merge for a red check: a fix round (the check's log is the failure), then footy-deploy again;
     no round left: "Give up".
   - `PENDING`, or a `FAIL` with no `FAILED` line after the merge (no answer): run footy-deploy once more, which
     follows the merged PR's run. The same outcome again: report it with the run URL.
   - `FAILED` (merged, staging did not deploy it), the staging runner offline, a failed board or `gh` read, or a
     `DECIDE` line: footy-deploy's own handling (report, or its question). Never rerun a failed deploy or open a
     second PR on your own. The report says the issue is **not** on staging.

   An outcome that ends the run without `DONE` (the same `PENDING` or unanswered `FAIL` again, `FAILED`, the staging
   runner offline, a failed board or `gh` read, a `DECIDE` the owner answers with stop): a run with a resume tick
   (`footy-work-issue`) first ends it, before the report: 'End of run' in its SKILL.md.

## Final report

A run with a resume tick (`footy-work-issue`) first ends it: 'End of run' in its SKILL.md.

Only after `DONE`. Short:

- The PR, the merge commit, the staging run URL, the fix rounds used.
- The verification: targeted commands with totals, the review verdict, the `Walk method:` and `Browser walk:` lines
  (the walk runs on the issue's local stack; staging gets footy-deploy's `deployed <sha>` and `/up` checks only, no
  walk).
- How to test it on https://footy-knowledge.tail19737d.ts.net: the steps for each acceptance criterion.
- Anything footy-deploy warned about (cleanup skipped, a GitHub write that failed).
- The phase times from `<F>/phases.log` as "Phase times" of `footy-work-issue` says (a `footy-resume-issue` run has no
  planning phase: `-`). `Total without waiting for the owner` is the time from the first line of the log to the last
  line minus the waits, not the sum of the phase rows; a wait is subtracted only while nothing else of the run is
  working:

  | Phase | Wall time |
  |---|---|
  | Planning | |
  | Waiting for the owner | |
  | Coding | |
  | Verification | |
  | Walk | |
  | Deploy | |
  | Total without waiting for the owner | |
