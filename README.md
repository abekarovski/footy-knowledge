# Footy Knowledge

A football quiz in five games (Longest Word, Connections, Quickfire, Step by Step, Associations): solo with accounts
and leaderboards, plus 1v1 versus battles. Laravel 13 API with a Vue 3 single-page app, MySQL 9.5, all in Docker behind the
shared Traefik at https://local-footy-knowledge.com.

Status: accounts, the data layer (catalogue, puzzles, lexicon, plays, duels, leaderboards), solo play (all five
games, leaderboard, Stats), friends, realtime and notifications, versus battles (Versus), the content pack with its
sync and "Report a problem" work. The daily set and the leaderboard_entries boards are not built yet.

`footy-knowledge.com` is the public domain. Locally the app runs on `local-footy-knowledge.com`, so the public site
stays reachable from a development machine.

The original single-file version is kept in `docs/reference/artifact.html`; it is the reference for rules, texts and
scoring, not for look.

## Setup

```bash
bash init.sh          # local (default)
bash init.sh testing  # only env files and images for a separate test network
```

Run it as your normal user, in a terminal (it asks for sudo once to add `127.0.0.1 local-footy-knowledge.com` to
`/etc/hosts`; an older line it wrote, such as `127.0.0.1 footy-knowledge.com`, is replaced in place). It is safe to
run again: env files, keys and data are never overwritten. In an existing checkout, run it again after pulling a
change that adds a service or an env key: `docker compose up` fails with the `reverb` service's missing
`docker/labels/traefik.reverb.labels` (git-ignored, copied from the example by `init.sh`) until it has run once, and
`init.sh` also adds the new `src/.env` keys. A local run:

1. copies the `*.example` env and label files that are missing (`traefik.labels` for the app, `traefik.reverb.labels`
   for the websocket),
2. runs `bash deploy/env-keys.sh src/.env`: it adds the missing `BROADCAST_CONNECTION` and `REVERB_*` keys (see
   Realtime), generates the Reverb app id, key and secret when empty and rewrites `BROADCAST_CONNECTION=log` to
   `reverb`; it prints one line per change and never a value, and a second run changes nothing,
3. generates `docker-compose.yml` from `docker/compose/docker-compose.<env>.yml`,
4. creates `../logs/footy-knowledge/{php,nginx,mysql}`,
5. adds the hosts entry and the shell aliases,
6. starts Traefik (`~/Projects/traefik/init.sh`) when it is not running, creates the `footy-knowledge` network and
   connects Traefik to it,
7. picks free host ports (`NGINX_HTTP_PORT` from 8090, `MYSQL_PORT` from 3309) into `.env`,
8. builds the images, runs `composer install`, `npm ci`, `npm run build`, generates the app keys when empty, migrates,
   seeds (`db:seed` syncs the content pack and loads the catalogue snapshot, idempotent),
9. starts the stack (with `reverb`, `queue` and `scheduler`) and checks `http://localhost:$NGINX_HTTP_PORT/up` and
   `https://local-footy-knowledge.com/up`.

Traefik serves its default certificate, so the browser shows a certificate warning for local-footy-knowledge.com: accept it
once. Log in only works on https://local-footy-knowledge.com (the session cookie is secure and bound to that domain);
`http://localhost:8090` is for health checks.

Google sign-in ("Continue with Google") is off until `GOOGLE_CLIENT_ID` and `GOOGLE_CLIENT_SECRET` are set in
`src/.env` (git-ignored; `src/.env.example` has the three keys empty). Put the local OAuth client's values there and
leave `GOOGLE_REDIRECT_URI` empty: the callback then follows `APP_URL`
(`https://local-footy-knowledge.com/auth/google/callback`, the redirect URI registered for local in the Google Cloud
console). Without both keys the button is hidden and `/auth/google/*` answers 404. Issue stacks (`issue-stack.sh`) set
both on the `php` service themselves (`e2e-client-id`, `e2e-client-secret`), so the Google button shows there. Pest
ignores them: only the `php` service of an issue stack gets them.

Google never links to an existing account by email. "Continue with Google" with the email of an existing account
(password or another Google login) is refused: `/login` shows "An account with this email already exists. Log in
with your password, then link Google on the Account page." A password player links Google on `/account` (section
"Google", shown only with both keys set): the current password and "Link Google" (`POST /api/account/google-link`,
valid for 300 s), then the Google round trip, back on `/account` with "Google is linked. You can now log in with
Google.", "That Google account is already linked to another account.", "This account is already linked to Google.",
"Linking Google was cancelled." or "Linking Google failed. Try again.". An account has at most one Google login;
`GET /api/account/google` answers `{"linked": true|false}`.

An account made with Google has no password: changing its email, setting a password and deleting it need "Confirm
with Google" (valid for 300 s), back on `/account` with "Confirmed with Google.", "Google confirmation was
cancelled.", "Google confirmation failed. Try again." or "That Google account is not linked to this account.". The
email typed before "Confirm with Google" is kept in the tab's sessionStorage (`footy-email-draft`) and put back after
the confirmation; passwords are never stored. Confirm with Google and Link Google send
`prompt=select_account consent`; Google offers no re-authentication
(https://developers.google.com/identity/siwg/security-bundle: "Google does not support Google Account reauth
requests"), and a Google-only account's credential is the Google session itself. Guest sign-in sends no `prompt`.

The local-only `App\Auth\E2eGoogleProvider` (registered only with `APP_ENV=local`) reads a stubbed Google profile
from a code `e2e:<base64url JSON>` only for `@e2e.test` emails with a `sub` that starts with `e2e-`, and sends every
other code to Google.

## Services

| Service | What it is |
|---|---|
| `nginx` | Serves `src/public` and passes PHP to `php`; carries the Traefik labels. Host port `NGINX_HTTP_PORT`. |
| `php` | PHP 8.5 FPM (bcmath, intl, mbstring, opcache, pcntl, pdo_mysql, zip; Xdebug installed, off by default). |
| `mysql` | MySQL 9.5, data in the `footy-knowledge-db` volume. Host port `MYSQL_PORT`. |
| `mysql-testing` | MySQL for the test suite, data in tmpfs. |
| `reverb` | Laravel Reverb, the websocket server (`artisan reverb:start`), port 8080 inside the network. Its own Traefik router sends only `/app/` to it (`docker/labels/traefik.reverb.labels`); no host port. On issue stacks `127.0.0.1:<port>+30000`. Healthcheck `/up`. |
| `queue` | The queue worker (`queue:work --sleep=1 --tries=3 --max-time=3600 --force`, so it also runs in maintenance mode; restarted by Docker after the hour) on the database queue: it runs the broadcasts and delayed jobs. |
| `scheduler` | The scheduler (`artisan schedule:work`): runs the daily `guests:prune` (`src/routes/console.php`). Healthcheck `pgrep -f schedule:work`. Issue stacks don't start it. |
| `composer`, `artisan`, `npm` | One-off tool containers (`docker compose run --rm <service> ...`). |
| `e2e` | Playwright (Chromium) for the smoke set, the budget checks, the build tools and the headless browser walk; profile `e2e`. |

## Aliases

Installed by `init.sh` (open a new terminal or `source ~/.bash_aliases`):

| Alias | Runs |
|---|---|
| `d-footy` | `cd` into the checkout |
| `start-footy` / `stop-footy` | `docker compose up -d` (and reconnect Traefik) / `docker compose down` |
| `artisan-footy ...` | `php artisan ...` |
| `composer-footy ...` | `composer ...` |
| `npm-footy ...` | `npm ...` (e.g. `npm-footy run build`, `npm-footy run build -- --watch`) |
| `test-footy` | the Pest suite against `mysql-testing` (`artisan test --parallel`) |
| `pint-footy` | Pint (add `--test` to only check) |
| `stan-footy` | Larastan (level 6, `app` and `database`) |

## Frontend

Vue 3 + TypeScript + vue-router + pinia + axios in `src/resources/js`, built by Vite into `src/public/build` (not
committed). After a change run `npm-footy run build`, or keep `npm-footy run build -- --watch` running.
`npm-footy run typecheck` runs `vue-tsc`. Plain CSS on design tokens (`src/resources/css/tokens.css`, `base.css`),
dark only, no UI framework; motion-v (animation), @vueuse/core, canvas-confetti, lucide-vue-next (icons) and
laravel-echo with pusher-js (the websocket, see Realtime). The file layout and the frontend rules are in `CLAUDE.md`.

Screens:

- Without an account: a visitor who opens Home, Games, Leaderboard, Stats or a match or single play becomes a guest
  and plays right away, with "Guest" in the score bar. A guest's nav has Home, Games, Leaderboard and Stats; there
  is no Versus, no "Report a problem", no bell and no live connection, and Account, Friends and Versus lead to Register.
  Guest scores are on no leaderboard. Signing up in the same browser keeps the guest's games; logging in to an existing
  account moves nothing. A guest not seen for 30 days is deleted.
- Home (`/`): "Continue match" with rounds done and score, or "Kick off"; New game; the last five results, the top
  three of the leaderboard and the player's stats (played, best, average).
- The match (`/play`): score bug, round rail (one pip per game plus Full Time), the board on the stage, status line,
  main action and answer input in the dock; from 1024 px the round list and a side panel with the rule, tried guesses
  and the top five. A round intro the first time a round opens, a result plate at its end, Full Time with the total,
  one bar per round and confetti on a personal best.
- Games (`/games`): the five games in play order, each with its title, description, Play and "Best and history".
- A game's page (`/games/:key`): the player's played, best and average over single plays of that game, Play
  ("Continue" while one is in progress), the game's leaderboard and the newest 20 finished single plays.
- A game's leaderboard (`/games/:key/leaderboard`): the top 20 single plays of that game, laid out like Leaderboard.
- A single play (`/games/:key/play`): the match screen with that one round and Full Time (one bar); the side panel
  shows the game's top five. Single plays never count on Home or Leaderboard, and on Stats only in a game's accuracy.
- Versus (`/versus`, from the Versus card on Home): the player's own ID with Copy, the "Email or player ID" form that
  challenges a player, the player's battle stats (played, won, drawn, lost, points) and a link to the history. A
  refusal shows under the field. An open invite shows as a banner at the top of every signed-in screen, also during a
  match: Accept and Decline for the invited player, "Waiting for <name>…" and Cancel for the challenger, both with the
  seconds left. The banner is hidden while the notifications list is open.
- A battle (`/versus/play`): the match screen with the opponent's score bug under the player's (their total and a pip
  for each round they finished), Forfeit in the HUD instead of New game, a countdown line when the opponent
  disconnected or the finish deadline runs, and on the Full Time tab the result instead of the single score: the
  winner or a draw, why when someone forfeited or disconnected, both totals, the score of each round for both players
  and Rematch. A battle in progress takes the player there from any screen after a reload.
- Battles (`/versus/history`, 10 a page) lists the finished battles (opponent, both totals, outcome, date; outcomes
  "Win", "Loss", "Draw", "Forfeit", "Abandoned"); a row opens the battle (`/versus/:id`) with both players' score
  per round.
- Leaderboard (`/leaderboard`, podium for the top three, the player's rows marked), Log in and Register.
- Stats (`/stats`; `/history` redirects there): three sections. Overview: the match figures (played, best, average,
  points, the percentile and the match score histogram), the battle figures (played, won, drawn, lost, win rate,
  points), one row per game (matches played, best and average over matches, accuracy over matches and single plays)
  and the form, the outcomes of the last five battles. Versus: the 10 newest finished battles and "All battles"
  (`/versus/history`). Solo games: one card per finished match, 10 per page. Every battle row and match card shows
  the points and the maximum of each game. A guest sees no battle figures, form or Versus section.
- Account (`/account`): the Profile card with name, email and the Player id (the number a friend sends a request
  to), name, email and password changes, Log out, the Sound switch (off by default), the Live connection row, log
  out other devices, delete the account.
- Friends (`/friends`): two sub tabs. Friends lists each friend's name and player id with three icon buttons: Battle (challenges the friend, a refusal shows
  under the row), Battle history (the battles against that friend) and Remove (red, confirmed first).
  Requests has the form "Email or player id" with "Send request", Incoming (Accept, Decline) and Outgoing (Cancel).
  Sending to a player who already asked you accepts their request. Another player's email is never shown.
  `/friends?tab=requests` opens on Requests. The screen is live: a new request appears under Incoming, a cancelled one
  disappears, an accepted or declined one leaves the sender's Outgoing (an accept adds the new friend to both Friends
  lists) and a removed friend leaves the other player's list, all without a reload; after the websocket reconnects the
  lists are read again.
- Navigation: Home, Games, Leaderboard, Stats and Friends (Versus has no entry of its own: Home's Versus
  card leads to it; Account is the round button right of the notifications bell in the top bar); a bottom bar on phones (hidden during the
  match and a single play), a left rail from 1024 px. The Friends link shows the number of incoming requests, read
  when the app loads or a page is refreshed, again on every `friends.changed` event and after the websocket joins the
  player's channel, set from the Incoming list when the Friends page loads it, and lowered by the player's own accept,
  decline or a send that accepts a request.
- The notifications bell (Notifications): at the top right of every screen of a signed-in account and in the match
  HUD, with the unread count as a badge (`9+` above nine); it opens the list in a sheet, where friend requests and
  challenges are answered and entries deleted. A guest has no bell: the top bar has the link "Sign up to save your
  score" in its place.
- `/dev/kit` (local environment only): every interface part in every state.

## Tests

- `test-footy`: Pest against `mysql-testing` (API, data layer, matching), as `artisan test --parallel`. `phpunit.xml`
  pins `BROADCAST_CONNECTION=null` and `QUEUE_CONNECTION=sync`, so Pest needs no websocket server or worker.
  `artisan test --parallel` gives every process its own database `footy_knowledge_testing_test_<n>`;
  `mysql_conf/testing-grants.sql` grants them to the test user at every start of `mysql-testing`. It takes one path at
  most: select several files with `--filter` (`test-footy --filter='\\(FooTest|BarTest)::'`, the files' basenames).
  One run at a time per stack: parallel runs share those databases. A local checkout set up before this change runs
  `bash init.sh` again (`bash init.sh testing` where that is how it was set up) so its `docker-compose.yml` gets the
  grant. The run copies `docker/compose/docker-compose.<env>.yml` over `docker-compose.yml`, so a hand edit of that
  generated file is lost; env files, keys and data stay.
- `./e2e.sh [playwright args]`: the browser smoke set (`src/e2e/smoke.spec.ts`) and the bundle budget checks
  (`src/e2e/budget.spec.ts`) against the running app at https://local-footy-knowledge.com, in the Playwright project
  `chromium` (Desktop Chrome, reduced motion). The production gate runs the same set through `full-suite.sh`. The test
  accounts are on `@e2e.test`; the script hard deletes them afterwards (`artisan e2e:prune`). Report:
  `src/storage/e2e/report/index.html`.
- Playwright is not part of issue work: `footy-work-issue`, `footy-resume-issue`, `footy-qa-issue` and their agents
  write no browser spec and no screenshot baseline and run no Playwright spec (owner decision 2026-12-05, #103).
  `src/e2e` holds only the smoke set (`smoke.spec.ts`), the bundle budget checks (`budget.spec.ts`) and the build tools
  (`tools/`). The smoke set and the budget checks run only in the production gate (`full-suite.sh`); the tools are not
  part of it and are run by hand.
- A change is done when its new and affected Pest tests and the static checks for the files it changed pass, and, when
  it is player-facing, the flow was walked in the browser. The production gate (`footy-deploy --production`,
  `bash .claude/skills/footy-deploy/scripts/full-suite.sh <sha>` on main's head) runs Pest, Pint, Larastan, vue-tsc,
  the Vite build, the browser smoke set and the bundle budget checks; a failure releases nothing. Review runs no tests.

## Deploy

Every push to `main` (every merged PR) deploys to staging; every published GitHub release deploys its tag to
production. Each server runs one self-hosted GitHub Actions runner, and the deploy runs on the server itself.

| | Staging | Production |
|---|---|---|
| Trigger | `push` to `main` | `release: published` (pre-releases included) |
| Workflow | `.github/workflows/deploy-on-staging.yml` | `.github/workflows/deploy-on-production.yml` |
| Runner labels | `self-hosted`, `staging` | `self-hosted`, `production` |
| Concurrency group | `deploy-staging` | `deploy-production` |
| URL | https://footy-knowledge.tail19737d.ts.net (tailnet only) | https://footy-knowledge.com (behind Cloudflare) |
| Server | SSH alias `home-server` | SSH alias `footy-live-server` (user `deploy`); `footy-prod` logs in as root |
| Runner user | `bekjar`, the owner of the checkout | `deploy` (docker group, no sudo) |
| Checkout | `~bekjar/Projects/footy-knowledge` | `~deploy/footy-knowledge` |

Neither workflow triggers on `pull_request`, and pushing a tag alone deploys nothing. One deploy per environment runs
at a time: a push while a deploy runs waits for it, a newer push replaces the one waiting, so the latest commit ends
up deployed. A runner deploy that finds a manual deploy running on the same checkout waits for it as well (the lock
below, up to 15 minutes). The job times out after 30 minutes.

### What a deploy does

The job runs `bash "$FOOTY_CHECKOUT/deploy/server-deploy.sh" --env <env> --ref "$GITHUB_SHA"` as the runner user
(`FOOTY_CHECKOUT` comes from the runner's `.env`). `deploy/server-deploy.sh` (header: `--help`):

1. takes a lock on `<checkout>.deploy.lock` next to the checkout, e.g. `~deploy/footy-knowledge.deploy.lock` (a
   second deploy on the same checkout, manual or runner, prints that it waits for the running deploy and waits up to
   `FOOTY_DEPLOY_LOCK_WAIT` seconds, default 900, which leaves the deploy itself 15 of the job's 30 minutes; after
   that it stops with "another deploy is running"), clones the repository when the checkout does not exist (a
   production deploy without `--ref` stops there instead: the first production deploy needs `--ref <tag>`), stops
   when the checkout has local changes, fetches (a tag moved on `origin` replaces the local one, a branch deleted on
   `origin` is dropped), stops when the commit `--ref` names (a tag, a branch of `origin` or a SHA) has no
   `deploy/server-deploy.sh` (the checkout stays where it is), checks that commit out as a detached HEAD, then hands
   over to that commit's own `deploy/server-deploy.sh` for the rest;
2. copies `docker/compose/docker-compose.server.yml` to `docker-compose.yml`, writes `.env` (`LOG_ROOT`) and the
   Traefik labels for the domain (`traefik.labels` for the app, `traefik.reverb.labels` for `/app/`, the websocket),
   creates `docker/env/mysql.env` (generated passwords), `php.env`, `artisan.env` and `src/.env` only when they are
   missing, and sets the environment's values in `src/.env` on every deploy (`APP_ENV`, `APP_DEBUG=false`, `APP_URL`,
   `ASSET_URL`, `LOG_LEVEL=info`, `DB_*`, `SESSION_DOMAIN`, `SESSION_SECURE_COOKIE`, `SANCTUM_STATEFUL_DOMAINS`,
   `BROADCAST_CONNECTION=reverb`, `REVERB_HOST=reverb`, `REVERB_PORT=8080`, `REVERB_SCHEME=http`): a hand edit of
   these keys on the server is overwritten by the next deploy. `REVERB_APP_ID`, `REVERB_APP_KEY` and
   `REVERB_APP_SECRET` are generated once, when empty or missing, and kept after that; the output says
   `src/.env: <KEY> generated` and never a value. The Google keys are not among them: on production
   `GOOGLE_CLIENT_ID` and `GOOGLE_CLIENT_SECRET` are set by hand in the server's `src/.env` (Servers, below), and a
   deploy neither overwrites nor prints them; staging has none (a new `src/.env` gets them empty from
   `src/.env.example`, an older one lacks them), so Google sign-in is off there;
3. creates the `footy-knowledge` network and connects the server's Traefik (`traefik-reverse-proxy-*`) to it;
4. builds the images, runs `composer install --no-dev --optimize-autoloader`, `npm ci`, `npm run build`,
   `artisan key:generate` (only when `APP_KEY` is empty), `migrate --force`, `db:seed --force` (content pack and
   catalogue sync, see Content) and `optimize`;
5. `docker compose up -d --remove-orphans`, restarts `php`, `nginx`, `reverb`, `queue` and `scheduler` (the last
   three hold the code and the cached config they started with), waits until `reverb`, `queue` and `scheduler` are
   healthy, checks `/up`
   through the server's Traefik (up to 60 tries, 2 s apart), then a websocket handshake on `/app/<app key>` through
   it (HTTP `101`, up to 30 tries, 2 s apart), and prints `deployed <sha> (<git describe>)`. Every deploy restarts
   `reverb`, which drops every open socket; the browsers reconnect on their own.

A deploy is not atomic. `src` is bind-mounted into `php` and `nginx`, and the deploy changes it in place while they
serve it: the checkout switches the code, `composer install` replaces `vendor`, `npm run build` empties
`src/public/build` before it writes the new build, and `migrate` changes the schema under the running code. For part
of a deploy (a few minutes) the site can answer with errors or a page without its assets. A failed step leaves it in
that mixed state until the next deploy that succeeds.

A failed step or an `/up` other than 200 fails the workflow run. A deploy never replaces data: the
`footy-knowledge-db` volume, `docker/env/mysql.env`, the `APP_KEY` and the Reverb app id, key and secret in
`src/.env` stay as they are (a volume without its `mysql.env` stops the deploy). It never runs `docker compose down`, `git clean` or `artisan up`/`down`,
and it never prints a secret (MySQL passwords, `APP_KEY`, the Reverb app secret): the workflow logs of this public
repository are public.

`--dry-run` changes nothing and prints the settings and the state: HEAD and whether the checkout is clean, the commit
`--ref` resolves to, the volume's creation time, the sha256 of `mysql.env`, whether `APP_KEY` is set (a short sha256
fingerprint, never the value), the mtime of `src/public/build/manifest.json`, the pending migrations, the state of
the `reverb`, `queue` and `scheduler` containers (`reverb: <status>`, `queue: <status>`, `scheduler: <status>`, or
`not created`), the Traefik container
and the `/up` code. Run it before and after a deploy to compare.

### Redeploy by hand

From the developer machine, through the SSH alias (no sudo):

```bash
bash deploy/deploy.sh --env staging                        # main
bash deploy/deploy.sh --env staging --ref <branch|tag|sha>
bash deploy/deploy.sh --env production                     # the commit already checked out again (not a first deploy)
bash deploy/deploy.sh --env production --ref <tag>
bash deploy/deploy.sh --env production --dry-run           # the state only, changes nothing
gh run rerun <run-id>                                      # a workflow run again, with that run's commit (30 days)
```

`deploy/deploy.sh` sends this checkout's `deploy/server-deploy.sh` to a temp file on the server and runs it with
the options (`--host`, `--ssh-user`, `--domain`, `--dir`, `--repo` override the defaults; `--help` lists them). It
exits with the server script's exit code. A manual deploy while a runner deploy holds the lock waits for it (up to
900 s, then it stops with "another deploy is running"; rerun it afterwards). Its output also goes to
`~/.local/state/claude-runs/deploy-<time>.log` on the developer machine; the path is printed at the end.

### Releases and rollback

The normal path is the `/footy-deploy --production` skill, or the same script by hand:

```bash
bash .claude/skills/footy-deploy/scripts/deploy.sh production [--tag vX.Y.Z]    # releases main's head, verifies the deploy
```

It releases only a main head that deployed to staging successfully. `deploy.sh production` first runs the production
gate, the "full suite" (`full-suite.sh`: Pest, Pint, Larastan, vue-tsc, the Vite build, the browser smoke set and the
bundle budget checks), on main's head and publishes only when it passes; a failure releases nothing. It then tags the
latest release's patch + 1 (or `--tag`), follows the "Deploy to production" run and checks
`https://footy-knowledge.com/up`. The fallback without it:

```bash
gh release create <tag> --generate-notes    # tags the latest main and deploys it to production
```

After a verified staging or production deploy, `deploy.sh` runs `sync-skills.sh` on the developer machine: when the
deploy changed `.claude/skills/` or `.claude/agents/`, it fast-forwards the main checkout to `origin/main` and runs
`.claude/skills/install.sh` and `--check`.

Rollback:

```bash
bash deploy/deploy.sh --env production --ref <older-tag>
```

Re-running the older release's deploy run (`gh run list --workflow deploy-on-production.yml`, then
`gh run rerun <run-id>`) does the same, but GitHub re-runs a workflow run only up to 30 days after its first run. A
tag older than the deploy scripts (a commit without `deploy/server-deploy.sh`) cannot be deployed: the deploy stops
before the checkout moves. Migrations do not roll back: the older code runs on the newer schema.

### Runners

One runner per server, registered to `abekarovski/footy-knowledge` as `footy-knowledge-<env>` with the label
`<env>`, in `~<runner user>/actions-runner-footy-knowledge`, running as a systemd service (`./svc.sh install`)
that starts at boot. `deploy/runner-setup.sh` sets it up from the developer machine (`gh` logged in as an admin of
the repository); every step checks first, so it is safe to run again:

```bash
bash deploy/runner-setup.sh --env staging --dry-run       # preflight only: no token, no download, no change, no sudo
bash deploy/runner-setup.sh --env staging                 # sudo asks for the password once
bash deploy/runner-setup.sh --env production --dry-run    # logs in as root on footy-prod
bash deploy/runner-setup.sh --env production
gh api repos/abekarovski/footy-knowledge/actions/runners --jq '.runners[] | [.name, .status] | @tsv'
```

Run it in a terminal, not through a `!` line (staging asks for the sudo password). Its output also goes to
`~/.local/state/claude-runs/runner-setup-<time>.log` on the developer machine. `--host`, `--admin-user`, `--user`,
`--checkout` and `--name` override the defaults (`--help`). It:

- picks `actions-runner-linux-<x64|arm64>-*.tar.gz` of the latest `actions/runner` release for the server's
  `uname -m` and checks its sha256 digest (no version is pinned: the runner updates itself);
- runs a preflight on the server and stops before any change on a problem: no systemd, a runner user that is root,
  not in the `docker` group or not the owner of the checkout, `docker compose version` or
  `git ls-remote origin HEAD` failing as the runner user without an SSH agent (that is how the service fetches;
  when it fails, give that user a key GitHub accepts or set the checkout's `origin` to
  `https://github.com/abekarovski/footy-knowledge.git`, the repository is public);
- registers the runner with a one-hour registration token that never appears in a command line, the output or the
  log (it goes up in a temp file on the server, deleted after the run and, when the run's SSH session fails, by a
  second session on exit), sets `FOOTY_CHECKOUT=<absolute checkout>` in the runner's `.env`, installs and starts the service, and waits
  until GitHub lists the runner `online` with its label.

Before the first registration, and as a standing rule:

- Fork pull requests from every outside contributor need approval before their workflows run. A fork PR can add its
  own workflow that targets `[self-hosted, staging]`; the approval is what stops it. A real `runner-setup.sh` run
  stops unless the policy is set:

  ```bash
  gh api -X PUT repos/abekarovski/footy-knowledge/actions/permissions/fork-pr-contributor-approval \
      -f approval_policy=all_external_contributors
  ```

  Never approve a workflow run on a fork PR.
- The runner user is in the `docker` group, which is root-equivalent on that server: a job can do anything root can.
  The boundary is the triggers (`push` to `main` and `release: published`, both need write access to the
  repository) and the approval rule above. The workflows grant the token no permissions (`permissions: {}`), use no
  actions and expand no `${{ }}` inside `run:`.
- Bootstrap: the runner runs the checkout's current `deploy/server-deploy.sh` for the checkout step. A checkout from
  before that script existed has none, so run one manual deploy first (`bash deploy/deploy.sh --env <env> --ref
  <ref>`); it sends the script from the developer machine and leaves the checkout at a commit that has it.

### Servers (once per server)

- `deploy/server-setup.sh` (production, as root on `footy-prod`): packages, swap, SSH hardening, Docker, the `deploy`
  user in the `docker` group, ufw (22, 80, 443).
- `deploy/traefik-setup.sh` (production, as `deploy`): the Traefik in `~/traefik` from `deploy/traefik/`. It serves
  the Cloudflare origin certificate from `~/traefik/certs/origin.crt` and `origin.key` (the key was generated on the
  droplet and never left it); the script checks both exist and belong together before it starts Traefik.
- `deploy/staging-tailscale.sh` (staging, sudo once): puts the server's Traefik behind the Tailscale Service
  `svc:footy-knowledge`, which ends TLS and passes plain HTTP to Traefik.
- Google sign-in (production only): the OAuth client in the Google Cloud console gets exactly two authorized
  redirect URIs, `https://local-footy-knowledge.com/auth/google/callback` (local) and
  `https://footy-knowledge.com/auth/google/callback` (production); staging has none. Before the first release with
  Google sign-in, set `GOOGLE_CLIENT_ID` and `GOOGLE_CLIENT_SECRET` by hand in `~deploy/footy-knowledge/src/.env`
  and leave `GOOGLE_REDIRECT_URI` empty (the callback follows `APP_URL`, which the deploy sets). The next deploy's
  `optimize` caches them.

`deploy/server-setup.sh` and `deploy/traefik-setup.sh` run from the developer machine over SSH. Their output also goes
to `~/.local/state/claude-runs/server-setup-<time>.log` and `traefik-setup-<time>.log` on the developer machine; the
path is printed at the end.

## Maintenance mode

While the quiz is in development, production runs in Laravel's maintenance mode: every page answers 503 with
"The quiz is in development and coming soon." (`src/resources/views/errors/503.blade.php`, no Vue app), `/api/*`
answers 503 JSON, and `/up` stays 200 for the healthchecks. Staging and local stay off unless switched on there.
The developer keeps the full app through a bypass URL.

One command per environment, run from the developer machine (staging and production over SSH, local in this
checkout):

```bash
bash deploy/maintenance.sh --env production on        # artisan down --secret=..., prints the bypass URL
bash deploy/maintenance.sh --env production off       # artisan up
bash deploy/maintenance.sh --env production status    # on or off, the bypass URL when on, the codes of / and /up
bash deploy/maintenance.sh --env staging on|off|status
bash deploy/maintenance.sh --env local on|off|status
```

`--host`, `--ssh-user`, `--domain` and `--dir` override the defaults (`--help`). The script runs
`docker compose run --rm -T artisan down|up` in the environment's checkout and stops when it has no
`docker-compose.yml` (deploy first; locally `init.sh`). After switching it checks `/` and `/up` through that machine's
Traefik: `on` fails unless `/` is 503 and `/up` 200, `off` fails unless both are 200.

- Bypass URL: `https://<domain>/<MAINTENANCE_SECRET>`, e.g. `https://footy-knowledge.com/<MAINTENANCE_SECRET>`.
  Opening it sets the `laravel_maintenance` cookie and redirects to `/`; that browser then gets the full app. The
  cookie lasts 12 hours (fixed in Laravel); after that, open the bypass URL again. `on` and `status` print the URL.
- The secret: `MAINTENANCE_SECRET=<32 letters and digits>` in `docker/env/maintenance.env` on the machine that runs
  the app (git-ignored, mode 600). The first `on` generates it there; it is never sent from the developer machine and
  never committed. `off` keeps the file, so the bypass URL stays the same across off and on.
- Rotate the secret: on that machine, delete `docker/env/maintenance.env` (or write a new 32-character value into
  it), then run `on` again. Cookies of the old secret stop working at once.
- Deploys and restarts keep maintenance on: the state is the file `src/storage/framework/down` in the bind-mounted
  `src/` (git-ignored), which a deploy (`deploy/server-deploy.sh`, from a runner or `deploy/deploy.sh`),
  `docker compose up -d` and `docker compose restart` don't touch. Only `off` (`artisan up`) removes it.
- Local maintenance must be off before `./e2e.sh`: with it on every page answers 503.

## Realtime

The server pushes events to a signed-in browser over a websocket: Laravel Reverb (the `reverb` service) with Laravel
Echo and pusher-js in the browser. The `queue` service runs the broadcasts.

- One private channel per player, `users.{id}` (`src/routes/channels.php`; the client sees `private-users.{id}`).
  The browser authorises it with `POST /broadcasting/auth` (Laravel's route, session cookie), so the SPA's catch-all
  excludes `broadcasting/`. Only the player may join their own channel.
- An event extends `App\Events\Realtime\UserEvent`: it is queued (`ShouldBroadcast`), sent after the surrounding
  transaction commits, and its payload comes only from `broadcastWith()`, written out by hand, never a model, a
  resource, `Puzzle::$solution` or `Round::$secret`. The events so far are `NotificationCreated`,
  `NotificationUpdated` and `NotificationsDeleted` (`notification.deleted`: `ids`, `unread`) (Notifications),
  `FriendsChanged` (`friends.changed`: `change` `sent`, `accepted`, `declined`, `cancelled` or `removed`, and
  `request_id`, null on `removed`; sent to both players after a change of their requests or friendship; the badge and
  the Friends screen read again), `VersusInviteChanged` (`versus.invite`) and `VersusDuelChanged`
  (`versus.duel`) (Versus) and `SessionsEnded` (`session.ended`, no data): sent after "Log out other
  devices" and a password change; each open tab of the player checks its session, and one whose session is gone is
  sent to the login page and leaves the channel, because Reverb checks `users.{id}` only when a tab subscribes.
- The browser connects through the page's own host: `wss://local-footy-knowledge.com/app/...` locally, Traefik sends
  `/app/` to `reverb` and everything else to `nginx`. `src/resources/views/app.blade.php` writes two metas, `reverb-key`
  (the public app key; without it the client stays offline) and `reverb-port` (from `REVERB_CLIENT_PORT`, only when
  set); host, TLS and port are read at runtime from the page, so one build serves every environment. The secret is
  never rendered. `src/config/reverb.php` allows only the host of `APP_URL` as the origin of a connection.
- On the main local stack the live connection works only through https://local-footy-knowledge.com. Through
  `http://localhost:$NGINX_HTTP_PORT` the page never gets a connection: the socket goes to `nginx`, which has no
  `/app/` route, and the origin `localhost` is not the host of `APP_URL`, the only one Reverb allows. An issue
  stack's `http://localhost:<port>` works: its `reverb-port` meta points the browser at its own Reverb on
  `<port>+30000`, and its `APP_URL` is that `http://localhost:<port>`.
- The Account page has a Live connection row (Connected, Connecting or Offline) and a "Test" button: it calls
  `POST /api/realtime/ping` (auth, 10 a minute, answers 202), which sends the caller a test notification over the
  websocket.

Keys in `src/.env` (`src/.env.example`; `init.sh` and `deploy/server-deploy.sh` fill them, the deploy sets the first
four every run):

| Key | Value |
|---|---|
| `BROADCAST_CONNECTION` | `reverb` (`deploy/env-keys.sh` rewrites a `log` to it). |
| `REVERB_HOST`, `REVERB_PORT`, `REVERB_SCHEME` | Where the PHP containers publish to: `reverb`, `8080`, `http`, inside the compose network. |
| `REVERB_APP_ID`, `REVERB_APP_KEY`, `REVERB_APP_SECRET` | Generated once when empty (6 digits, two times 20 characters of a-z and 0-9) and kept; never printed. |
| `REVERB_CLIENT_PORT` | The port the browser connects to when it is not the page's own; empty except on issue stacks. |

- `reverb` and `queue` run PHP like `php` does and keep the code and the cached config they started with: after a PHP
  change, `docker compose restart reverb queue`. A deploy restarts them (Deploy).
- The database queue stores `available_at` in whole seconds and the worker polls every second (`--sleep=1`), so a
  delayed job runs 1 to 2 s after it is due. To check one locally use an Artisan command, not a tinker closure (tinker's
  `eval` makes a closure unserialisable, and the job fails):

  ```bash
  docker compose exec -T php php artisan tinker --execute='Illuminate\Support\Facades\Artisan::queue("inspire")->delay(now()->addSeconds(10));'
  docker compose logs --tail 20 queue
  ```

- Issue stacks (`.claude/skills/_shared/issue-stack.sh`, `.claude/skills/_shared/worktree-conventions.md`): the stack
  has its own `reverb` and `queue`, with Reverb on `127.0.0.1:<port>+30000` (printed by `up` as
  `websocket ws://localhost:<port+30000>`, a port above 35535 is refused) and its app id, key and secret in
  `.stacks/footy-<port>/reverb.env`.

## Notifications

A message to one player, stored in `notifications` and shown in the bell.

- Table `notifications` (migration `2026_12_01_100000_create_notifications_table.php`): the columns of Laravel's
  database notifications (`id` uuid, `type`, `notifiable_type` and `notifiable_id`, `data` as JSON text, `read_at`,
  timestamps), no foreign key; `App\Models\Notification` extends the framework's model and casts `type` to
  `App\Enums\NotificationType`. `User::notifications()` returns those rows, newest first. A player keeps the newest
  50: `App\Notifications\Notifier` prunes older rows on every `send`. Deleting an account (`AccountDeleter`, also
  `e2e:prune`) deletes the player's rows.
- `App\Notifications\Notifier` is the only writer: `send(User, NotificationType, array $data = [])` stores a row,
  prunes, and broadcasts `NotificationCreated` after the commit; `update(Notification, array $data)` merges `data`
  (`read_at` stays) and broadcasts `NotificationUpdated`. Never `$user->notify()`, a Laravel `Notification` class or
  `Notification::create`. Its other methods:
  - `close(User $user, NotificationType $type, string $key, int|string $value, string $outcome): int` sets `outcome`
    on the player's rows of that type whose `data` has that value under `$key` and no outcome yet (`read_at` stays),
    broadcasts `NotificationUpdated` for each and returns how many changed;
  - `delete(User $user, string $id): bool` deletes one row of the player; `deleteAll(User $user): int` all of them;
    `forget(User, NotificationType, string $key, int|string $value)` the player's rows of that type with that value.
    Each broadcasts one `NotificationsDeleted` when it deleted something;
  - `markAllRead(User)` marks every unread row read, without a broadcast.
- The text is not stored: `Notification::payload()` renders it from `NotificationType` and `data` when it is read.
  The payload is the only shape that leaves the server, in the endpoints and in the events:
  `id`, `type`, `text`, `data`, `actions`, `link`, `created_at`, `read_at`. `actions` is the list of action keys the
  entry offers (empty when none), `link` the page it leads to (or null).
- `GET /api/notifications` (auth) returns `{ data: [the newest 50, newest first], unread }`;
  `POST /api/notifications/read` marks all the caller's notifications read and returns the same shape.
- `DELETE /api/notifications/{id}` (auth) deletes one of the caller's notifications and answers 204; an unknown id,
  another player's or one already deleted answers 404 `{"message":"Notification not found."}`.
  `DELETE /api/notifications` deletes all of the caller's and answers 204, also when there are none. Deleting a
  notification leaves the friend request or challenge it is about as it was.
- The bell: a button (`aria-label` "Notifications", 48 px) with the unread count as a badge (none at 0, `9+` above
  nine), at the top right of every signed-in screen and in the match HUD, never on Log in or Register. It opens the
  list in a sheet titled "Notifications" and calls `POST /api/notifications/read`; the notifications that were unread
  stay marked as new until the sheet closes. The list loads each time the player's private channel is joined (the first time and after every re-join following a
  drop; without a Reverb key once when the shell starts); a new notification arrives live, and while the sheet is open it is marked read again. The text shows as
  plain text. Without a websocket the bell still works: the badge changes on the next load.
- In the list, an entry shows a button for each of its actions ("Accept", "Decline"); the answer stays in the entry's
  text and the buttons go. An answer that finds nothing left to answer reads the list again and, when the entry still
  has no outcome, shows "No longer pending.". A tap on the entry itself closes the sheet and opens its `link`. Each
  entry has a "Delete notification" button, and "Delete all" (shown when the list has entries) deletes them all after a
  confirm. Deletes reach the player's other tabs and devices live (`notification.deleted`).
- Add a type:
  1. add a case to `NotificationType` and its `text($data, $names)` (a Unit test of the text goes in
     `src/tests/Unit/NotificationTypeTest.php`);
  2. `data` holds scalars only; when the text names a player, store the id in `data`, return it from
     `userIds($data)` and read the name from `$names` in `text()`: names are loaded at payload time (one query for a
     whole list), so a rename shows;
  3. declare its buttons and its page in `actions($data)` and `link($data)`, and for each action add a runner keyed
     `<type>:<action>`, with its label, to `src/resources/js/notifications/actions.ts`;
  4. call `Notifier::send` inside the transaction of the thing that happened, and `Notifier::update` or
     `Notifier::close` for later changes;
  5. the bell and its list need no change.
  The types:

  | Type | `data` | Text | Actions | Link |
  |---|---|---|---|---|
  | `Test` (the Account page's "Test" button) | empty | "Test notification: the live connection works." | none | none |
  | `Invite` (Versus) | `invite_id`, `challenger_id`, `outcome` (null while the invite is open, then `accepted`, `declined`, `expired` or `withdrawn`) | "<name> challenged you." and then "Accepted.", "Declined.", "Expired." or "Withdrawn." | `accept`, `decline` while there is no outcome | `/versus` |
  | `FriendRequest` | `request_id`, `user_id` (the sender), and once answered `outcome` (`accepted`, `declined`, `cancelled` or `gone`) | "<name> sent you a friend request." and then "Accepted.", "Declined.", "Request cancelled." or "No longer pending." | `accept`, `decline` while there is no outcome | `/friends?tab=requests` |
  | `FriendAccepted` | `request_id`, `user_id` (the player who accepted) | "<name> accepted your friend request." | none | `/friends` |

  A friend request's entry stays with its outcome when the request is accepted, declined or cancelled; the sender is
  not notified of a decline. A new request deletes the receiver's earlier friend request entries from that sender, and
  deleting the sender's account deletes the entry of a pending request. Entries of requests answered before outcomes
  existed (#72) keep their buttons until the first click, which answers 404 and closes them as "No longer pending.".

## Versus

A 1v1 battle over the classic match: both players get the same five games (Longest Word, Connections, Quickfire, Step
by Step, Associations) with the same puzzles, letters and orders, play at their own pace in any order and see each
other's total and finished rounds live. The higher total wins. It adds no rule to the games, and a battle never counts
in Home, the solo games list, the leaderboard or the match values of `GET /api/me/stats` (its totals and form are under
`versus` and `form`); it has its own history and stats.

How to challenge (players):

- Open Versus from the Versus card on Home. The page shows your player ID (Copy); a friend can challenge you with it or
  with your account email. To challenge, enter the other player's email or player ID and press Challenge.
- The other player must be signed in with the app open (a live connection): an offline player is refused. A challenge
  is also refused while either of you is in a battle or has an invite waiting. The refusals read "You cannot challenge
  yourself.", "No player found.", "You are in a battle.", "You already have a challenge waiting.", "<name> is in a
  battle.", "<name> is busy." and "<name> is offline.". At most 5 invites a minute; a Rematch counts too. No email is
  sent.
- The invited player gets a banner at the top of the screen they are on, also in the middle of a match, with Accept,
  Decline and 15 seconds, and a notifications entry ("<name> challenged you." with the outcome added once known). The
  entry has Accept and Decline too while the invite is open: Accept enters the battle like the banner, Decline leaves
  the player where they are, and a tap on the entry opens `/versus`. The banner is hidden while the notifications list
  is open. The challenger sees "Waiting for <name>…" with Cancel. Declined, withdrawn and unanswered invites close for
  both players at once: "<name> declined.", "<name> withdrew the challenge.", "<name> did not answer." and "The
  challenge from <name> expired.".
- On Accept both players go to the battle together: a short "VS" intro (a tap skips it), then the five games. An
  unfinished solo match stays as it was and can be continued after the battle.
- Full Time is the player's own finish. The first player to reach it starts a 2 minute countdown for the other
  ("Waiting for <name>: 1:58" and "<name> reached Full Time. 1:58 to finish."); the battle ends when both have
  finished or the time runs out, and the score the unfinished player has then stands. The higher total wins, equal
  totals are a draw.
- Forfeit (asks first) ends the battle at once as a loss for the player who pressed it.
- A player whose connection drops, or whose app stops sending its heartbeat for 10 seconds, is shown to the opponent as
  "<name> disconnected" with a 30 second countdown, counted from the drop (the notice appears a few seconds later, so a
  page reload shows nothing). Back in time, the player continues with the same rounds, score and Longest Word clock
  (which keeps running meanwhile); not back, the player loses ("<name> disconnected."). Both players gone at once and
  neither back: the battle is abandoned, no winner, and it counts in nobody's stats.
- Reloading or reopening the app during a battle goes straight back to it.
- The result shows the winner (or "Draw."), the reason when a player forfeited or disconnected, both totals and the
  score of each round. Rematch sends a new invite to the same opponent with new puzzles (none of the last battle's
  when enough others exist). "Battles" (`/versus/history`) lists the finished battles; a row shows both players' score
  per round. Deleting an account ends a running battle as a forfeit by that player; the battles stay for the others
  as "Deleted player".

Timers, all on the server (`src/config/versus.php`; they fire with no browser open):

| Key | Seconds | What |
|---|---|---|
| `invite_seconds` | 15 | An invite stays open this long, then the server expires it. |
| `finish_seconds` | 120 | The finish deadline after the first Full Time. |
| `reconnect_seconds` | 30 | How long a disconnected player has to come back. |
| `heartbeat_seconds` | 3 | The app's heartbeat interval (`heartbeat_ms` of `GET /api/versus/current`). |
| `heartbeat_timeout_seconds` | 10 | No heartbeat for this long makes the player disconnected. |
| `drop_check_seconds` | 3 | The wait after a dropped socket before the server asks whether the player is back. |
| `restart_check_seconds` | 10 | The wait after `reverb:start` before every running battle's players are checked again. |

How it works (developers):

- Versus needs the `reverb` and `queue` services (Realtime). The invite, the finish deadline and the reconnect windows
  are delayed jobs (`src/app/Jobs/Versus/`), each of which checks its row again when it runs, so a late or repeated
  job changes nothing; a passed deadline is also applied when a battle is read, so a stopped queue shows no stale
  battle. The queue worker runs delayed jobs 1 to 2 s after they are due.
- "Offline" and "disconnected" come from the Reverb server: the API asks it whether a socket is subscribed to the
  player's private channel (`App\Versus\ReverbPresence`), and the Reverb process itself queues a check when a player's
  socket is created or removed (`App\Versus\PresenceListener`, registered in `AppServiceProvider`). An answer it
  cannot get is "unknown", never "offline": a missing heartbeat then decides.
- Everything a browser receives about a battle is built in `App\Versus\DuelState` and `InviteState` (names, totals,
  per-round scores, progress and deadlines; never an answer, a guess or the opponent's round state). The routes are
  under `/api/versus/*` and `/api/me/versus*`; a battle's play is played through the ordinary `/api/games/{game}`
  routes. The routes and the rules are in `CLAUDE.md`.
- After a PHP change, `docker compose restart reverb queue`: both keep the code they started with, and the presence
  listener lives in `reverb`.

Trying it with two players locally:

1. Open https://local-footy-knowledge.com in one browser and register or log in. Open it again in a private window
   (or a second browser) and log in as the other player: one browser profile has one session. On the main stack the
   live connection works only through that address (Realtime); on an issue stack use its `http://localhost:<port>`.
   The Account page's "Live connection" row must read Connected on both, or the challenge is refused as offline.
   `docker compose run --rm artisan db:seed --class=PlaytestUserSeeder --force` creates a local account
   (`playtest@footy-knowledge.test`, password `playtest-local-only`) for the second player.
2. On `/versus` of the first player, enter the second player's player ID (Account, or the Versus page) and press
   Challenge; accept in the other window.
3. To skip a wait, call the dev hook as the signed-in player of one of the two windows:
   `POST /api/dev/versus/duels/{duel}/expire` with `{"timer": "finish"}` (the 2 minute deadline, once a player reached
   Full Time) or `{"timer": "away"}` (the reconnect deadline of the player who is marked away; add `"user_id"` to pick
   one). It sets that stored deadline to now and runs the job's code. It exists only with `APP_ENV=local` (404
   anywhere else, so never on staging or production), needs the session cookie and the `X-XSRF-TOKEN` header from the
   `XSRF-TOKEN` cookie, answers 409 when that timer is not set and 403 for a player who is not in the battle. The
   battle's id is `duel.id` of `GET /api/versus/current`.
4. Tests: `test-footy` runs the Pest files in `src/tests/Feature/Versus/` (with a fake presence, no Reverb); the
   versus test of the smoke set (`./e2e.sh`) plays a battle between two players on the real stack.

## Data layer

Five layers of tables (migrations in `src/database/migrations/`):

- **Catalogue**: `entities` (person, club, nation, stadium, competition, edition, national_team) with one child table
  per kind (`people`, `clubs`, `nations`, `stadiums`, `competitions`, `editions`, `national_teams`). A child row can
  only point at an entity of its kind: its `kind` column is a stored generated constant inside a composite foreign
  key to `entities (id, kind)`. `entity_aliases` holds every accepted spelling of an entity (one alias of type `name`
  per entity), shared by all games. Nothing in the catalogue cascades on delete.
  - `editions`: one season of a competition (`competition_id`, `season` "2022" or "2022-23" with `first_year` and
    `last_year` derived from it, unique per competition; nullable host nation, start and end date). Its QID is
    `entities.wikidata_qid`. `national_teams`: nullable `nation_id`, `gender` (`men`, `women`).
  - Facts: `spells`, `club_stadiums`, `honours`, `edition_teams`, `squads`. `honours` has `edition_id` (the
    competition and season come from the edition) and `winner_id`, unique per edition and winner.
  - A team is a club or a national team, never anything else. `spells`, `edition_teams` and `squads` name it with
    the pair `team_id` + `team_kind`: `team_kind` references the lookup table `team_kinds` (exactly `club` and
    `national_team`), and `(team_id, team_kind)` references `entities (id, kind)`. A national team career is a spell
    at a national team (`team_kind` `national_team`); a snapshot spell is a club spell.
  - `edition_teams`: the teams of an edition with final position (the winner is 1), stage reached (`Stage`) and
    played, won, drawn, lost, goals for and against, points. `squads`: the people of a team in an edition (shirt
    number); its `(edition_id, team_id, team_kind)` must be a row of `edition_teams`.
  - No importer fills `editions` (other than from `honours`), `edition_teams`, `squads`, `national_teams` or
    national team spells yet.
- **Content**: `puzzles` (one row per Connections set, Quickfire question, Step by Step or Associations puzzle) with
  `content` (what a player sees), `solution`, `context_id` (the competition, edition, club or national team the
  puzzle is about), `difficulty` (1 easy to 3 hard) and `tags` (the Wikidata QIDs a Quickfire question, a Step by Step
  puzzle or an Associations puzzle involves), the last four never serialised; `puzzle_entities` is derived from the
  solution, the context (role `context`) and the tags (role `tag`) on every save, and by the scope resolution for a tag
  whose entity came later. `lexicon_words` is the Longest Word word list; `word_suggestions` are player-suggested words
  for review.
- **Scopes**: `scopes` (`slug`, `name`, `kind` competition, nation, club or era, the anchor `entity_id`, whose kind
  the database checks against `kind`, and an era's `from_year`/`to_year`), from the pack's `scopes.json`.
  `scope_entities` (the entities inside a scope) and `puzzle_scopes` (the puzzles that belong to it) are derived by
  `App\Scopes\ScopeResolver`, never written by hand.
- **Play**: `round_sets` (solo, duel, daily; nullable `scope_id`, the scope its puzzles came from) with `rounds` and
  `round_puzzles`; `plays`, `play_rounds`, `guesses`; `duels` and `duel_invites` (Versus); `leaderboard_entries`.
  - `duels`: a row exists once an invite is accepted (`status` `active` or `finished`). Besides the two players,
    `round_set_id` (unique; the set's two plays are the players' sides) and `winner_id` (null on a draw and when
    abandoned) it has `started_at`, `finish_deadline_at`, `finished_at`, `end_reason` (`completed`, `deadline`,
    `forfeit`, `disconnect`, `abandoned`), `forfeited_by`, `challenger_away_until` and `opponent_away_until`, and
    `challenger_seen_at` and `opponent_seen_at`. A battle's totals and per-round scores are `plays.total_score` and
    `play_rounds.score` of its round set, not copied.
  - `duel_invites`: `challenger_id`, `opponent_id`, `status` (`pending`, `accepted`, `declined`, `withdrawn`,
    `expired`), `expires_at`, `answered_at`, `duel_id` (only an accepted invite has one), `rematch_of_duel_id` and
    `notification_id` (the invited player's bell entry; no foreign key, the notifications prune may delete it).
  - The outcome of a finished battle for a player: abandoned, else forfeit when `forfeited_by` is the player (a
    Forfeit, a reconnect timeout and a deleted account), else win when `winner_id` is the player, draw when it is null,
    else loss.
- **Friends**: `friendships` (one row per pair of players, the lower user id in `user_one_id`; a unique index and a
  `CHECK (user_one_id < user_two_id)` make a second row for a pair impossible in either direction) and
  `friend_requests` (pending requests only, unique per sender and receiver, never to yourself; accept, decline and
  cancel delete the row). Deleting an account deletes its friendships and requests.

Rules enforced in code:

- `App\Catalogue\EntityWriter` is the only way to write entities: the entity, its child row and its name alias go in
  one transaction.
- `App\Puzzles\*Schema` validate `content` and `solution` per game on every save (`ValidationException`).
- A puzzle used by a round is frozen: changing its `content` or `solution` throws `PuzzleLockedException`; save the
  edit as a new puzzle with `supersedes_id` and retire the old one.
- `App\Support\TextNormalizer::norm()` is the prototype's `norm()`; `lexiconWord()` gives the 2 to 12 letter A-Z
  form Longest Word uses.
- `App\Scopes\ScopeResolver` derives a scope's entities from its kind and anchor:
  - competition: the competition, its editions, their teams, the people in their squads, and the people with a spell
    at a club of an edition whose years overlap the edition's (a spell with no start year never overlaps, one with
    no end year is still running);
  - era: the same, for the editions whose first year is in `from_year`..`to_year` (`1992` takes 1992-93 on);
  - nation: the nation, its men's national teams, the people with a spell at one of them, and the editions those
    teams played with their competitions (`people.nation_id` does not count);
  - club: the club, the people with a spell at it, and the editions it played with their competitions.
- A puzzle (of any status) belongs to a scope when it links at least one person, club, national team, competition or
  edition (any role, `context` and `tag` included) and every one of them is in the scope. A Step by Step puzzle with
  tags follows its own rule: it belongs to a scope when a person, club or national team tag is in the scope, or a
  competition tag is the competition of that competition scope, and its context, if it has one, is in the scope; its
  other links don't count. Nation and stadium links never decide. A game with a `scope_id` picks only published puzzles
  of that scope; no player can choose a scope yet.

### Account deletion

`DELETE /api/account` (Account page, "Delete account") soft deletes the account in one transaction
(`App\Accounts\AccountDeleter::delete()`), so the other player of a duel keeps the battle. A battle that is running
ends first as a forfeit by the deleted player (the result reads "Deleted player forfeited.") and the pending invites
the player sent or received close.

- Kept: the `users` row, anonymised: `deleted_at` set, name "Deleted player", email `deleted-<id>`
  (`deleted-<id>@e2e.test` for an `@e2e.test` account in any letter case; register and email change refuse that
  address, 422), an empty password, no remember token, no verification date.
  Every duel the player took part in with its round set, both duel plays with their `total_score`, and both players'
  `play_rounds.score` on them.
- Removed: the solo and single plays with their rounds and guesses, round sets left without plays and without a
  duel, the player's word suggestions, reports, leaderboard entries and sessions, and the player's own `guesses` and
  `play_rounds.state` on the duel plays (the other player's stay).
- Nulled: `word_suggestions.reviewed_by` and `puzzles.created_by` where they point at the player.
- Nobody can log in to a deleted account: its old email and password fail like unknown credentials, and an old
  session or remember cookie is unauthenticated. The old email can register again as a new account. A lookup of a
  player never finds a deleted account, and no live account can take the name "Deleted player".
- `artisan e2e:prune` hard deletes instead (`AccountDeleter::purge()`): every `@e2e.test` account, including the
  ones a test deleted through the Account page, with its duels and invites.

## Content

The live quiz content (catalogue entities, Quickfire questions, Connections sets, Step by Step and Associations
puzzles, Longest Word words, scope definitions) is the content pack in `src/database/content/`: `entities.json`,
`quickfire.json`, `quickfire-generated.json` (written only by `content:generate-quickfire`), `connections.json`,
`step_by_step.json`, `associations.json`, `associations-generated.json` (written only by
`content:generate-associations`, from the catalogue; pack `README.md`, "Generated items"), `words.json`, `scopes.json`.
A puzzle may name a `context` (the QID of the competition or club it is about). Its `README.md` has the file format,
the source rules and the reviewer checklist. Content changes go only through the pack and a reviewed pull request;
never edit puzzles or words in the database by hand.

Step by Step puzzles are also generated from the catalogue: `content:generate-step-by-step` writes
`src/database/content/step-by-step-generated.json`, which is reviewed as a git diff, committed and synced by `db:seed`,
not by `content:sync`. Run `content:sync` and `catalogue:sync` first; it refuses a database that was not synced with the
current catalogue snapshot. The popularity of an answer is its Wikidata sitelink count, `entities.sitelinks`, which
`catalogue:sync` loads from the snapshot's entity lines. The pack `README.md` has the clue order, the accepted short
forms, the popularity threshold, the difficulty formula, the two exceptions to the source and entity rules for
generated puzzles, and how to move a hand-written Step by Step draft from `drafts/` into the pack.

```bash
docker compose run --rm artisan content:generate-step-by-step         # rewrite the generated Step by Step file
docker compose run --rm artisan content:sync --dry-run                # validate, print what would change, write nothing
docker compose run --rm artisan content:sync --dry-run --check-qids   # also compare every entity with Wikidata
docker compose run --rm artisan content:sync                          # write the changes
docker compose run --rm artisan content:sync --path=<dir>             # sync another pack directory
docker compose run --rm artisan content:generate-quickfire            # local only: rewrite quickfire-generated.json
```

`--path` is a path inside the container, where `src/` is `/var/www/html`.

`content:sync` validates the whole pack first: a pack with errors is refused with every error listed and nothing is
written; warnings (a `facts_as_of` older than `content.stale_after_days`, 90; a Wikidata mismatch) are printed and
the sync goes on. Then, in one transaction, it brings the database in line with the pack and prints one line per
section (`entities`, `quickfire`, `connections`, `step_by_step`, `associations`, `words`, `scopes`), e.g.
`quickfire: 2 created, 1 retired, 7 unchanged`, followed by the `scope_entities` and `puzzle_scopes` lines of the
scope resolution (not on a dry run):

- entities are matched by `wikidata_qid` (`EntityWriter::syncByQid()`): created, or name and aliases updated;
- a new puzzle key is created and published; a changed `facts_as_of`, `context`, `difficulty` or `tags`, or a
  changed content or answer of a puzzle no round has used, updates the row in place; a changed content or answer of
  a played puzzle creates a new published row with `supersedes_id` and retires the old one; a key that left the pack
  is retired, never deleted;
- scopes are matched by `slug`: created or updated, never deleted (a round set may reference one);
- a new word is created (`source` `seed`), a disabled one that is back in the pack is enabled, a word that left the
  pack is disabled and its row kept.

A second run with the same pack reports only `unchanged` and writes nothing. `--check-qids` sends requests to
Wikidata with the User-Agent `FootyKnowledge/1.0 (<contact>)` Wikimedia asks for: the contact is
`CONTENT_CONTACT_EMAIL` from the git-ignored `docker/env/artisan.env` when set, else the repository URL
`https://github.com/abekarovski/footy-knowledge`. Never put an address in the repository: `artisan.env.example` keeps
it empty.

Deploy: `artisan migrate --force` followed by `artisan db:seed --force`. `db:seed` runs `ContentPackSeeder` (the
same sync), then `CatalogueSeeder` (`catalogue:sync`, below), then `GeneratedContentSeeder` (the generated
Associations puzzles), then `ConnectionsGeneratorSeeder` (the generated Connections puzzles), then `LexiconSeeder` (the
entity words of Longest Word), then `StepByStepGeneratedSeeder` (the generated Step by Step file, printed as
`step_by_step_generated`), then `ScopeSeeder` (the scope resolution, below); a pack, snapshot or generated file with
errors stops the seed, and a pack error stops it before the catalogue writes anything. A catalogue snapshot that is the
one the last real sync recorded (a fingerprint of its files, the pack's `entities.json` and the sync code:
`src/app/Catalogue/` recursively, `config/catalogue.php`, the classes under `app/` it uses and the migrations, table
`catalogue_fingerprints`) is skipped with one line, so a deploy that changes no catalogue file does not sync it again;
`ScopeSeeder` runs either way. `artisan catalogue:sync --force` syncs regardless.

### Scopes

A scope ("World Cup", "Spain", "Premier League since 1992") is a rule over the catalogue, defined in `scopes.json`.
Which entities and puzzles are in it is derived (Data layer, above), never listed by hand (the `tags` of a Quickfire
question or a Step by Step puzzle name the entities it involves). `db:seed` seeds
`premier-league`, `world-cup`, `spain-nt` and `pl-since-1992`.

```bash
docker compose run --rm artisan scopes:resolve     # derive scope_entities and puzzle_scopes, write only what differs
docker compose run --rm artisan scopes:coverage    # published puzzles per scope, game and difficulty, and the gaps
```

- The resolution runs after every `content:sync` and `catalogue:sync` that is not a dry run and in `db:seed`;
  `scopes:resolve` is for a manual run. A puzzle whose links change (new, new solution, new context, new tags) gets
  its own `puzzle_scopes` rows updated on save. A second run writes nothing.
- `scopes:coverage` prints one line per scope and game (`world-cup quickfire: 3 published, minimum 10`) for every
  game but Longest Word, then `Below the minimum:` with every scope and game that has fewer published puzzles than
  one round needs (Quickfire 10, Connections, Step by Step and Associations 1). Quickfire, Step by Step and Associations
  also get a line per difficulty after each scope (`world-cup quickfire by difficulty: easy 1, medium 1, hard 1,
  unrated 0`) and one for all published puzzles of the game (`all quickfire by difficulty: …`,
  `all step_by_step by difficulty: …`, `all associations by difficulty: …`). It is a report and always exits 0.

### Report a problem

Every round (not Full Time) has a "Report a problem" button in the match HUD that opens the form in a sheet. It
sends `POST /api/games/{game}/report` (`round`, `target`, `note` of at most 500 characters), which stores a
`pending` row in `content_reports` and answers 204 with an empty body, so a report never tells the player anything
about the answer. The puzzle is the reported Quickfire question or the
round's puzzle; for Longest Word there is none and the word is at the start of the note. To read them:

```bash
docker compose run --rm artisan content:reports                   # pending reports, oldest first, with the puzzle key
docker compose run --rm artisan content:reports --status=fixed    # another status: pending, fixed or rejected
```

### Drafting (local only)

The draft commands help write new content; run them locally, never on a server. They write only into
`src/database/content/drafts/` (a draft of the same name is replaced), never into a live pack file, and
`content:sync` never reads `drafts/`. Moving an item from a draft into the live pack is a person's work, described in
`src/database/content/README.md`.

```bash
docker compose run --rm artisan content:draft-people --min-sitelinks=40   # drafts/people-<date>.json
docker compose run --rm artisan content:draft-winners Q19317              # drafts/winners-Q19317.json
docker compose run --rm artisan content:draft-results fjelstul 2022       # drafts/results-fjelstul-2022.json
```

- `content:draft-people` drafts footballers with at least `--min-sitelinks` (default 40) Wikidata sitelinks,
  `content:draft-winners` "Who won ...?" Quickfire items, `content:draft-results` World Cup match scores.
- `content:draft-people` and `content:draft-winners` call Wikidata with the same User-Agent as `--check-qids`
  (`CONTENT_CONTACT_EMAIL`, else the repository URL). Wikidata items are cached by QID and revision in
  `src/storage/app/content-cache/` (git-ignored).
- `content:draft-winners` accepts only `Q19317` (FIFA World Cup), the one competition with datasets to cross-check
  against. `content:draft-results` accepts the source `fjelstul` or `worldcup` (openfootball) and a men's World Cup
  year from 1930 to 2022; it calls no Wikidata.
- The datasets (Fjelstul World Cup Database, openfootball, martj42/international_results) are read at the commits
  pinned in `App\Content\Drafting\Datasets`. Winners and results are cross-checked: a winner against Fjelstul
  `tournaments.csv` and the final against Fjelstul `matches.csv` and martj42 `results.csv`; a `fjelstul` score
  against martj42, a `worldcup` score against Fjelstul. A disagreement is left out of the draft and printed in the
  command output only, for a person to check.

### Prototype fixture

`src/database/seeders/data/prototype.json` is the prototype's `DATA` object verbatim, extracted by evaluating it from
`docs/reference/artifact.html`:

```bash
docker compose run --rm -T --no-deps --entrypoint node npm -e "$(cat docs/reference/extract-data.cjs)" \
    < docs/reference/artifact.html > src/database/seeders/data/prototype.json
```

`PrototypeContentSeeder` imports it, but only as the Pest fixture behind `seedContent()` in `src/tests/Pest.php`;
`db:seed` does not run it, and it is not edited for content. On a database seeded with it, the next sync retires
its 16 puzzles.

## Catalogue

The catalogue beyond the pack's entities (footballers with at least 30 Wikidata sitelinks, their clubs and spells,
the clubs' home stadiums, the nations of all of them) comes from Wikidata through a committed snapshot in
`src/database/catalogue/`: `nations.jsonl`, `stadiums.jsonl`, `clubs.jsonl`, `people.jsonl`. Its `README.md` has
the format, the column ownership, the refresh steps and the measured timings. Servers never call Wikidata: they load
the committed files.

```bash
docker compose run --rm artisan catalogue:sync --dry-run    # validate, print what would change, write nothing
docker compose run --rm artisan catalogue:sync              # write the changes (db:seed runs this too); skipped when unchanged since the last sync
docker compose run --rm artisan catalogue:sync --force      # sync although the snapshot is the one the last sync recorded
docker compose run --rm artisan catalogue:fetch             # local only: rewrite the snapshot from Wikidata
docker compose run --rm artisan catalogue:fetch --sitelinks-only   # local only: rewrite only sitelinks.jsonl (the popularity signal of the Quickfire and Associations generators)
```

- `catalogue:sync` validates the whole snapshot and the pack first (every error listed, nothing written), then
  matches entities by `wikidata_qid` in one transaction and prints one line per section (`nations`, `stadiums`,
  `clubs`, `people`, `spells`, `club_stadiums`), then the scope resolution's lines (not on a dry run). Pack entities
  keep the name and aliases of `src/database/content/entities.json`; the snapshot fills their child columns, spells
  and club stadiums. A second run with a changed snapshot or code reports only `unchanged` and writes nothing; one with nothing
  changed is skipped (one line with the fingerprint, before the snapshot is read) unless `--force`. `--path=<dir>`
  loads another snapshot directory.
- `catalogue:fetch` refuses to run outside `APP_ENV` `local` (and `testing`). It writes the four files only when the
  whole fetch succeeded and prints what it left out: teams whose P31 class `App\Catalogue\Fetch\TeamClassifier`
  does not know, positions `App\Catalogue\Fetch\PositionResolver` cannot map, dropped FIFA codes. Review that
  report and the git diff of the four files, then commit them. `--min-sitelinks=<n>` (default 30) changes the
  threshold, `--path=<dir>` the output directory (a path inside the container, where `src/` is `/var/www/html`).
  Its Wikidata requests use the same User-Agent and cache as `--check-qids`; a full run takes 7 to 12 minutes and
  about 1.1 GB of memory, the cache grows to about 2.9 GB.
