---
name: footy-work-issue
description: Implements a GitHub issue end-to-end for the Footy Knowledge quiz repo (abekarovski/footy-knowledge) — creates an isolated git worktree off main with its own Docker stack, dispatches parallel footy-coder agents (Sonnet) to write the tests first and then the code, verifies with Pest, Pint, Larastan, vue-tsc, the build, the Playwright e2e suite and a browser walk, then commits, opens a PR and runs review + QA on it. Use whenever the user says to work on, implement, or pick up a footy-knowledge GitHub issue by number. Safe to run concurrently on several issues. Not for North Plan Digital or Zoho Sprints tickets.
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

Don't trust an agent's "it passes". From the worktree's stack:

```
bash <S> up     <WORKTREES_DIR>/<branch> <port>    # picks up new migrations, seeders, packages
bash <S> checks <WORKTREES_DIR>/<branch> <port>    # five lines, all pass
bash <S> e2e    <WORKTREES_DIR>/<branch> <port>    # all specs pass
```

Read the diff (`git -C <worktree> diff` and untracked files) against the acceptance criteria:
every criterion has a test, and the tests were added before or with the code. When the change is
player-facing (`src/resources/js`, `src/resources/css`, `src/e2e`, or an API the Vue app calls),
walk the flow on `http://localhost:<port>` with the `claude-in-chrome` skill: register an
`@e2e.test` account, do what the acceptance criteria describe, compare texts with
`docs/reference/artifact.html` and the look with the issue's text. A failure goes back to a
footy-coder agent (step 5) with the exact output; then verify again.

## 7. Pre-commit checks

- `git -C <worktree> status` and the full diff: no secrets, keys, `.env` content or generated
  files (`src/public/build`, `vendor`, `node_modules`, `storage/e2e`) staged. Remove and report
  anything like that.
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
verification (checks, e2e counts, browser walk). No AI attribution or "generated with" line.

## 11. Post the PR link on the issue

```
gh issue comment $ARGUMENTS -R abekarovski/footy-knowledge --body "Opened PR #<pr-number>: <pr-url>"
```

## 12. Review and QA together, in parallel

An independent pass, even though the code was just verified. Don't invoke `footy-review-issue`
or `footy-qa-issue` (they would run one after the other, and QA would build a second worktree and
stack). In **one message**, dispatch the QA agent first, then invoke the review; wait for both.

**QA** — one Agent call, `subagent_type: "general-purpose"`, `model: "haiku"`, self-contained:
the worktree and port written out; run `bash <S> checks <worktree> <port>` and
`bash <S> e2e <worktree> <port>`, each as its own command, read the full output; don't edit
files, don't run git or `docker compose` directly; report the five pass/FAIL lines with the Pest
totals, the e2e totals, and every failure's test and error lines. QA passes only when all five
checks and e2e pass; a partial or unclear report is a failure.

**Review** — Skill tool, `skill: "code-review"`, `args: "<pr-url> --comment"`. Only if that skill
is unusable: one Agent call `subagent_type: "footy-reviewer"` with the PR, the issue and plan,
and `$REPO_ROOT`; post its findings with `gh pr comment <n> -R abekarovski/footy-knowledge --body-file <file>`.
Decide the verdict yourself: it passes when there are no correctness bugs, security issues,
answer-rule leaks, missing tests or other high-severity findings; style and simplification
suggestions don't block. When unsure, it blocks.

## 13. A short comment for each gate that passed

A few lines, no report. A failed gate gets no comment here (step 14 covers it).
- Review passed: on the PR (`gh pr comment`) and the issue (`gh issue comment`), e.g.
  "Review passed, no blocking findings."
- QA passed: on the issue only, e.g. "QA passed: Pest 142/142, Pint, Larastan, typecheck, build,
  e2e 22/22."

## 14. Move the status by the combined outcome

Via `issue-status-mapping.md`:
- **Both passed:** `Ready for merge`.
- **Either failed:** `On hold`, and one issue comment that lists exactly what failed (the review
  findings with `file:line`, the failing checks or specs with their errors). `footy-resume-issue`
  uses this comment as its work order. Don't fix it in this run; report to the user.

## 15. Leave the worktree and stack; give the cleanup line

Don't remove them: the user checks the change on `http://localhost:<port>`, and
`footy-resume-issue` reuses both. Tell the user the worktree path, the URL, and the one line that
removes everything once the PR is merged, and put that line on the clipboard
(`python3 -I ~/.claude/skills/clipboard/scripts/copy.py "<line>"`):

```
! bash <REPO_ROOT>/.claude/skills/_shared/cleanup-issue.sh <issue-id>
```

It stops the stack, removes the worktree and deletes the branch (with `-D` only when the PR is
merged on GitHub); it refuses a worktree with uncommitted changes.
