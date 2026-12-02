# Worktree and stack conventions

Shared by every footy skill that needs its own checkout of a branch (`footy-work-issue`,
`footy-resume-issue`, `footy-qa-issue`). The rule: **never run `git checkout`/`git switch`/
`git pull`/`git stash` in the main checkout, and never run `docker compose` against the main
stack.** The main checkout carries the user's own uncommitted work and the main stack
(compose project `footy-knowledge`, https://local-footy-knowledge.com) serves it. Each skill run
gets its own git worktree and its own Docker stack, so several issues run in parallel without
touching the main checkout or each other.

## Directory layout

```
<parent-of-repo>/footy-knowledge-worktrees/<worktree-name>/     the worktree
<parent-of-repo>/footy-knowledge-worktrees/.stacks/footy-<port>/ its stack's compose override and logs
```

e.g. `~/PersonalProjects/footy-knowledge-worktrees/42-add-daily-puzzle/`.

`REPO_ROOT` is the main checkout's root, printed by `_shared/repo-root.sh` in each skill's step 0
(never `git rev-parse --show-toplevel`: inside a worktree that returns the worktree). Then:

```bash
WORKTREES_DIR="$(dirname "$REPO_ROOT")/$(basename "$REPO_ROOT")-worktrees"
mkdir -p "$WORKTREES_DIR"
```

## Creating a worktree without touching the main checkout

Fetch only, then branch the worktree off the remote ref:

```bash
git -C "$REPO_ROOT" fetch origin main
git -C "$REPO_ROOT" worktree add "$WORKTREES_DIR/<worktree-name>" -b <branch-name> origin/main
```

The base is `origin/main`, not the main checkout's working tree: the user's uncommitted work in the
main checkout is not part of a new branch.

From then on every command runs inside the worktree: `git -C "$WORKTREES_DIR/<worktree-name>"` for
git, `cd "$WORKTREES_DIR/<worktree-name>" && …` in the same command for anything else (a bare `cd`
doesn't carry over when the session started outside the repo).

## The worktree's stack

A worktree has no `vendor/`, `node_modules/`, `src/public/build/` or env files, and the main stack
can't serve it. `_shared/issue-stack.sh` gives it its own compose project `footy-<port>`: own
network, own MySQL (migrated and seeded) and test MySQL, nginx on `http://localhost:<port>` with
the session cookie made plain-http, no Traefik. It copies the gitignored env files from the main
checkout. A worktree whose compose file has the `reverb` service also gets `reverb` (the websocket
server) and `queue` (the worker): Reverb listens on a second port, `<port> + 30000`, bound to
127.0.0.1 only (`ws://localhost:<port + 30000>`), and the page at `http://localhost:<port>` connects
to it (the override sets `REVERB_CLIENT_PORT`, which the page shell turns into a `reverb-port`
meta). `up` refuses a port above 35535 for such a worktree and a busy second port, like a busy
`<port>`. The stack's Reverb app id, key and secret are generated once into
`.stacks/footy-<port>/reverb.env` (mode 600) and kept until `down`. PHP code changes reach `reverb`
and `queue` only after `compose <worktree> <port> restart reverb queue`. Always run it from the main
checkout's copy (the worktree may predate it):

```bash
S="$REPO_ROOT/.claude/skills/_shared/issue-stack.sh"
bash "$S" up     <worktree> <port>   # ~1 min cold, ~15 s warm: images, composer, npm ci + build, migrate, seed, reverb + queue
bash "$S" tree   <worktree> <port>   # the git tree hash of the worktree's content (uncommitted edits included); no stack needed
bash "$S" checks <worktree> <port>   # Pest, Pint --test, Larastan, vue-tsc, Vite build; one pass/FAIL line each; writes the build stamp
bash "$S" e2e    <worktree> <port>   # Playwright (src/e2e) against http://localhost:<port>, then e2e:prune; one at a time per stack
bash "$S" walk   <worktree> <port> <steps.json>   # browser walk fallback (browser-walk.md): headless Playwright, one PNG per step, then e2e:prune; shares the e2e lock
bash "$S" compose <worktree> <port> run --rm -T artisan test --filter=Foo   # any one-off command
bash "$S" down   <worktree> <port>   # removes containers, network, database, images, state dir
```

Code edits in the worktree show up at once (the stack mounts `src/`); after a frontend change run
`npm run build` through `compose` (the `e2e` command builds first on its own unless `checks` just
built the same tree). After a new migration or seeder, run `up` again (it is idempotent).

`checks` writes a one-shot build stamp (`<WORKTREES_DIR>/.stacks/footy-<port>/build-stamp`: the
tree hash and the sha256 of `src/public/build/manifest.json`) when its build passes on an unchanged
tree. The next `e2e` skips its own `npm run build` when the stamp matches the current tree and
manifest (`==> npm run build skipped: checks built tree <hash>`), and removes the stamp either way:
`e2e` alone, a second `e2e` or `e2e` after an edit builds. `e2e` and `walk` run one at a time per
stack (`flock` on `.stacks/footy-<port>/e2e.lock`, because every run ends with `e2e:prune`); a
second one prints `==> waiting for the e2e lock of footy-<port>` and starts after the first
finished. `checks`, `e2e` and `walk` each append a line to `.stacks/footy-<port>/runs.log`:
`<date -Is> checks tree=<hash> exit=<n>`,
`<date -Is> e2e tree=<hash> args=<args> build=built|skipped|failed exit=<n>` (a full `e2e` has an
empty `args=`; `build=failed` means its own `npm run build` failed and Playwright did not run, so
only `build=built` and `build=skipped` lines are Playwright runs) and
`<date -Is> walk tree=<hash> exit=<n> dir=<run directory>`. A `walk` line is not a full run: it
matches neither counter of `footy-work-issue` step 15 (` checks tree=`,
` args= build=(built|skipped) `).

`walk` runs `_shared/browser-walk.cjs` with `node` in the stack's `e2e` service against
`http://localhost:<port>` on a copy of the steps file in a new run directory
`.stacks/footy-<port>/walk/<date>-<time>-XXXX/`, which gets one PNG per step (outside the git
tree), then always runs `artisan e2e:prune`, whatever the driver's exit. It prints
`walk    screenshots: <dir>` and exits with the driver's code: 0 every step passed, 1 a step
failed, 2 the walk could not run or the steps file is invalid (the driver's `walk: … is not valid
JSON` or `walk: … has N errors:` list: fix the file and run again; any other exit 2 means the walk
could not run). Before any container starts it exits 2 on a wrong argument count, a steps file it
can't read, a stack never set up or a driver missing next to the script, and 1 when the stack is
not running; then no prune, no `runs.log` line and no screenshots line. Exit codes in detail:
`browser-walk.md`, "Exit codes". It builds nothing and leaves the build stamp alone. `./e2e.sh` and `e2e` never run the driver: it sits
outside `src/`, so outside Playwright's `testDir`. The steps file format and when to walk this way:
`browser-walk.md`.

## Worktree name and port per skill

The port follows from the issue number, so concurrent runs never need to coordinate:

| Skill | Worktree name | Port | Websocket port (`<port> + 30000`) |
|---|---|---|---|
| `footy-work-issue <id>` | `<id>-<kebab-title>` (the branch name) | `10000 + <id>` | `40000 + <id>` |
| `footy-resume-issue <id>` | the PR's branch name (the worktree `footy-work-issue` made) | `10000 + <id>` | `40000 + <id>` |
| `footy-qa-issue <id>` | `qa-<id>`, detached at `origin/<branch>` | `20000 + <id>` | `50000 + <id>` |

Issue numbers must stay below 10000 for this scheme; a skill stops on a larger number.
`up` refuses a port another process holds; it then names the port, and the skill stops and
reports it rather than picking another.

Tell the user the exact URL (`http://localhost:<port>`) wherever a skill says the app is up. The
websocket port is not a page: `up` prints it as `websocket ws://localhost:<port + 30000>`.

## Cleanup

A `footy-work-issue`/`footy-resume-issue` worktree and its stack stay after the run: the user
clicks through the change there, and `footy-resume-issue` reuses both. Remove them only when the
user is done with the branch (PR merged), or right away when a run aborts before pushing anything.
`footy-qa-issue` removes its own `qa-<id>` worktree and stack when it finishes. `footy-deploy`
runs `cleanup-issue.sh` after a verified staging deploy (never after a failed one or `--dry-run`), and
skips it with a `WARN` when the PR it followed was merged before the issue was reopened (the
worktree may hold the follow-up work), when the current directory is inside the issue's worktree, or
when the branch of an `<id>-*` or `qa-<id>` worktree has commits not in its merged PR (or that check
could not run).

One command does it all for an issue (stops both stacks, removes both worktrees, deletes the
merged local branch; it refuses a worktree with uncommitted changes):

```bash
bash "$REPO_ROOT/.claude/skills/_shared/cleanup-issue.sh" <issue-id>
```
