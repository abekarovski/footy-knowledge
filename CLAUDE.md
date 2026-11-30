# Footy Knowledge

Single-player football quiz: Laravel 13 (PHP 8.5) API + Vue 3 SPA (inside Laravel, `src/resources/js`), MySQL 9.5,
Docker, served by the shared Traefik at https://local-footy-knowledge.com. Setup and aliases: `README.md`.

## Rules

- `docs/reference/artifact.html` (the original single-file quiz) is the source of truth for rules, texts and scoring,
  not for look and CSS (those follow the issue that changes them). A difference from it in rules, texts or scoring is a
  bug unless written down as a decision here.
- Answers never reach the browser before they are revealed: `Puzzle::$solution` and `Round::$secret` are hidden from
  serialisation (tested). Keep it that way for every new field and endpoint.
- Notifications are written only through `App\Notifications\Notifier` (never `$user->notify()`, a Laravel
  `Notification` class or `Notification::create`). Exempt: `App\Accounts\AccountDeleter` deletes a deleted
  player's rows. What leaves the server is `Notification::payload()`. Every broadcast event extends
  `App\Events\Realtime\UserEvent` and builds its payload only in `broadcastWith()`, never from a model or public
  properties.
- Catalogue writes go through `App\Catalogue\EntityWriter`; `puzzle_entities` is derived, never written by hand.
  Exempt: migrations that backfill or reshape existing rows; they use the query builder (e.g.
  `src/database/migrations/2026_11_29_100000_add_years_to_spells_table.php` backfills `spells` with `DB::table()`).
  `scope_entities` and `puzzle_scopes` are derived by `App\Scopes\ScopeResolver`, never written by hand.
- Content changes go only through the pack in `src/database/content/` (format, sources, reviewer checklist: its
  `README.md`) and a reviewed PR. No hand edits of puzzles or words in the database, no content edits in
  `prototype.json`: `PrototypeContentSeeder` is only the Pest fixture behind `seedContent()`.
- The catalogue beyond the pack (people, clubs, stadiums, nations, spells, club stadiums) comes only from the
  committed Wikidata snapshot in `src/database/catalogue/` (format and refresh steps: its `README.md`), loaded by
  `catalogue:sync`. The snapshot is regenerated only by `catalogue:fetch` on a developer machine, reviewed as a git
  diff and committed; servers never call Wikidata. Pack entities own their name and aliases; the snapshot fills
  their child columns, spells and club stadiums.
- Tests run on MySQL only (`phpunit.xml` pins it): SQLite doesn't enforce the composite foreign keys the same way.
- Test first: every change starts with a failing test (Pest for the API, Playwright in `src/e2e` for what a player
  does in the browser), then the code. A change is done when `artisan test` and `./e2e.sh` both pass and the flow was
  walked in the browser. The footy skills' coder agents run only their own tests; the skill's final gate (full
  `checks` and full `e2e` through `issue-stack.sh`) is that check. Never delete tests with the behaviour they cover
  while the frontend still calls it.
- Never guess a checkable fact (versions, tags, commands, ports): check it at the source or with a real run.
- Everything runs in the compose services; nothing is installed on the host.
- No AI attribution anywhere: commits, comments, docs.
- Deploy workflows run on self-hosted runners of a public repo: they trigger only on `push` to `main` and
  `release: published`, never on `pull_request`/`pull_request_target`; `permissions: {}`; no `uses:`; no `${{ }}`
  inside `run:` (values come in through env vars). Deploy scripts never print a secret (MySQL passwords, `APP_KEY`,
  the registration token), because workflow logs are public. Never approve a workflow run on a fork PR.

## Commands

```bash
docker compose run --rm artisan test                                       # Pest (mysql-testing)
docker compose run --rm --no-deps --entrypoint ./vendor/bin/pint artisan    # Pint (--test to check only)
docker compose run --rm --no-deps --entrypoint ./vendor/bin/phpstan artisan analyse --memory-limit=1G   # Larastan level 6
docker compose run --rm npm run build                                       # Vite build into src/public/build
docker compose run --rm npm run typecheck                                   # vue-tsc
docker compose run --rm artisan content:sync --dry-run                      # validate the content pack, write nothing
docker compose run --rm artisan catalogue:sync --dry-run                    # validate the catalogue snapshot, write nothing
docker compose run --rm artisan catalogue:fetch                             # local only: rewrite the snapshot from Wikidata
docker compose run --rm artisan db:seed --force                             # pack sync, catalogue sync, scopes (idempotent)
docker compose run --rm artisan scopes:resolve                              # derive scope_entities and puzzle_scopes
docker compose run --rm artisan scopes:coverage                             # published puzzles per scope and game, gaps
./e2e.sh                                                                    # Playwright browser tests (stack must be up)
./e2e.sh --project=motion                                                   # only the motion-on smoke (motion.spec.ts)
./e2e.sh --update-snapshots --grep @visual                                  # regenerate the screenshot baselines
docker compose run --rm -T -e E2E_TOOLS=1 e2e --project=tools               # render the app icons from icon.svg
bash deploy/tests/run.sh                                                    # shellcheck, bats and actionlint for deploy/, .github/workflows/, the issue-stack and footy-deploy scripts
bash deploy/maintenance.sh --env local|staging|production on|off|status     # maintenance mode (README)
docker compose logs -f reverb queue                                         # the websocket server and the queue worker
docker compose restart reverb queue                                         # after a PHP change: they keep the code they started with
```

`./e2e.sh` passes its arguments to `playwright test`, not the environment: the `tools` project exists only with
`E2E_TOOLS=1` inside the container, so the icons run uses `docker compose run -e`. It writes
`src/public/icons/icon-{192,512,maskable-512}.png`; commit them after editing `icon.svg`.

## Layout

- `src/app/Enums/`: every category column (varchar in MySQL, backed enum cast on the model). `RoundSetKind::Solo` is
  the five-game match (the API's mode `match`), `RoundSetKind::Single` a single play of one game (mode `single`).
- `src/app/Models/`: accounts (`User`: soft deletes; a deleted account stays anonymised, name `User::DELETED_NAME`
  "Deleted player"; player lookups use `User::query()`, so a deleted account is never found; `Play::user` and
  `Duel::challenger|opponent|winner` include trashed users), catalogue (`Entity` + `Person`, `Club`, `Nation`,
  `Stadium`, `Competition`, `Edition`, `NationalTeam` (gender `TeamGender`), `EntityAlias`, `Spell` (`team_id` +
  `team_kind`: a club or a national team), `ClubStadium`, `Honour` (per `Edition`), `EditionTeam` (stage `Stage`),
  `Squad`), scopes (`Scope`, kind `ScopeKind`), content (`Puzzle` (`context_id`), `PuzzleEntity`, `LexiconWord`,
  `WordSuggestion`, `ContentReport` on `content_reports`, status `ReportStatus`), play (`RoundSet` (`scope_id`),
  `Round`, `RoundPuzzle`, `Play`, `PlayRound`, `Guess`, `Duel`, `LeaderboardEntry`), friends (`Friendship`: one row
  per pair, the lower user id first, `pair()` orders two ids; `FriendRequest`: pending requests only), notifications
  (`Notification` on `notifications`, extends the framework's `DatabaseNotification`, `type` is `NotificationType`;
  `User::notifications()` returns them newest first). `Play` scopes `matches()` (kind solo) and `singles(Game)` (kind
  single, that game's round); every match query goes through `matches()`.
- `src/app/Catalogue/`: `EntityWriter` (`create()`, `findOrCreate()` (merges aliases), `syncByQid()` (the pack
  sync), `syncCatalogue()`, `replaceSpells()`, `replaceClubStadiums()`), `CatalogueSnapshot` (loads and validates
  the snapshot, every error in one run), `CatalogueSync` (one transaction, writes only what differs), `Season`
  (`years()`: "2022" and "2022-23" to first and last year, used by `Edition`), `Fetch/`
  (`CatalogueFetcher`, `TeamClassifier`, `PositionResolver`, `SnapshotWriter`; used only by `catalogue:fetch`).
  Commands `catalogue:sync`, `catalogue:fetch` in `src/app/Console/Commands/`. `Position` enum in `src/app/Enums/`.
- `src/app/Content/`: `ContentPack` (loads and validates the pack, every error in one run), `ContentSync` (one
  transaction: create, update, supersede, retire puzzles; enable, disable words), `SyncReport`, `Wikidata/` (client:
  User-Agent contact `CONTENT_CONTACT_EMAIL`, else the repo URL; retries 429, 502, 503, 504, maxlag; paced), `Drafting/` (Phase
  2 drafters, write only into `database/content/drafts/`). Commands `content:sync`, `content:reports`,
  `content:draft-people|winners|results` in `src/app/Console/Commands/`.
- `src/app/Scopes/`: `ScopeResolver` (`resolve()`: `scope_entities` from each scope's rule, then `puzzle_scopes`
  from `puzzle_entities`, one transaction, writes only what differs; `resolvePuzzle()`, called by
  `Puzzle::syncEntities()`). Run by `ScopeSeeder`, `scopes:resolve`, and `content:sync` and `catalogue:sync` after a
  sync that is not a dry run. `scopes:coverage` prints the published puzzles per scope and game and the combinations
  below what one round needs (a report, always exits 0).
- `src/app/Game/`: the game API. `GameService` (start(user, ?scope), current, refresh, finish, act under a row lock)
  stores a match as a `RoundSet` (kind solo, `scope_id`) with one `Play`; `startSingle()`/`currentSingle()` do the
  same for a single play of one game (kind single, one round at position 1, no scope). A player has one match and one
  single play per game in progress at once; starting one finishes only the play in progress of the same scope. A play
  finishes on its own once every round is completed and settled (`Round::isSettled()`; Longest Word with a word
  outside the list is not). `Rounds/` has one handler per game (`prepare(?Scope)`: with a scope, puzzles only from
  `puzzle_scopes`; `puzzlesNeeded()`: Quickfire 10, Connections, Step by Step and Associations 1, Longest Word 0;
  actions, `view`, `score`) and `Rounds` (play order, API keys: `longest_word`, `connections`, `quickfire`, `steps`,
  `associations`; `forKey()`: the handler of a key, null when unknown). No player can choose a scope yet. Every answer
  is written to `guesses`; Longest Word's "count it" writes a pending `word_suggestions` row.
- `src/app/Accounts/`: `AccountDeleter`, one transaction per call (up to 3 runs on a deadlock); no user foreign key
  cascades. Each first locks the users rows in id order, the lock every `FriendGraph` write takes first.
  - `delete(User)`: the soft delete of `DELETE /api/account`. Keeps the `users` row, anonymised (`deleted_at`, name
    "Deleted player", email `deleted-<id>` (`deleted-<id>@e2e.test` for an `@e2e.test` account), empty password, null
    `remember_token` and `email_verified_at`), every duel the user took part in with its round set, both duel plays
    with `total_score` and both players' `play_rounds.score`. Removes the user's own `guesses` and
    `play_rounds.state` on those duel plays (the other player's stay). The old email can register again.
  - `purge(list<int> $userIds)`: the hard delete of `e2e:prune`, trashed users included: duels, then `removeOwned()`,
    then `forceDelete()`.
  - `removeOwned()` (both): word suggestions, reports, leaderboard entries, the plays but `keepPlays` (the duel plays
    of `delete()`; play rounds and guesses cascade), round sets left without plays and without a duel, nulls
    `word_suggestions.reviewed_by` and `puzzles.created_by`, deletes the player's `notifications` rows (no foreign
    key covers them), the friend requests sent or received, the friendships on either side, the sessions and the
    user identities (`user_identities`: a later Google sign-in with that `sub` starts a new account).
- Google sign-in (Socialite, `laravel/socialite`): `GET /auth/google/redirect` (`throttle:10,1,google-redirect`) and
  `GET /auth/google/callback` (`throttle:10,1,google-callback`; own counters, so Google round trips never use up the
  password login's 5 a minute) in `src/routes/web.php` (web group, above the SPA catch-all),
  `App\Http\Controllers\Auth\GoogleController`. Both answer 404 unless `GOOGLE_CLIENT_ID` and `GOOGLE_CLIENT_SECRET`
  are set (`config/services.php` `google`; `App\Accounts\GoogleSignIn::enabled()`, the only switch). Accounts are
  matched by Google `sub` in `user_identities` (`UserIdentity`, provider `IdentityProvider::Google`), never by email,
  and an account has at most one Google identity (unique indexes on `(provider, provider_user_id)` and
  `(user_id, provider)`; `GoogleSignIn::link` maps a clash on the second, `GoogleSignIn::ONE_PER_PROVIDER_INDEX`, to
  `already_linked` and any other to `taken`). A guest's callback (`GoogleSignIn::resolve`): a known `sub` signs in
  to its account; an unknown `sub` with an unverified email creates nothing (`google_unverified`); an unknown `sub`
  whose email belongs to an account is refused (`google_email_taken`, also for a second Google account with that
  email): Google is never linked by email, the app does not verify emails, so anyone could have registered that
  address; otherwise it creates the account (`GoogleName`: the Google name cut to whole graphemes of at most 20 code
  points, the `max:20` of `AccountRules::name()`, else (empty, or not a string in Google's answer) the email local
  part; `password` NULL). Refusals (`App\Enums\GoogleSignInRefusal`) and cancels go to
  `/login?error=google_cancelled|google_failed|google_unverified|google_email_taken`; success always lands on `/` (a
  `next` is not carried) and sets the remember cookie. Only Google's `error=access_denied` is a cancel
  (`google_cancelled`, `link_cancelled`, `cancelled`); any other `error` value ends in the failed code of the mode
  (`google_failed`, `link_failed`, `failed`) and is `report()`ed as a `RuntimeException` naming the value
  (`GoogleController::googleError`). The redirect of a signed-in player who goes to Google stores
  `auth.google_started_by` (the user id; a guest's redirect forgets it); the callback pulls it in every outcome, and a
  callback that finds it with nobody signed in (the sign-in ended while the session stayed) goes to
  `/login?error=google_failed` without resolving: a confirm or link round trip never signs in or creates an account.
  A signed-in player's callback never signs in or switches
  accounts: with a fresh link request (`App\Accounts\GoogleLink`, session key `auth.google_link`, 300 s, used up by
  the first callback that gets a Google profile, whatever its outcome; an `error` (cancel or failure), a failed state
  check or Google unreachable leaves it until it expires, so a cross-site callback cannot turn the real return into a
  confirmation) it links the `sub` (`GoogleSignIn::link`) and goes to
  `/account?google=linked|taken|already_linked|link_failed|link_cancelled` (`taken`: the `sub` belongs to another
  account; `already_linked`: the account already has a Google identity; `link_failed`: state check, Google unreachable,
  an unreadable answer, no `sub` or an `error` other than `access_denied`); with a link request of this player older than 300 s (`GoogleLink::isExpired`)
  it forgets the request, links and marks nothing and goes to `/account?google=link_expired` (a request of another
  player is forgotten and ignored); otherwise it only confirms (`GoogleConfirmation`, 300 s in the session) and goes
  to `/account?google=confirmed|cancelled|failed|mismatch`, or `not_needed` without asking Google or marking anything
  for a player with a password (a confirmation never replaces it). The redirect sends a signed-in player with a
  password and no fresh link request straight to `/account?google=not_needed`, without Google. Every failure getting the Google profile
  (`GoogleController::googleUser`) ends in the failed code, never a 500: a failed state check silently, anything
  else (Google unreachable, a malformed answer) `report()`ed. Confirm with Google and Link Google send
  `prompt=select_account consent`; Google offers no re-authentication
  (https://developers.google.com/identity/siwg/security-bundle: "Google does not support Google Account reauth
  requests"), and a Google-only account's credential is the Google session itself. Guest sign-in sends no `prompt`.
  Google tokens are never stored.
  `User::getAuthPassword()` returns `''` for a NULL password: the session guard refuses a remember cookie for a user
  whose password is not a string. `app.blade.php` writes `<meta name="google-enabled" content="1|0">`, never a key.
  `App\Auth\E2eGoogleProvider` (registered only when `app()->isLocal()`) answers the Playwright stub's
  `e2e:<base64url JSON>` codes only for `@e2e.test` emails with a `sub` starting `e2e-`
  (`E2eGoogleProvider::SUB_PREFIX`, `GOOGLE_SUB_PREFIX` in `e2e/support.ts`) and passes everything else to Google.
- `src/app/Friends/`: `FriendGraph` (`send()`, `accept()`, `decline()`, `cancel()`, `remove()`, `friends()`,
  `requests()`, `incomingCount()`). `friend_requests` holds pending requests only: accept, decline and cancel delete
  the row; accept, and a send to a player who has a request pending to the sender (it accepts that request), create
  the `friendships` row and delete every request between the two in either direction. Changes that depend on what
  the pair already has lock both `users` rows first, in id order. The database refuses a second friendship row for a
  pair in either direction (unique `user_one_id, user_two_id` plus `CHECK (user_one_id < user_two_id)`), a request to
  yourself (`CHECK`) and a second request from the same sender to the same receiver (unique).
- `src/app/Notifications/Notifier.php`: `send(User, NotificationType, array $data = [])` (row, prune to the player's
  newest 50, `NotificationCreated`, one transaction) and `update(Notification, array $data)` (merges `data`, keeps
  `read_at`, `NotificationUpdated`), and `markAllRead(User)` (every unread row of the player, no broadcast; called by
  `POST /api/notifications/read`). `NotificationType` (`src/app/Enums/`): `text($data, $names)` renders the text
  when the payload is built (never stored), `userIds($data)` names the users whose names it needs (loaded in one
  query, so a rename shows); `data` holds scalars only; the client shows `text` as plain text. A new type: a case, its
  `text()` and `userIds()`, a Unit test of the text; the bell needs no change. `Notification::payload()` and
  `payloads()` give `id`, `type`, `text`, `data`, `created_at`, `read_at`.
- `src/app/Events/Realtime/`: `UserEvent` (abstract: `ShouldBroadcast`, `ShouldDispatchAfterCommit`, private channel
  `users.{userId}`, abstract `broadcastWith()`), `NotificationCreated` (`notification.created`) and
  `NotificationUpdated` (`notification.updated`), `SessionsEnded` (`session.ended`, empty payload; sent by
  `AccountController` through `defer()` after "log out other devices" and a password change, so after the response; `AppShell` answers
  it with `auth.checkSession()`, an authenticated `GET /api/me/stats` whose 401 the interceptor in `app.ts` turns
  into the login page, so a device whose session ended leaves the channel at once while the one that made the
  change stays). `src/routes/channels.php` authorises `users.{id}` for that user
  only; `POST /broadcasting/auth` is Laravel's, so `routes/web.php`'s catch-all excludes `broadcasting/`.
  `src/config/reverb.php` allows only the `APP_URL` host as origin (none when `APP_URL` has no host). `phpunit.xml` pins `BROADCAST_CONNECTION=null` and
  `QUEUE_CONNECTION=sync`: Pest needs no websocket server. Delayed jobs run 1 to 2 s after they are due (whole-second
  `available_at`, `--sleep=1`); check one with `Artisan::queue(...)->delay(...)`, not a tinker closure.
- `src/app/Http/`: `Controllers/Api/` (auth, `AccountController`, games, one controller per game, `ReportController` for
  "Report a problem", leaderboard, my games, my stats, `SingleGameController`, `FriendController`,
  `FriendRequestController`, `NotificationController`, `RealtimePingController`), `Requests/Game/`, `Requests/Account/`
  (`AccountRules` holds the name, email and password rules that `RegisterRequest` shares; the name "Deleted player" is
  refused in any letter case, 422 on `name`, and an email `deleted-<digits>@e2e.test` in any letter case, 422 on
  `email`), `Requests/Friends/`, `Resources/GameResource` (the whole game as the player may see it; `mode` `match` or
  `single`, `max` the sum of the rounds present), `Resources/PlayerResource` (another player: `id` and `name` only;
  every other player in a friends answer goes through it, never `UserResource`, which carries `email`),
  `Resources/FriendRequestResource`, `Policies/PlayPolicy`. The account endpoints (auth, answer `{user}` with `id`,
  `name`, `email`, `has_password`): `PUT /api/account/name` (10 a minute), `PUT /api/account/email` and
  `PUT /api/account/password` (current password required), `DELETE /api/account` (current password, 204, soft
  delete; the three share 5 tries a minute; an account without a password (Google only) sends no current password and
  needs a Google confirmation of the last 300 s instead, else 422 on `current_password` "Confirm with Google first.";
  a confirmation never replaces an existing password), `POST /api/account/logout-other-devices` (5 a minute),
  `GET /api/account/google` (`{"linked": bool}`) and `POST /api/account/google-link` (`LinkGoogleRequest`, 404 when
  Google sign-in is off; the current password, a wrong or missing one 422 on `current_password`; 422 on `google`
  "This account is already linked to Google."; 204 marks `GoogleLink`, then the SPA goes to `/auth/google/redirect`;
  shares the 5 tries a minute of the three password-gated actions). A password change and "log out other devices"
  delete the player's other `sessions` rows and rotate `remember_token`. `GET /api/leaderboard` rows carry `is_me` (true on the
  caller's rows); `GET /api/me/stats` (auth) returns `played`, `best`, `average` of the caller's finished matches
  (`best`/`average` null when none). `/api/leaderboard`, `/api/me/games` and `/api/me/stats` count matches only.
- Notifications (auth): `GET /api/notifications` returns `{data: [the newest 50, newest first], unread}`,
  `POST /api/notifications/read` marks all the caller's read and returns the same shape, `POST /api/realtime/ping`
  sends the caller a `Test` notification (202, 10 a minute).
- Single plays (`SingleGameController`, `{key}` a round's API key, unknown key 404): `POST /api/single-games`
  (`{"game": key}`, 201 with the game, unknown key 422), `GET /api/single-games/{key}` (`game`, `max`, `played`,
  `best`, `average`, `in_progress`, `history`: the newest 20 finished single plays),
  `GET /api/single-games/{key}/current` (404 "No game in progress."), `GET /api/single-games/{key}/leaderboard`
  (top 20, the row keys of `/api/leaderboard`). Playing, finishing and reporting go through `/api/games/{game}` as in
  a match.
- Friends (auth; other players only as `{id, name}`): `GET /api/friends` (`{friends}`, by name),
  `DELETE /api/friends/{user}` (204; 404 `{"message":"Not a friend."}` for a non-friend or an unknown id),
  `GET /api/friends/requests` (`{incoming, outgoing}`, newest first), `GET /api/friends/requests/count`
  (`{incoming: n}`), `POST /api/friends/requests` (exactly one of `email` (trimmed, case-insensitive) or `user_id`;
  10 a minute per player; 201 `{request}` pending outgoing, or 200 `{request}` with status `accepted` and direction
  `incoming` when it accepted the other player's pending request; 422 under `player`: "No player matches that email
  or id.", "You cannot add yourself.", "You are already friends.", "A request is already pending."),
  `POST /api/friends/requests/{id}/accept` and `/decline` (receiver only, 200 `{request}` with status `accepted` or
  `declined`), `DELETE /api/friends/requests/{id}` (sender only, 204). A request item is `{id, status, direction,
  created_at, user}`. A request that is not the caller's, unknown or already handled answers 404
  `{"message":"Request not found."}`, the same body each time.
- `src/app/Puzzles/`: one schema per game, `PuzzleValidator` (runs on `Puzzle` saving), `PuzzleLockedException`.
- `src/app/Support/`: `TextNormalizer` (norm, lexiconWord) and `AnswerMatcher` (lev, near, isName, hasKeys). Their
  expected values in `src/tests/Fixtures/matching.json` come from running the original JavaScript in Node.
- `src/database/content/`: the content pack (seven JSON files, `README.md`, `drafts/` that `content:sync` never reads).
- `src/database/catalogue/`: the Wikidata catalogue snapshot (`nations`, `stadiums`, `clubs`, `people` `.jsonl`,
  `README.md`).
- `src/database/seeders/`: `ContentPackSeeder`, then `CatalogueSeeder`, then `ScopeSeeder` (run by `db:seed`: the
  `content:sync` and `catalogue:sync` syncs, then `ScopeResolver::resolve()`), `PrototypeContentSeeder`
  (from `data/prototype.json`; only the Pest fixture behind `seedContent()`), `PlaytestUserSeeder` (a local test
  account for browser checks; not run by `db:seed`).
- `src/tests/`: `TestCase` fakes every HTTP request (`Http::preventStrayRequests()`) and `Sleep`, and points
  `content.catalogue_path` at `tests/Fixtures/catalogue/empty`: no test reaches Wikidata or waits. Fetch tests serve
  the recorded answers in `tests/Fixtures/catalogue/wikidata/`.
- `deploy/`: `server-deploy.sh` (the deploy, run on the server by the runners and by `deploy.sh`; `--dry-run` prints
  the state), `deploy.sh` (manual deploy over SSH), `runner-setup.sh` (registers a self-hosted runner as a systemd
  service), `server-setup.sh`, `traefik-setup.sh` with `traefik/`, `staging-tailscale.sh` (once per server),
  `tests/` (`run.sh`, `compose.yml`, `deploy-test.dockerfile`, bats files, `helpers.bash`), `env-keys.sh` (adds the
  missing `BROADCAST_CONNECTION` and `REVERB_*` keys to an env file, generates the Reverb app id, key and secret once,
  rewrites `BROADCAST_CONNECTION=log` to `reverb`, prints no value; `init.sh` runs it on `src/.env`). The deploy
  writes `docker/labels/traefik.reverb.labels` (only `/app/` goes to `reverb`), sets the `REVERB_*` connection keys,
  restarts `php nginx reverb queue`, waits for `reverb` and `queue` to be healthy and checks a websocket handshake
  (101) through Traefik. How to deploy and set up a runner: README "Deploy", "Realtime".
- Compose services `reverb` (`reverb:start`, port 8080 in the network, `/app/` routed by its own Traefik router) and
  `queue` (`queue:work --sleep=1 --tries=3 --max-time=3600 --force`; `--force` keeps it running in maintenance mode). Issue stacks (`.claude/skills/_shared/issue-stack.sh`)
  start both too, with Reverb on `127.0.0.1:<port>+30000`.
- `.github/workflows/`: `deploy-on-staging.yml` (push to `main`, `[self-hosted, staging]`) and
  `deploy-on-production.yml` (`release: published`, `[self-hosted, production]`); `.github/actionlint.yaml` names
  the runner labels.
- `src/resources/views/app.blade.php`: the page shell (`viewport-fit=cover`, `theme-color`, the manifest
  `src/public/manifest.webmanifest` with `src/public/icons/`), the `reverb-key` meta (the public app key; none
  without it) and `reverb-port` meta (from `REVERB_CLIENT_PORT`, when set; the secret is never rendered) and the
  `dev-kit` meta, written only when `app()->isLocal()`. `src/resources/views/errors/503.blade.php`: the maintenance page ("The quiz is in development
  and coming soon."), standalone HTML without `@vite`, a form or session helpers; it inlines `tokens.css` and loads
  the two fonts from `src/public/fonts/`. It renders every HTML 503; `/api/*` gets 503 JSON.
- `src/public/fonts/`: byte copies of `barlow-latin-400-normal.woff2` and `barlow-condensed-latin-800-italic.woff2`
  from `@fontsource` for the 503 page only; outside the Vite build, so not in the font budget.
- `deploy/maintenance.sh`: maintenance mode on, off or status per environment (`artisan down --secret`, the secret
  in the git-ignored `docker/env/maintenance.env` on the machine that runs the app; README "Maintenance mode").

### Frontend (`src/resources/js`)

- `app.ts`, `App.vue` (route view, the async ConfirmDialog and Toast host), `router.ts`, `api.ts`, `types.ts`,
  `env.d.ts`, `google.ts` (`googleEnabled` from the `google-enabled` meta, `GOOGLE_REDIRECT`, the `/login?error=`
  texts (Login drops the code from the URL once read; an unknown `google_` code shows "Google sign-in failed. Try
  again.", any other code nothing),
  the `/account?google=` toasts (confirm: "Confirmed with Google.", "Google confirmation was cancelled.", "Google
  confirmation failed. Try again.", "That Google account is not linked to this account.", info "Your account uses its
  password; no Google confirmation is needed."; link: "Google is linked.
  You can now log in with Google.", "That Google account is already linked to another account.", "Linking Google was
  cancelled.", "Linking Google failed. Try again.", "Linking Google took too long. Try again.", "This account is
  already linked to Google."),
  `saveEmailDraft`/`takeEmailDraft` (the email a Google-only player typed before "Confirm with Google" in the Email
  form, in sessionStorage `footy-email-draft`; Account takes it on every mount, puts it back in the field only after
  `?google=confirmed`, and drops it after a saved email and on a `pageshow` with `persisted` (Back from Google
  restoring the page from the back-forward cache); passwords are never stored), and
  `googleLinked`/`startGoogleLink` for the Account page's Google section (shown
  only with Google sign-in on: "Linked to Google.", or the current password and "Link Google"; after the 204 the page
  empties the password field, keeps the button busy and leaves for `GOOGLE_REDIRECT`; a `pageshow` with `persisted`
  makes the button ready again); imported only by
  Login, Register and Account, so it builds into its own
  lazy chunk).
- Routes: `/` Home, `/play` the match, `/games` (Games), `/games/:key` (a game's page), `/games/:key/leaderboard`,
  `/games/:key/play` (the single play; meta `match` like `/play`), `/leaderboard`, `/history` (My games), `/account`,
  `/friends` inside `layouts/AppShell.vue`; a `:key` without a board goes to `/games` (a global `beforeEach`); `/login`,
  `/register`, `/privacy` and `/terms` outside it (the last two with meta `open`: guests and players both see them,
  no redirect; outside the shell because it starts realtime and loads the friends count, which a guest cannot);
  `/dev/kit` only where the `dev-kit` meta exists (local), elsewhere the catch-all goes to `/`.
- `pages/`: `Home`, `Play` (the match on `/play`, the single play on `/games/:key/play`), `Games`, `GameDetail`,
  `Login`, `Register`, `Privacy` and `Terms` (the public legal pages, each a `LegalPage` with sections; "Last updated"
  is set in the page and changes with every change of the text), `Leaderboard` (optional `game` prop: that game's single-play board), `History`, `Account`
  (the Profile card shows the Player id, `data-testid="account-id"`), `Friends` (sub tabs Friends and Requests;
  Requests has Incoming with Accept and Decline, Outgoing with Cancel and the "Email or player id" form: digits only
  are sent as `user_id`, anything else as `email`), `DevKit` (every `ui/` and `kit/` part in every state, sections in `pages/devkit/`).
- `layouts/`: `AppShell` (a top bar with the notifications bell (not on the match); one `<nav aria-label="Main">`
  with Home, Games, Leaderboard, My games, Account and Friends: bottom bar below 1024 px, hidden on `/play` and
  `/games/:key/play`; left rail from 1024 px, also there; Account is a nav link to `/account`, not a sheet; the
  Friends link carries the incoming request badge, `friends-badge`, with the accessible name "Friends, N pending
  requests", read by `friends.loadCount()` when AppShell mounts and set by `pages/Friends` from the Incoming list it
  loads; one watch on `auth.user?.id` starts and stops realtime and the notifications store, so it also stops them on
  unmount),
  `MatchShell` (HUD: ScoreBug, RoundRail (the rounds the play has and Full
  Time), Home, Rules below 1024 px, New game, Report (`ReportProblem` in a Sheet, not on Full Time), Notifications
  (`NotificationsBell.hud-bell`, grid area `bell`; the button labels are hidden below 640 px, the ScoreBug is compact
  below 480 px, the bell is 44 px in the narrow-short layout); stage; dock; from
  1024 px the round list and the side panel with the rule, `#side-tried` and the top five of the leaderboard from the
  `leaderboard` prop (default `/leaderboard`); sound and haptics through `useGameFx`).
- `components/`: `LegalPage` (brand link, h1, "Last updated" line, sections in the slot, `LegalLinks` at the foot) and
  `LegalLinks` (`<nav aria-label="Legal">`, Privacy policy and Terms of service, 48 px links; below the form on Log in
  and Register, last card "Privacy and terms" on Account). `/privacy` must match what the code stores and what
  `AccountDeleter::delete()` removes; the contact address is `mailto:aleks.bekjarovski@gmail.com`.
- `ui/` (no store access, CSS animation only, never imports `fx/motion.ts`): `BaseButton`, `Sheet` (bottom sheet
  below 768 px, centred dialog from 768 px, `role="dialog"`), `Toast` (renders the `composables/toasts` queue),
  `Skeleton`, `Icon` (wraps `lucide-vue-next`; `LayoutGrid` is Games, `Users` is Friends, `Bell` is Notifications), `NumberRoll`, `ProgressRing`, `Chip`.
- `kit/` (props in, events out, no store access): `ScoreBug`, `RoundRail`, `StatusLine`, `RoundResult`, `RoundIntro`,
  `PointsFly`, `GameStage`, `ActionDock`, `AnswerSheet`, `Tile`, `TimerRing`, `BellButton` (48 px, unread badge, `9+`
  above nine), `NotificationList`; `report.ts` (`useReportSubject()`: the
  board on screen sets what "Report a problem" files: round, target, the form's wording, choices).
- `components/games/registry.ts`: keyed by the API's round key (`title`, `description` from `GAMES` in
  `stores/game.ts`, `kit` token, `glyph`, `load()` of the board); `roundOrder`, `nextRound`, `nextLabel` ("Next: …",
  "See your result"). One folder per game with its board and own SVG `Glyph.vue`: `longest-word/`
  (`LongestWordBoard`, `Rack`, `WordSlots`), `connections/`, `quickfire/`, `step-by-step/`, `associations/`. Each board
  is its own async chunk; Play prefetches the next round's board when idle. `full-time/FullTime.vue` is the Full Time
  tab. `components/ConfirmDialog.vue` is the confirm on `ui/Sheet`.
- `fx/`: `motion.ts` (the only importer of motion-v; reduced-motion preference, presets), `viewTransition.ts`
  (`withViewTransition`, `installRouterViewTransitions`; in the entry, reads `matchMedia` itself), `sound.ts` (Web
  Audio synthesis, AudioContext created on the first play after Sound is on), `haptics.ts` (`navigator.vibrate` where
  it exists), `confetti.ts` (`burst()`, imports canvas-confetti on first call), `useGameFx.ts` (sound and haptics on
  game events).
- `stores/`: `game` (the game, `scope` (`{ mode: 'match' }` or `{ mode: 'single', key }`), `open(scope)` (switches
  the play shown), `tab` as round key or `'end'`, `go(key)`, `pending`, `act(path, data, pendingKey?)`, `GAMES`),
  `gameEvents` (`points`, `roundCompleted`, `gameFinished`, emitted by `set()` only when old and new game have the
  same id), `settings` (`footy-sound`, off by default), `auth`, `confirm`, `friends` (`incoming`: the badge count,
  null until read or when the read failed; `loadCount()`, `set(n)`, `lower()`, and the friends API calls; imported only from
  lazy chunks, never from the entry, `api.ts` or `stores/auth.ts`), `notifications` (`items`, `open`,
  `highlight`, `unread`, `start`, `stop`, `openList`, `closeList`: loads each time the player's private channel is joined (first join and every re-join; without a
  `reverb-key` once at start; a join that takes over 5 s loads anyway), follows `notification.created` and `notification.updated`; opening the list marks all read).
  `composables/`: `toasts`, `ticker`.
- `realtime/`: `index.ts` (`liveState` (`connected`, `connecting`, `offline`), `startRealtime(userId)`,
  `stopRealtime()`, `onUserEvent(event, cb)` and `onUserSubscribed(cb)` (called at every join of the channel; both queue subscriptions made
  before the client has loaded), `realtimeConfigured()`, `userChannel`,
  `socketId`; host, TLS and port come at runtime from the page and the `reverb-key` and `reverb-port` metas, no
  `VITE_` key; without a key it stays offline) and `client.ts`. laravel-echo and pusher-js only through
  `realtime/client.ts`, which only `realtime/index.ts` imports, dynamically. `components/NotificationsBell.vue` is the
  bell with its list in a `ui/Sheet`. `pages/Account.vue` has a "Live connection" row (`data-testid="live-state"`)
  and a "Test" button that calls `POST /api/realtime/ping`.
- Board-to-dock contract: a board renders only the board inside GameStage (`stage`, `board`). Status line, round
  result, main action, answer input and tried guesses go to the dock with `<Teleport to="#dock-status|#dock-action|
  #dock-input|#dock-tried" defer>` (targets in `kit/ActionDock`); tried guesses go to `#side-tried` (side panel) from
  1024 px instead, rendered once. MatchShell starts PointsFly from the last pointerdown in the stage or dock; boards
  pass a `pendingKey` to `act()` so the tapped tile shows `aria-busy` until the response.
- CSS: `src/resources/css/tokens.css` (prefixed tokens `--c-*`, `--kit-*`, `--fs-*`, `--r-*`, `--dur-*`, `--ease-*`,
  `--font-*`; `color-scheme: dark`) and `base.css` (`@layer reset, tokens, base, kit, game`; fonts, reset, ground,
  floodlit background, focus ring, `.fx-*` motion helpers, `.sr-only`, `.t-display`, `.t-number`). Components use
  `<style scoped>` with an `@layer kit { … }` (ui/, kit/, layouts, pages) or `@layer game { … }` (boards, Full
  Time) block in plain CSS. Rules: colours, sizes, radii and durations from the tokens only; animate `transform`
  and `opacity` only; no `backdrop-filter`; touch targets at least 48 px (layout.spec.ts fails under 44); real
  `<button>`/`<input>`; no hover-only control. Under `prefers-reduced-motion: reduce` flips and flights become 120 ms fades (`--dur-fade`),
  shake, confetti and the round intro are off.
- Budgets (`e2e/budget.spec.ts`): entry JS with its static imports at most 70 kB gzip, all CSS at most 20 kB gzip,
  fonts woff2 only (8 files: Barlow Condensed 800 and 900 italic, Barlow 400 and 600, latin and latin-ext, declared
  in `base.css`). motion-v, canvas-confetti, `@vueuse/core` and laravel-echo with pusher-js (the `echo` group, not
  `realtime`: rolldown already names the chunk of `realtime/index.ts` that) are chunk groups in `src/vite.config.ts`
  and load only from lazy chunks: never import `fx/motion.ts` from the entry (`app.ts`, `App.vue`, `router.ts`,
  `AppShell`, `ui/`, auth pages), canvas-confetti only through `fx/confetti.ts` from Full Time; the entry closure
  holds no notifications store, bell or realtime code, and `/login` loads no echo chunk and opens no websocket. The CSS budget was 12 kB until #25
  (single-game mode): main measured 11 990 B gzip -9 (`style-D_RNfXwg.css`), the branch with the Games and game
  pages 12 599 B; owner decision 2026-11-29: 13 kB. #37 (realtime and the bell): CSS measured 12 920 B, so the
  limit stays 13 kB; entry measured 68 490 B only with `features.optionsAPI: false` on the vue plugin in
  `src/vite.config.ts` (it was 70 168 B without; about 1.7 kB gzip saved; every component is `<script setup>`, so
  no Options API: a new component must not use one). #47 (/privacy and /terms): CSS on main 6ab77b1 measured 13 242 B
  (`style-Cu94MDPD.css`, already over the 13 kB limit), on the branch 13 398 B (`style-PETW3FPf.css`); owner
  decision 2026-11-30: the limit is 20 kB, so the next CSS additions do not need a new raise. The entry closure
  measured 68 642 B (limit 70 000 B, unchanged: the legal pages are lazy chunks).

### Browser tests (`src/e2e`)

- `support.ts`: accounts on `@e2e.test`, answers read from the pack files in `src/database/content/`,
  `register`/`kickOff`/`login`/`logout`, Google without Google (`stubGoogle`: the app's redirect fetched with
  `route.fetch({ maxRedirects: 0 })`, a stub consent page on `accounts.google.com` whose "Continue" sends
  `code=e2e:<base64url profile>` to the real callback; a hand-built `GoogleProfile` needs a `sub` that starts with
  `e2e-` (`GOOGLE_SUB_PREFIX`; `newGoogleProfile` makes one), else the server sends the code to Google; `googleSignIn`,
  `withoutGoogle`: page documents with `google-enabled` 0), a fixture that fails a test on console errors, unexpected API errors or
  "Something went wrong" (`test.use({ allowProblems })` for stubbed errors). `fixtures/*.json` are API responses
  for stubbed pages. `fakeRealtime(page)` replaces the page's websocket with a fake Pusher server (`push`, `drop`,
  `opened`); `stubApi` calls it and answers the two notification calls with an empty list
  (`fixtures/notifications-empty.json`), so a stubbed page shows Connected and no badge and reaches no Reverb.
  `ping(page)` is the Test call.
- Specs: `auth`, `account`, `legal` (`/privacy` and `/terms` for guests and players, the links on Log in, Register and
  Account, the privacy and terms texts), `game` (the original scenarios), `content` (the pack's texts on every round), `report` (Report a
  problem), `home`, `pages`, `shell`, `match`, `full-time`, `game-events`,
  `status-bridge` (status line and result plate in the dock), one per board (`longest-word`, `connections`,
  `quickfire`, `step-by-step`, `associations`), `single-game` (each game on its own from the Games tab to Full Time,
  match and single plays side by side, Home counting matches only), `friends` (send by email and by id, the errors,
  accept, decline, cancel, remove with confirm, the badge at 0 and at N, set on opening `/friends`, nothing live), `games-pages` (`/games`, `/games/:key`,
  `/games/:key/leaderboard`, an unknown key, the Games nav entry; stubbed), `notifications` (the bell: stubbed and on
  the real stack), `realtime` (the real websocket: connect, live Test, reconnect, logout, guests, origins), `fx`
  (sound, haptics), `manifest`,
  `devkit*`, `layout` (viewports, no overflow, no scroll during play, targets), `visual` (`@visual` screenshots,
  baselines in `visual.spec.ts-snapshots/`), `budget`, `motion`, `maintenance` (503 page and bypass flow; writes and
  removes `src/storage/framework/down` itself and stops when one already exists). `tools/icons.ts` renders the icons
  (not a test).
- Projects (`src/playwright.config.ts`): `chromium` (Desktop Chrome, reduced motion; everything but `motion.spec.ts`),
  `mobile` (Pixel 7, reduced motion; without `motion`, `layout`, `budget`, `maintenance` and `@visual`), `motion`
  (Pixel 7, motion on, `motion.spec.ts` only), `tools` (only with `E2E_TOOLS=1`).
- `e2e.sh` builds the frontend, runs Playwright in the `e2e` compose service (every project above except `tools`) and
  then `artisan e2e:prune` hard deletes the test accounts, including the ones soft deleted during the run. Local
  maintenance mode must be off before it runs.

## Decisions that differ from the original

- Content lives in MySQL and every game picks one set or puzzle per game at random (the original always used the
  first); Quickfire asks its 10 questions in random order.
- Opening Full Time finishes the game; with rounds still open the player confirms first. A finished game is read only.
- Longest Word: a submit is accepted up to 3 s after the clock runs out (network latency); later, the round ends with
  no word the next time the game is read.
- The name in the score bar is the account name, not an input.
- `/` is Home and the match is `/play`. Home's resume button is "Continue match" ("Kick off" without a game).
- Dark only; there is no light theme.
- The rule text shows in the round intro, the Rules sheet (below 1024 px) and the match side panel (from 1024 px),
  never above the board.
- The round intro, the Full Time sequence, confetti, sound and haptics are new and add no rule. Confetti plays right
  after a game finishes when its total is above 0 and equal to or above the previous best (any total above 0 when
  there is no previous game), not under reduced motion: for a match the best from `/api/me/stats`, for a single play
  that game's single best from `GET /api/single-games/{key}`. Sound is off by default.
- Log out and the Sound switch are on the Account page (`/account`).
- "Report a problem" is a HUD button on every round (not on Full Time) that opens the form in a Sheet; the thanks
  show as a toast and the button stays (the original replaced the link with the thanks).
- Longest Word: the status sentence says "Tap a letter in your word to take it back." instead of "Tap a lit letter to
  take it back." (a used rack letter stays as an empty, disabled socket). Lock in is the submit button of the
  "Your word" AnswerSheet in the dock.
- `/api/me/stats` counts every finished match.
- Single plays (new): a play of one game alone from the Games tab, with the same board, rules, texts and scoring as
  that round in a match. It keeps the Full Time tab with one bar. It counts only in that game's best, history and
  leaderboard, never in the match leaderboard, My games, `/api/me/stats` or Home.
- Longest Word: a locked-in word outside the list keeps the play (match or single) open so "count it" works; the play
  then finishes when Full Time opens.
- Friends (new): players send friend requests by email or player id and accept, decline, cancel and remove; the
  original has no friends. An answered request is deleted, not kept with a status: `friend_requests` holds pending
  requests only, and the answers still carry `status` (`accepted`, `declined`). Accept or decline on a request that
  is no longer pending answers 404, the same as an unknown id or another player's request. The nav badge count is
  read from `GET /api/friends/requests/count` once per app load (when AppShell mounts: app load, refresh, after
  login); opening the Friends page (and its Try again) sets it from the Incoming list it loads; after that only the
  player's own accept, decline (a 404 on either too) or accepting send lowers it by one, never below 0. Nothing is
  live: a request that arrives while the player is on `/friends` shows after a reload.
- The notifications bell, the Live connection row on Account and the realtime connection are new and add no rule.

## Frontend spikes (#13)

Measured on the issue branch with motion-v 2.13.0, Vite 8.4.0 (rolldown 1.3.4), gzip -9 in the `npm` container. Test
import: `<LazyMotion :features="domAnimation"><m.div :animate="{ opacity: 1 }" /></LazyMotion>` in the lazy
`pages/Leaderboard.vue`, removed again.

- motion-v weight:
  - Without motion-v: entry `app-Cmh85zWH.js` 60 420 B, `Leaderboard-CQlZbjLf.js` 911 B.
  - No chunk groups: motion-v is inlined into the lazy page, `Leaderboard-U-yBwGQN.js` 32 150 B (+31 239 B). Entry
    `app-Bbcb1gzd.js` 60 482 B; motion-v is not in the entry closure.
  - The planned group as is,
    `{ name: 'motion', test: /node_modules[\\/](motion-v|framer-motion|motion-dom|motion-utils|hey-listen)[\\/]/ }`:
    `motion-C2ZNGgnW.js` 54 270 B and it is in the entry closure (entry `app-Bzh6L-Zi.js` 38 062 B imports
    it; closure 92 332 B). `includeDependenciesRecursively` defaults to `true` (rolldown typings), so the group also
    takes `@vue/runtime-core`, `@vue/reactivity` and `@vue/shared` (seen in the sourcemaps).
  - The same group with `codeSplitting.includeDependenciesRecursively: false`: `motion-YSzUHvRl.js` 31 307 B
    (motion-v, framer-motion, motion-dom, motion-utils, hey-listen only), not in the entry closure; entry
    `app-Cs51EC8o.js` 60 502 B. This is the config in `src/vite.config.ts`, plus a `confetti` and a `vueuse` group
    (without the latter `@vueuse/core` lands in the first lazy chunk that uses it and `motion-*.js` imports back from
    it). A motion-v component from the lazy chunk runs on the entry's Vue with it (`/dev/kit`,
    `pages/devkit/GlyphDemos.vue`). `output.strictExecutionOrder`, which the rolldown typings recommend with it, stays
    off: it adds about 2.4 kB gzip to the entry and 3.2 kB to the motion chunk.
  - `:features="() => import('motion-v').then((x) => x.domAnimation)"` (with that config) gives no separate features
    chunk: `motion-Cz0MTgYB.js` 31 320 B. `domAnimation` comes from the same `motion-v` module.
  - Vite's own build report shows other gzip numbers than gzip -9 (baseline entry: 61.32 kB in the report, 60 420 B
    with gzip -9).
- View transitions:
  - vue-router 5.5.3: `RouterLink` and `useLink` take `viewTransition?: boolean` (`dist/index-IHOZ_27k.d.ts:1960`,
    `:2052`). Only the link's `navigate(e)` uses it (`dist/RouterLink-TyasWdjU.js:356-360`): it calls `router.push`
    (or `replace`) and, when `"startViewTransition" in document`, `document.startViewTransition(() => p)` with the
    push promise. That covers link clicks and `navigate` from `<RouterLink custom v-slot>`. `router.push` itself
    has no view transition (`dist/vue-router.js`: no `startViewTransition`) and the link does not check reduced
    motion. The app therefore uses `installRouterViewTransitions(router)` for every navigation and
    `withViewTransition` for round changes (`fx/viewTransition.ts`), and never sets RouterLink's `viewTransition`
    (that would run two transitions).
  - Playwright 1.65.1 Chromium 159.0.8154.6 (`chromium` and `mobile` projects): `typeof document.startViewTransition`
    is `'function'`; a transition ran its update and `finished` resolved. With `reducedMotion: 'reduce'` the API is
    still there, so the wrapper checks reduced motion itself.
- CSS ships as one file (`build.cssCodeSplit: false`): split per chunk it was 27 files, about 23 kB gzip in all
  against 13 kB as one body. Two build plugins in `src/vite.config.ts` go with it: `footy:css-on-entry` puts the
  file on the entry chunk so Laravel's `@vite` links it, and `footy:dev-kit-css-in-chunk` keeps the dev kit's styles
  in its lazy chunk. `componentIdGenerator` gives scoped styles short ids (about 350 B gzip).
- lucide-vue-next stays at 1.0.0 (owner decision), although npm marks it deprecated ("Package deprecated. Please use
  @lucide/vue instead.", `npm view lucide-vue-next@1.0.0 deprecated`).
- Real devices: open: owner to check the dock above the keyboard and the frame rate on a real iPhone and a real
  Android phone.
