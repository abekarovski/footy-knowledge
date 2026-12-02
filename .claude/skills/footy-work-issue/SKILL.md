---
name: footy-work-issue
description: Implements a GitHub issue end-to-end for the Footy Knowledge quiz repo (abekarovski/footy-knowledge) — creates an isolated git worktree off main with its own Docker stack, dispatches parallel footy-coder agents (Sonnet) to write the tests first and then the code, verifies with targeted tests, a code review of the local change, a browser walk and one full gate (Pest, Pint, Larastan, vue-tsc, the build, the Playwright e2e suite), then commits, opens a PR and posts that review on it (review and QA run again on the PR only when the code changed after the gate). Use whenever the user says to work on, implement, or pick up a footy-knowledge GitHub issue by number. Safe to run concurrently on several issues. Not for North Plan Digital or Zoho Sprints tickets.
argument-hint: <issue-id>
---

# footy-work-issue

Implements issue `$ARGUMENTS` of `abekarovski/footy-knowledge`, from a worktree off `main` with
its own Docker stack to an open, reviewed and QA'd pull request. Steps in order; don't skip or
reorder them, and don't write the implementation yourself (step 5).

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

The stack's run log `<WORKTREES_DIR>/.stacks/footy-<port>/runs.log` gets one line per `checks`,
`e2e` and `walk`. Note its current length as `<runs-start>` for step 15:
`cat <WORKTREES_DIR>/.stacks/footy-<port>/runs.log 2>/dev/null | wc -l`.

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

Don't trust an agent's "it passes". First a targeted loop over what the branch changed, then the
code review of the local change, the review against the acceptance criteria and the walk, then
exactly one full gate. The code review runs before the gate, so a blocking finding never costs a
second full gate. From the worktree's stack:

```
bash <S> up <WORKTREES_DIR>/<branch> <port>    # picks up new migrations, seeders, packages
```

**Targeted loop.** List the files the branch changed against its base (committed, uncommitted
and new untracked files; deleted files left out):

```
base=$(git -C <WORKTREES_DIR>/<branch> merge-base origin/main HEAD)
{ git -C <WORKTREES_DIR>/<branch> diff --name-only --diff-filter=d "$base"; git -C <WORKTREES_DIR>/<branch> ls-files --others --exclude-standard; } | sort -u
```

From that list run only these, each as its own command (paths inside the containers are
relative to `src/`). A command whose files are not in the list is skipped: a bare `artisan test`
or `pint --test` is a full run.

- Pest, every `src/tests/**/*Test.php` in one command; skipped when the list has none:
  `bash <S> compose <WORKTREES_DIR>/<branch> <port> run --rm -T artisan test tests/Feature/FooTest.php tests/Unit/BarTest.php`
- Playwright, every `src/e2e/*.spec.ts`, plus `<name>.spec.ts` for a changed file under
  `src/e2e/<name>.spec.ts-snapshots/`:
  `bash <S> e2e <WORKTREES_DIR>/<branch> <port> e2e/foo.spec.ts e2e/bar.spec.ts` (builds the
  frontend first).
- Pint on the changed `src/**/*.php` files except `*.blade.php`; skipped when the list has none:
  `bash <S> compose <WORKTREES_DIR>/<branch> <port> run --rm -T --no-deps --entrypoint ./vendor/bin/pint artisan --test app/Foo.php tests/Feature/FooTest.php`
- Larastan when a PHP file under `src/app/` or `src/database/`, or `src/phpstan.neon`, changed:
  `bash <S> compose <WORKTREES_DIR>/<branch> <port> run --rm -T --no-deps --entrypoint ./vendor/bin/phpstan artisan analyse --memory-limit=1G --no-progress`
- vue-tsc when a `.ts` or `.vue` file under `src/resources/js/`, `src/vite.config.ts` or
  `src/tsconfig.json` changed:
  `bash <S> compose <WORKTREES_DIR>/<branch> <port> run --rm -T --no-deps npm run typecheck`

Changed test support files (`src/tests/Pest.php`, `src/tests/TestCase.php`,
`src/tests/Fixtures/**`, `src/e2e/support.ts`, `src/e2e/fixtures/**`, `src/playwright.config.ts`)
add no tests to the loop: they affect every test, and the gate covers them. A change with no test
file of its own (CSS only, config, docs, skill files) gets only the static checks for its file
types; the review below decides whether a test is missing. A failure goes back to a footy-coder
agent (step 5) with the exact output; then list the changed files again and rerun the loop. The
loop never runs `checks` or an `e2e` without spec files.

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
Any code change after the code review goes through the code review again before the gate.

**The gate, once.** Only when the loop, the code review, and the review and walk pass:

```
bash <S> tree   <WORKTREES_DIR>/<branch> <port>    # note the hash as <gate-tree>
bash <S> checks <WORKTREES_DIR>/<branch> <port>    # five lines, all pass
bash <S> e2e    <WORKTREES_DIR>/<branch> <port>    # no spec arguments: all specs pass
bash <S> tree   <WORKTREES_DIR>/<branch> <port>    # prints <gate-tree> again
```

`e2e` right after `checks` on the same tree skips its own build. The gate passes when all five
checks pass, every spec passes and both `tree` lines print the same hash (a different hash means
a non-ignored file changed during the gate: that is a failed gate). Note `<gate-tree>`, the Pest
totals and the e2e totals; steps 10, 12 and 13 use them. A failed gate goes to a footy-coder agent
(step 5) with the exact output, then the targeted loop with the failing tests and specs added to
the list; when the fix changed code, the code review runs again on the new diff and rewrites
`<review-file>`; then the gate once more. A clean run has exactly one gate, the only full `checks`
and full `e2e` of this step.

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
a branch whose checks fail. Tell the user the URL: `http://localhost:<port>` (plain http, its own
database with the prototype content).

## 10. Push and open the PR

```
git -C <worktree> push -u origin <branch>
cd <worktree> && gh pr create -R abekarovski/footy-knowledge --head <branch> --base main --title "[<issue-id>] <short title>" --body-file <file>
```

The body (scratchpad file) starts with `Closes #<issue-id>`, then a summary of the change and the
verification (checks, e2e counts, and for a player-facing change the `Walk method:` line and the
`Browser walk:` result line of `browser-walk.md`). No AI attribution or "generated with" line.

## 11. Post the PR link on the issue

```
gh issue comment $ARGUMENTS -R abekarovski/footy-knowledge --body "Opened PR #<pr-number>: <pr-url>"
```

## 12. Post the step 6 review; review and QA again only when the code changed

Step 6 reviewed the local change and gated it. Don't invoke `footy-review-issue` or
`footy-qa-issue` (they would run one after the other, and QA would build a second worktree and
stack). Check whether the pushed code is exactly what the gate passed:

```
git -C <worktree> rev-parse 'HEAD^{tree}'            # equals <gate-tree>
git -C <worktree> status --porcelain                 # prints nothing
git -C <worktree> rev-parse HEAD origin/<branch>     # the same commit twice
```

- **All three hold (code unchanged since the gate):** no QA agent, no new review and no `checks`
  or `e2e` run. Post the step 6 review on the PR:
  `gh pr comment <pr-number> -R abekarovski/footy-knowledge --body-file <review-file>`.
  Both verdicts come from step 6: the review verdict from its last code review, the QA verdict
  from the gate (its five pass lines, the Pest and e2e totals and `<gate-tree>`).
- **Any of them differs (code changed since the gate):** the code the gate passed is not the code
  on the PR, so the review and the full gate run again. In **one message**, dispatch the QA agent
  first, then invoke the review; wait for both.

**QA** (only when the code changed since the gate) — one Agent call,
`subagent_type: "general-purpose"`, `model: "haiku"`, self-contained:
the worktree and port written out; run `bash <S> checks <worktree> <port>` and
`bash <S> e2e <worktree> <port>`, each as its own command, read the full output; don't edit
files, don't run git or `docker compose` directly; report the five pass/FAIL lines with the Pest
totals, the e2e totals, and every failure's test and error lines. QA passes only when all five
checks and e2e pass; a partial or unclear report is a failure.

**Review** (only when the code changed since the gate) — Skill tool, `skill: "code-review"`,
`args: "<pr-url> --comment"`. Only if that skill is unusable: one Agent call
`subagent_type: "footy-reviewer"` with the PR, the issue and plan, and `$REPO_ROOT`; post its
findings with `gh pr comment <n> -R abekarovski/footy-knowledge --body-file <file>`.
Decide the verdict yourself: it passes when there are no correctness bugs, security issues,
answer-rule leaks, missing tests or other high-severity findings; style and simplification
suggestions don't block. When unsure, it blocks.

## 13. A short comment for each gate that passed

A few lines, no report. A failed gate gets no comment here (step 14 covers it).
- Review passed: on the PR (`gh pr comment`) and the issue (`gh issue comment`), e.g.
  "Review passed, no blocking findings."
- QA passed: on the issue only. Without a QA agent it cites the gate, e.g. "QA passed (step 6
  gate on tree `<first 12 characters of gate-tree>`, the pushed commit, unchanged since): Pest
  142/142, Pint, Larastan, typecheck, build, e2e 22/22." With the QA agent, e.g. "QA passed:
  Pest 142/142, Pint, Larastan, typecheck, build, e2e 22/22."

## 14. Move the status by the combined outcome

Via `issue-status-mapping.md`:
- **Both passed:** `Ready for merge`.
- **Either failed:** `On hold`, and one issue comment that lists exactly what failed (the review
  findings with `file:line`, the failing checks or specs with their errors). `footy-resume-issue`
  uses this comment as its work order. Don't fix it in this run; report to the user.

## 15. Leave the worktree and stack; give the cleanup line

Don't remove them: the user checks the change on `http://localhost:<port>`, and
`footy-resume-issue` reuses both. Tell the user the worktree path, the URL, how many full runs
this run made, and the one line that removes everything once the PR is merged, and put that line
on the clipboard (`python3 -I ~/.claude/skills/clipboard/scripts/copy.py "<line>"`).

The full runs come from the run log, counting only the lines after `<runs-start>` (step 3):

```
tail -n +<runs-start + 1> <WORKTREES_DIR>/.stacks/footy-<port>/runs.log | grep -c ' checks tree='    # full checks
tail -n +<runs-start + 1> <WORKTREES_DIR>/.stacks/footy-<port>/runs.log | grep -cE ' args= build=(built|skipped) '   # full e2e
```

`down` deletes the state directory with `runs.log`, so after a `down` and `up` the log restarts.
When `runs.log` has fewer lines than `<runs-start>` (`wc -l < …/runs.log`), the stack was rebuilt
during this run: count the whole file (`tail -n +1`).

An `e2e` with spec files or a project filter has them after `args=` and is not counted; a
`build=failed` line never reached Playwright and is not a run; a `walk` line matches neither
counter (a walk is not a full run). A clean run (no fix round, no change after the gate) reports
1 and 1.

The cleanup line:

```
! bash <REPO_ROOT>/.claude/skills/_shared/cleanup-issue.sh <issue-id>
```

It stops the stack, removes the worktree and deletes the branch (with `-D` only when the PR is
merged on GitHub); it refuses a worktree with uncommitted changes.

When the issue is `Ready for merge`, name the next step: `/footy-deploy <issue-id>`. It merges the
PR, deploys to staging, verifies the deploy and runs the cleanup line itself. The cleanup line is
for a merge by hand. Put the `/footy-deploy <issue-id>` line on the clipboard too, after the cleanup
line, so the next step is what the clipboard holds at the end:
`python3 -I ~/.claude/skills/clipboard/scripts/copy.py "/footy-deploy <issue-id>"` (on
`not copied: <reason>`, say so in one line).
