# Worktree and stack conventions

Shared by every footy skill that needs its own checkout of a branch (`footy-work-issue`,
`footy-resume-issue`, `footy-qa-issue`). The rule: **never run `git checkout`/`git switch`/
`git pull`/`git stash` in the main checkout, and never run `docker compose` against the main
stack.** The main checkout carries the user's own uncommitted work and the main stack
(compose project `footy-knowledge`, https://local-footy-knowledge.com) serves it. Each skill run
gets its own git worktree and its own Docker stack, so several issues run in parallel without
touching the main checkout or each other. One exception: after a verified deploy,
`footy-deploy/scripts/sync-skills.sh` fast-forwards the main checkout to `origin/main` and reinstalls the skills when
the deploy changed them.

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
bash "$S" walk   <worktree> <port> <steps.json>   # browser walk fallback (browser-walk.md): headless Playwright, one PNG per step, then e2e:prune; one walk at a time per stack
bash "$S" compose <worktree> <port> run --rm -T artisan test --parallel --filter=Foo   # any one-off command
bash "$S" down   <worktree> <port>   # removes containers, network, database, images, state dir
```

Issue skills never run `checks` or `e2e`. Both belong to the production gate, `footy-deploy`'s
`.claude/skills/footy-deploy/scripts/full-suite.sh`, which runs `checks` (Pest, Pint, Larastan,
vue-tsc, the Vite build) and then `e2e` without arguments (the smoke set and the bundle budget
checks) once before a production release. What an issue skill runs is in "Targeted runs" below.

Playwright is not part of issue work: `footy-work-issue`, `footy-resume-issue`, `footy-qa-issue` and
their agents write no browser spec and no screenshot baseline and run no Playwright spec (owner
decision 2026-12-05, #103). `src/e2e` holds only the smoke set (`smoke.spec.ts`), the bundle budget
checks (`budget.spec.ts`) and the build tools (`tools/`). The smoke set and the budget checks run
only in the production gate (`full-suite.sh`); the tools are not part of it and are run by hand.

Code edits in the worktree show up at once (the stack mounts `src/`). `up` runs `npm run build`, so a
successful `up` on the unchanged tree counts as the build check. Only when a frontend file changed
after the last `up` does the orchestrator run `npm run build` through `compose` before the walk
("Targeted runs" below). After a new migration or seeder, run `up` again (it is idempotent).

`checks` writes a one-shot build stamp (`<WORKTREES_DIR>/.stacks/footy-<port>/build-stamp`: the
tree hash and the sha256 of `src/public/build/manifest.json`) when its build passes on an unchanged
tree. The next `e2e` skips its own `npm run build` when the stamp matches the current tree and
manifest (`==> npm run build skipped: checks built tree <hash>`), and removes the stamp either way:
`e2e` alone, a second `e2e` or `e2e` after an edit builds. Only the production gate runs `e2e`,
right after `checks`. `e2e` and `walk` run one at a time per stack (`flock` on
`.stacks/footy-<port>/e2e.lock`, because every run ends with `e2e:prune`); a second one prints
`==> waiting for the e2e lock of footy-<port>` and starts after the first finished. `checks`, `e2e`
and `walk` each append a line to `.stacks/footy-<port>/runs.log`:
`<date -Is> checks tree=<hash> exit=<n>`,
`<date -Is> e2e tree=<hash> args=<args> build=built|skipped|failed exit=<n>` (the gate's `e2e`,
without arguments, has an empty `args=`; `build=failed` means its own `npm run build` failed and no
browser test ran, so only `build=built` and `build=skipped` lines are browser test runs) and
`<date -Is> walk tree=<hash> exit=<n> dir=<run directory>`.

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
`browser-walk.md`, "Exit codes". It builds nothing and leaves the build stamp alone. The driver sits
outside `src/`, outside the test directory of the browser tests, so `./e2e.sh` and `e2e` never run
it. The steps file format and when to walk this way: `browser-walk.md`.

## Targeted runs

`footy-work-issue` (step 6), `footy-resume-issue` (step 7) and `footy-qa-issue` (steps 1 and 2) run
only the Pest tests and static checks of the files a change touched, each as its own command (paths
inside the containers are relative to `src/`). No issue skill runs the whole suite: `artisan test`
without a test file or `--filter` (with or without `--parallel`), a bare `pint --test`, `checks` or
`e2e` is a full run.

Test selection is the written mapping of 'Targeted runs' and nothing else: Pest test files and static
checks. Never add a test file, a check or a run beyond it, not to be safe and not because it is cheap.

No test or static check runs twice on unchanged code in one run. A coder runs only the tests it wrote
or changed. The verification runs the affected set once. After a fix, only the commands whose input
changed run again: a Pest file when it or a file the mapping maps to it changed, Pint on the PHP files
changed since its pass, Larastan when a PHP file under `src/app/` or `src/database/` changed, vue-tsc
and the build when a frontend file changed (no separate build when a successful `up` ran after that
change).

**The changed files.** In an issue worktree, the files the branch changed against its base
(committed, uncommitted and new untracked files; deleted files left out):

```bash
base=$(git -C <worktree> merge-base origin/main HEAD)
{ git -C <worktree> diff --name-only --diff-filter=d "$base"; git -C <worktree> ls-files --others --exclude-standard; } | sort -u
```

For a PR without the author's worktree (`footy-qa-issue`): `gh pr diff <n> -R abekarovski/footy-knowledge --name-only`
(a listed path that does not exist in the QA checkout, a deleted file, is dropped before the
commands are built).

**What runs.** From that list and the affected tests below, only these. A command whose files are not
in the list is skipped.

- Pest, every changed `src/tests/**/*Test.php` and every affected Pest test, in one command; skipped
  when there are none. `artisan test --parallel` takes one path at most (`Too many arguments, expected
  arguments "path".`): one test file is given as its path, several files are selected with `--filter`
  by their basenames:
  `bash "$S" compose <worktree> <port> run --rm -T artisan test --parallel tests/Feature/FooTest.php`
  `bash "$S" compose <worktree> <port> run --rm -T artisan test --parallel --filter='\\(FooTest|BarTest)::'`
  The leading `\\` and the trailing `::` stay, they bound the class name: without them `GameTest` also
  selects `SingleGameTest`, `StatsTest` selects `MeStatsTest` and `AuthTest` selects `GoogleAuthTest`.
  A basename that two files share selects both (`ExampleTest`, in `Unit` and in `Feature`).
- Pint on the changed `src/**/*.php` files except `*.blade.php`; skipped when the list has none:
  `bash "$S" compose <worktree> <port> run --rm -T --no-deps --entrypoint ./vendor/bin/pint artisan --test app/Foo.php tests/Feature/FooTest.php`
- Larastan when a PHP file under `src/app/` or `src/database/` (the `paths` of `src/phpstan.neon`) or
  `src/phpstan.neon` itself changed:
  `bash "$S" compose <worktree> <port> run --rm -T --no-deps --entrypoint ./vendor/bin/phpstan artisan analyse --memory-limit=1G --no-progress`
- vue-tsc when a `.ts` or `.vue` file under `src/resources/js/`, `src/vite.config.ts`,
  `src/tsconfig.json`, `src/package.json` or `src/package-lock.json` changed:
  `bash "$S" compose <worktree> <port> run --rm -T --no-deps npm run typecheck`
- The Vite build (the build check) when a file under `src/resources/js/`, `src/resources/css/`,
  `src/resources/views/`, `src/resources/sw/`, `src/vite.config.ts`, `src/package.json` or
  `src/package-lock.json` changed. `issue-stack.sh up` already runs `npm run build`: a successful `up`
  on the unchanged tree counts as the build check, with no separate build then. A separate build only
  when one of those files changed after the last `up`: once, on the final tree, before the walk, run by
  the orchestrating skill, never by a coder (`footy-qa-issue` changes nothing after its `up`, so it
  never needs one):
  `bash "$S" compose <worktree> <port> run --rm -T --no-deps npm run build`

**Affected tests.** A change with no changed test file still has tests that cover it. For every
changed non-test file, the caller finds them with the mapping below, adds them to the Pest command
above and deduplicates the list. `<Name>` is the file's basename without extension; search paths are
relative to the worktree, and a test already in the list is not added twice.

| Changed file | Added Pest tests |
|---|---|
| `src/app/**/<Name>.php` | `grep -rlw "<Name>" src/tests` |
| `src/database/migrations/*` | `src/tests/Feature/DataLayer/*`, plus `grep -rlw "<table>" src/tests` for each table the migration touches |
| `src/database/content/**` | `src/tests/Feature/Content/*`, `src/tests/Unit/Content/*` |
| `src/database/catalogue/**` | `src/tests/Feature/Catalogue/*`, `src/tests/Unit/Catalogue/*` |
| `src/routes/*.php` | `grep -rlF "<path>" src/tests` for each path the diff adds, removes or changes (`/api/friends`, not the full URL) |
| `src/resources/**`, `src/vite.config.ts` | `grep -rlF "<file name with extension>" src/tests` (a Pest test that reads the file); nothing else |
| `src/e2e/**`, `src/playwright.config.ts` | nothing in issue work (the smoke set and the budget checks run only in the production gate, the tools are run by hand) |

Files under `src/tests/Feature` and `src/tests/Unit` go to Pest. When a grep finds nothing, nothing
is added for that file; "Nothing to run" below covers the case where no test results at all.

**Test support files.** `src/tests/Pest.php`, `src/tests/TestCase.php`, `src/tests/Support/**` and
`src/tests/Fixtures/**` affect many tests. When one changed, grep the symbols, helpers, fixture names
and config keys in its diff over `src/tests/`, and add every test file that uses them to the Pest
command above.

**Nothing to run.** A change with no changed Pest test file and none found by the rules above (CSS
only, config, docs, skill files) gets only the static checks for its file types. A frontend-only
change gets vue-tsc and the build (each by its rule above) and, when it is player-facing, the walk.
The code review decides whether a Pest test is missing. A player-facing acceptance criterion is
verified by the browser walk (`browser-walk.md`), also when an older issue or plan asks for a
Playwright spec. A missing browser spec is never a finding. When no command at all applies, the
result says "no targeted tests: <reason>".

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

A `footy-work-issue`/`footy-resume-issue` run that reaches staging ends in `footy-deploy`, which
removes the worktree and stack. A run that gave up or whose deploy failed keeps both: the user
checks the change there, and `footy-resume-issue` reuses them. Remove them right away when a run
aborts before pushing anything.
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
