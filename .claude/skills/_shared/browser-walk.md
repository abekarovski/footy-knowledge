# Browser walk: the Chrome extension or headless Playwright

Shared by every footy skill that walks a player-facing change in the browser (`footy-work-issue`
step 6, `footy-resume-issue` step 7, `footy-qa-issue` step 3). The walk runs on the Chrome
extension (`claude-in-chrome` tools) wherever it connects. Where it doesn't, the same walk runs
headless Playwright in the stack's `e2e` compose service through `issue-stack.sh walk`, and the
session reads every screenshot back and judges them the way it judges a Chrome walk. Both count as
a completed walk.

A player-facing acceptance criterion is verified by the browser walk (`browser-walk.md`), also when
an older issue or plan asks for a Playwright spec. A missing browser spec is never a finding.

`<S>` is `$REPO_ROOT/.claude/skills/_shared/issue-stack.sh`; `<worktree>` and `<port>` are the
skill's worktree and port (`_shared/worktree-conventions.md`, "Worktree name and port per skill").

## 1. Detection: pick the method once per walk

1. Look for the `mcp__claude-in-chrome__*` tools, listed or deferred.
   - There: step 2.
   - Only `enable__mcp__claude-in-chrome` there (the Chrome tools are not turned on yet): call it
     to turn them on, then step 2. It fails: fallback, reason `<the error, verbatim>`.
   - Neither: fallback, reason `tools absent`.
2. Call `mcp__claude-in-chrome__tabs_context_mcp` (load its schema first when it is deferred; the
   `claude-in-chrome` skill covers that). It returns a connected browser: the Chrome extension. It
   fails or finds no connected browser: fallback, reason `tabs_context_mcp: <the error, verbatim>`.

Record the branch taken, exactly one of:

```
Walk method: Chrome extension
Walk method: headless Playwright (tools absent)
Walk method: headless Playwright (<error of enable__mcp__claude-in-chrome>)
Walk method: headless Playwright (tabs_context_mcp: <error>)
```

The Chrome extension: walk as the skill describes, with the `claude-in-chrome` skill; nothing else
in this file applies to it except the result lines (section 5).

## 2. Fallback procedure

1. **Write the steps file** (section 3) in the session scratchpad, e.g.
   `<scratchpad>/walk-<issue-id>-desktop.json`. Start with `register`, then do what the acceptance
   criteria describe. Put a `see` step after every action (`goto`, `click`, `fill`, `press`), so
   each screenshot shows the state the action led to and a missing text fails the walk at that
   step.
2. **Mobile too** when the issue changes the layout below 1024 px: a second steps file with
   `"device": "mobile"` and a second run.
3. **Run** each file:
   ```
   bash <S> walk <worktree> <port> <steps-file>
   ```
   with the Bash tool's `timeout: 600000`: it waits for the stack's e2e lock when an `e2e` or
   another `walk` holds it. `walk` builds nothing; `up` runs `npm run build`, so a successful `up` on
   the unchanged tree counts as the build check. Only when a frontend file changed after the last
   `up`, build first (`bash <S> compose <worktree> <port> run --rm -T --no-deps npm run build`), once
   per tree (`_shared/worktree-conventions.md`, "Targeted runs").
4. **Read every PNG** of the run directory with Read, in order, not only the last one. Compare the
   texts with `docs/reference/artifact.html` and the look with the issue's text, and check the
   result against the acceptance criteria, as on Chrome. Exit 0 says only that every target was
   found; the walk passes only when the screenshots show the right thing.

### Exit codes

- **0:** every step passed. Judge the screenshots (step 4).
- **1, with `walk: step NN "<name>" failed: <error>`:** read `NN-<slug>-failed.png` and the error.
  An app fault (`<METHOD> /api/… answered <status>`, `page error: …`) comes first in `<error>` and
  in the lines under the step, before the step's own error: `walk: step 04 "games page" failed: POST
  /api/games answered 500; locator.waitFor: Timeout 10000ms exceeded.` is the app's fault, not the
  step's. `<error>` starting with `after the last step:` is a fault that arrived after every step
  had passed (section 3, "Failures, screenshots, output"); it is the app's fault too.
  - The step was wrong (a selector that doesn't match what the issue specifies, a timing that is
    too short): fix the steps file and run again. Never loosen a step until it passes on a
    screen that is wrong.
  - The app is at fault (a text, element or state the acceptance criteria require is missing, an
    `/api/*` 500, an uncaught page error, also when it is listed next to a timeout): the walk failed. In `footy-work-issue` and
    `footy-resume-issue` that failure goes back to a footy-coder agent with the error and the
    screenshot path, like any other failure of "Review and walk".
- **1, with `issue-stack: footy-<port> is not running (run: up)`:** run
  `bash <S> up <worktree> <port>` and the walk again; when `up` fails, the walk could not run.
- **2, with a steps-file error:** fix the steps file you passed and run the walk again. Only these
  two outputs are steps-file errors:
  - `walk: /walk/run/steps.json is not valid JSON: <parser error>`
  - `walk: /walk/run/steps.json has N errors:` (`has 1 error:` for one), then one `  - …` line per
    error, e.g. `  - step 03 "open games": needs a target: role, label, text or css`. The driver
    checks the whole file before the browser starts, so one run lists every error.

  Three things are checked only when their step runs, because only Playwright knows them: the
  `role` value (`button`, `link`, `heading`, …: an ARIA role), the `css` selector's syntax and the
  `press` key name. A typo there is no exit 2: that step fails (exit 1). A `press` key fails at
  once (`locator.press: Unknown key: "Entr"`), a `css` selector too (`locator.waitFor: Unexpected
  token "" while parsing css selector "button[[". …`); an unknown `role` (`buton`) matches nothing,
  so its step fails on its timeout (`locator.waitFor: Timeout 10000ms exceeded.`, the call log
  shows `getByRole('buton', …)`). Each means the same as an exit 2: fix the steps file and run
  again; it says nothing about the app.

  `/walk/run/steps.json` is the copy inside the container (section 4), not the path you passed.
- **2, any other output:** the walk could not run. From `issue-stack.sh`, before any container
  starts: a wrong argument count (`issue-stack: walk takes one steps file: …`) or a port, worktree
  or compose-file check every command makes; a steps file that is missing or unreadable
  (`issue-stack: <steps.json> <path> is not a readable file`); a stack never set up
  (`issue-stack: footy-<port> is not set up for <worktree> (run: up)`); the driver missing next to
  the script (`issue-stack: the walk driver <path> is missing`). From the driver: `usage:
  browser-walk.cjs <steps.json> <out-dir>`, `walk: cannot read …`, `walk: E2E_BASE_URL is not
  set`, `walk: cannot write to /walk/run: …`, `walk: the browser did not start: …`, or
  `walk: <error with stack trace>` for anything else it did not expect (e.g. no Playwright in the
  worktree's `src/node_modules`).
- **A docker or compose error, or any other non-zero exit without a `walk: step NN` line**
  (image pull, container start, `issue-stack: could not take the e2e lock …`,
  `issue-stack: could not create a run directory in …`): the walk could not run.

A walk that neither the Chrome extension nor the fallback could run is `not done` (section 5),
never passed.

## 3. The steps file

JSON, one object:

| Field | Value |
|---|---|
| `device` | `desktop` (Playwright's `devices['Desktop Chrome']`; the default) or `mobile` (Playwright's `devices['Pixel 7']`). Always `reducedMotion: 'reduce'`. |
| `steps` | A non-empty array of steps, run in order. |

No other key is allowed, at the top or in a step: an unknown key is a validation error (exit 2).

Every step has:

| Field | Value |
|---|---|
| `name` | Required, non-empty. Shown in the output; the screenshot's `<slug>` is made from it: lowercase, every run of characters other than `a-z0-9` becomes `-`, at most 40 characters (`step` when nothing is left). |
| `do` | Required. The action, below. |
| `timeout` | Optional, a positive integer in ms. Default 10000 (the `expect.timeout` of `src/playwright.config.ts`). The driver passes it to each of these Playwright calls of the step on its own, not to the step as a whole: `register` makes seven (`goto`, four `fill`s, the `click`, `waitForURL`), so it can take up to seven times as long; `see` two (`waitFor`, `scrollIntoViewIfNeeded`); `goto`, `click`, `fill`, `absent` and `press` with a target one each; then the screenshot after the step. `press` without a target and `wait` ignore it for their action (only the screenshot uses it). |

### Actions (`do`)

| `do` | Fields | What it does |
|---|---|---|
| `register` | optional `player` (the account name, 1 to 20 characters; `name` stays the step's name), `email` (must end in `@e2e.test`, so `e2e:prune` deletes it, and must not be `deleted-<digits>@e2e.test`, which the app keeps for deleted accounts), `password` (at least 8 characters) | Logs the browser out first (clears its cookies, and `localStorage` and `sessionStorage` when the page is on the app), fills `/register` like `register()` in `src/e2e/support.ts` (each field left out takes its `newPlayer()` default), waits for `/`, prints `account: name="…" email=… password=…`. |
| `goto` | `path`, starting with `/` | Opens `<E2E_BASE_URL><path>`, e.g. `/games`. |
| `click` | a target | Clicks it. |
| `fill` | a target, `value` | Fills the input. |
| `press` | `key`, optional target | Presses the key (Playwright key names: `Enter`, `Backspace`, `a`), on the target when given, else on the page's keyboard. |
| `see` | a target | Passes when the target is visible; scrolls it into view for the screenshot. |
| `absent` | a target | Passes when the target is not visible. |
| `wait` | `ms` (an integer of 0 or more) | Waits that long. Only for a clock (Longest Word, Quickfire); a `see` waits for the screen by itself. |

One browser, one player at a time: every `register` switches the browser to a new player, and the
steps after it act as that player. The players before it stay registered (until `e2e:prune`) but
are logged out; the walk cannot switch back to one. A walk with two `register` steps works as two
players one after the other (e.g. the second sends a friend request to the first by email), never
as two players at once.

### Targets

Exactly one of (`goto`, `register` and `wait` take none):

| Fields | Playwright locator |
|---|---|
| `role`, optional `text` | `getByRole(role, { name: text, exact })`, e.g. `link` / `Games`, `button` / `Create account`, `heading` / `Games`; with `role`, `text` is the accessible name, not a target of its own |
| `label` | `getByLabel(label, { exact })`, e.g. `Email` |
| `text` | `getByText(text, { exact })` |
| `css` | `locator(css)`, e.g. `[data-testid="account-id"]` |

Optional: `exact` (`true` or `false`; `true`: the whole text matches, case-sensitive, as
Playwright's `exact`; not with `css`, and with `role` only together with `text`) and `nth` (which
match when several do: Playwright's `nth()`, an integer counting from 0, so `"nth": 0` is the
first). Without `exact` a text matches as a case-insensitive substring.

Every target is strict (Playwright's strict mode), in every action that takes one, `see` and
`absent` included: a target that matches more than one element fails the step with
`strict mode violation: <locator> resolved to N elements:`, then each element with a locator that
matches it alone (`aka …`). Narrow the target (`exact`, a `role` with its name, `css` on a
`data-testid`) or pick one with `nth`. Seen on a fresh player's Home: `role` `link`, `text`
`Games` resolves to 3 elements (the main nav link to `/games`, "My games" to `/history` and the
`home-versus` card to `/versus`), so the main nav link needs `"exact": true`.

### Failures, screenshots, output

- After each passed step: `NN-<slug>.png` (`NN` the step's number from `01`).
- On a failed step: `NN-<slug>-failed.png`, then exit 1; no further step runs. When the screenshot
  itself fails, the step fails with `screenshot: <error>` (unless it already failed) and its line
  says `(no screenshot)`.
- A screenshot is the viewport only, never the full page: 1280×720 on `desktop`, 412×839 CSS
  pixels at device scale 2.625 on `mobile`. What lies below the fold is not in it. Before each
  screenshot, after a passed or a failed step, the driver waits until no request of the page has
  been in flight for 300 ms, at most 3 s; that wait never fails the step. `see` scrolls its target
  into view (`scrollIntoViewIfNeeded`) after it is visible, so the screenshot shows it. No other
  action scrolls on purpose; Playwright's `click` scrolls its own target into view before it
  clicks. Put a `see` on what the screenshot must show.
- A step also fails on an uncaught page error or an `/api/*` response of this base URL with status
  500 or above that arrives while it runs or while its screenshot is taken (one that arrives
  between two steps counts for the next). Each one is printed under the step as
  `page error: <first line>` or `<METHOD> <path> answered <status>`, before the step's own error
  when the step failed on its own too, and the final line names them first, joined with `; `.
- After the last step passed, the driver waits once more until no request of the page has been in
  flight for 300 ms, at most 3 s, so a slow `/api/*` 5xx or a late page error still fails the walk.
  When one arrived, the last step fails after all: its passed `NN-<slug>.png` stays, a second
  screenshot `NN-<slug>-failed.png` shows the page after the fault, and the walk exits 1 with
  `walk: step NN "<name>" failed: after the last step: <fault>`. A fault that arrives later than
  that is not seen. Console errors of that wait are printed too and fail nothing. When that wait
  itself fails (the page closed or crashed), the same happens with the wait's error after the
  faults (`after the last step: page.waitForTimeout: Target page, context or browser has been
  closed`), usually with `(no screenshot)`: exit 1, the app's fault, not exit 2.
- Console errors (`console.error` and failed resource loads) never fail a step; they are printed
  under the step they arrived in, and the session reads every one. Expected in every walk, under
  the `register` step, not failures:
  ```
  console error: Failed to load resource: the server responded with a status of 401 (Unauthorized) (http://localhost:<port>/api/auth/me)
  console error: Failed to load resource: the server responded with a status of 404 (Not Found) (http://localhost:<port>/api/games/current)
  ```
  The first is the guest's answer on `/register`, the second the no-game answer on Home for a new
  player; both come again under every further `register`. Any other console error is a finding to judge: the app may be at fault even when every
  step passed.
- Output:
  ```
  walk: <N> steps, <device> (<Playwright device>), <base URL>, screenshots in /walk/run
  NN <do> "<name>": passed (NN-<slug>.png)
       account: name="…" email=… password=…        (register only)
       console error: <text> (<url>)                (each one, under its step)
  walk: <N> steps passed
  ```
  `<do>` is padded to 8 characters (`01 register "register": …`, `02 see      "home": …`). A failed
  step prints `NN <do> "<name>": failed (NN-<slug>-failed.png)`, its console errors, each app fault
  (`<METHOD> <path> answered <status>`, `page error: …`), the error's first 12 lines, then
  `walk: step NN "<name>" failed: <faults; first error line>`, e.g.
  ```
  03 click    "boom": failed (03-boom-failed.png)
       console error: Failed to load resource: the server responded with a status of 500 (Internal Server Error) (http://127.0.0.1:18046/api/boom)
       GET /api/boom answered 500
  walk: step 03 "boom" failed: GET /api/boom answered 500
  ```
  or, with the step's own error after the fault:
  ```
  03 see      "nope": failed (03-nope-failed.png)
       console error: Failed to load resource: the server responded with a status of 500 (Internal Server Error) (http://127.0.0.1:18046/api/boom)
       GET /api/boom answered 500
       locator.waitFor: Timeout 3000ms exceeded.
       Call log:
         - waiting for getByText('Nope') to be visible
  walk: step 03 "nope" failed: GET /api/boom answered 500; locator.waitFor: Timeout 3000ms exceeded.
  ```
  A fault after the last step (exit 1) prints, in place of `walk: <N> steps passed`:
  ```
  NN <do> "<name>": after the last step: failed (NN-<slug>-failed.png)
       console error: <text> (<url>)                (each one)
       <METHOD> <path> answered <status>             (each fault)
       <error of the wait, first 12 lines>          (when the wait failed)
  walk: step NN "<name>" failed: after the last step: <faults; first error line>
  ```
  Console errors alone in that wait print `NN <do> "<name>": after the last step: console errors`
  and the `console error:` lines, then `walk: <N> steps passed`. `issue-stack.sh` then
  prints the `e2e:prune` output (`Deleted 1 e2e account.` after one `register`, one account per
  `register`) and ends with
  `walk    screenshots: <dir>`. `/walk/run` is the run directory inside the container; `<dir>` is
  the same directory on the host, the one to Read and to name in the result line.

### Example

`walk-46-desktop.json`, a fresh player opening the Games page:

```json
{
  "device": "desktop",
  "steps": [
    { "name": "register", "do": "register" },
    { "name": "home without a game", "do": "see", "role": "link", "text": "Kick off" },
    { "name": "open games", "do": "click", "role": "link", "text": "Games", "exact": true },
    { "name": "games page", "do": "see", "role": "heading", "text": "Games", "exact": true },
    { "name": "open account", "do": "goto", "path": "/account" },
    { "name": "account page", "do": "see", "css": "[data-testid=\"account-id\"]" },
    { "name": "no error", "do": "absent", "text": "Something went wrong" }
  ]
}
```

Seven steps, seven PNGs on a pass: `01-…png` to `07-…png`.

## 4. What `issue-stack.sh walk` does

`bash <S> walk <worktree> <port> <steps-file>`, in this order:

1. **Arguments.** The checks every command makes (port 1024 to 65535, an existing worktree with
   `docker/compose/docker-compose.local.yml`, not the main checkout), then exactly one argument
   after the port (else `issue-stack: walk takes one steps file: …`), a readable file (else
   `issue-stack: <steps.json> <path> is not a readable file`): exit 2.
2. **Stack set up.** No compose override in `.stacks/footy-<port>/` (`up` never ran):
   `issue-stack: footy-<port> is not set up for <worktree> (run: up)`, exit 2.
3. **Driver.** `browser-walk.cjs` missing next to the `issue-stack.sh` that runs:
   `issue-stack: the walk driver <path> is missing`, exit 2. Steps 1 to 3 make no docker call.
4. **Stack running.** No running `nginx` container (`docker compose ps -q nginx`, as `e2e`):
   `issue-stack: footy-<port> is not running (run: up)`, exit 1.
5. **Lock.** Takes the stack's e2e lock (`flock` on `.stacks/footy-<port>/e2e.lock`, the one `e2e`
   takes) and holds it until the script exits, `e2e:prune` included. A second `walk` or `e2e` on
   the same stack prints `==> waiting for the e2e lock of footy-<port>` and starts after the first
   finished. A lock it cannot take: `issue-stack: could not take the e2e lock …`, exit 1.
6. **Run directory.** Records the tree hash for `runs.log`, makes
   `<WORKTREES_DIR>/.stacks/footy-<port>/walk/<YYYYmmdd>-<HHMMSS>-XXXX/` (`mktemp -d`: `XXXX` four
   random characters, mode 700; the stack's state directory, outside the git tree) and copies the
   steps file into it as `steps.json`. A failure here exits 1.
7. **Driver run.** In the `e2e` service (image `mcr.microsoft.com/playwright:v1.65.1-noble`, user
   `1000:1000`, host network, `./src` at `/var/www/html`, `E2E_BASE_URL=http://localhost:<port>`;
   nothing installed on the host):
   ```
   docker compose … run --rm -T -v <S dir>/browser-walk.cjs:/walk/browser-walk.cjs:ro -v <dir>:/walk/run \
     --entrypoint node e2e /walk/browser-walk.cjs /walk/run/steps.json /walk/run
   ```
   The driver loads Playwright from the worktree's `src/node_modules`, reads the copy as
   `/walk/run/steps.json` and writes the screenshots to `/walk/run`, which is `<dir>` on the host.
8. **Prune.** Always `artisan e2e:prune` after the driver, whatever its exit: no `@e2e.test`
   account stays in the stack's database. A failed prune prints `issue-stack: e2e:prune failed` and
   leaves the exit code alone.
9. **Log.** Appends `<date -Is> walk tree=<hash> exit=<n> dir=<dir>` to
   `.stacks/footy-<port>/runs.log`, e.g.
   `2026-12-01T16:14:53+00:00 walk tree=e0a96be7… exit=0 dir=…/.stacks/footy-10046/walk/20261201-161447-YpME`.
10. **Result.** Prints `walk    screenshots: <dir>`, e.g.
    `walk    screenshots: /home/bekjar/PersonalProjects/footy-knowledge-worktrees/.stacks/footy-10046/walk/20261201-161447-YpME`,
    and exits with the exit code of the driver's `docker compose run` (the driver's own code, or
    compose's when the container could not run).

An exit in steps 1 to 6 runs no prune, writes no `runs.log` line and prints no `walk    screenshots:`
line. From step 7 on all three always happen, also on a driver exit 2 (the run directory then holds
only `steps.json`).

`walk` builds nothing: it runs on whatever `src/public/build` holds, and it leaves the `checks`
build stamp (`.stacks/footy-<port>/build-stamp`) untouched, so a following `e2e` still skips its
build when the stamp matches.

The driver is a node script, not a test: it sits outside `src/`, so outside Playwright's
`testDir: './e2e'`, and only `walk` runs it.

`issue-stack.sh down` deletes the state directory, screenshots included: read the PNGs before
`down` (`footy-qa-issue` step 3 does, before its step 4).

## 5. Result lines

The skill's report, PR body or issue comment carries the `Walk method:` line and exactly one of:

```
Browser walk: passed (Chrome extension)
Browser walk: passed (headless Playwright, screenshots: <dir>)
Browser walk: failed (Chrome extension)
Browser walk: failed (headless Playwright)
Browser walk: not done (<reason>)
```

- `<dir>` is the run directory `walk` printed; with a mobile run too, both directories, comma
  separated. The line names the directory as it was, also after `down` deleted it; no copy is made.
- `failed` comes with the failing step, the error, and for the fallback the `-failed.png` path or
  the screenshot that shows the wrong result.
- `not done` names why neither method could run (e.g. `tools absent; walk: docker compose run
  failed: <error>`). It counts as not done: never as passed, and the change isn't done.
