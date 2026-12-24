# Footy Knowledge

Single-player football quiz: Laravel 13 (PHP 8.5) API + Vue 3 SPA (inside Laravel, `src/resources/js`), MySQL 9.5,
Docker, served by the shared Traefik at https://local-footy-knowledge.com. Setup and aliases: `README.md`.

## Rules

- `docs/reference/artifact.html` (the original single-file quiz) is the source of truth for rules, texts and scoring,
  not for look and CSS (those follow the issue that changes them). A difference from it in rules, texts or scoring is a
  bug unless written down as a decision here.
- Answers never reach the browser before they are revealed: `Puzzle::$solution` and `Round::$secret` are hidden from
  serialisation (tested). `Puzzle::$difficulty`, `Puzzle::$tags` (#87) and `Puzzle::$category` are hidden too, and so
  are a puzzle's context and `entityLinks` (#88). Keep it that way for every new field and endpoint. Exceptions, both
  local only (404 unless `app()->isLocal()`): `GET /api/dev/connections` gives the browser tests the pairs of the
  caller's plays, and `GET /api/dev/steps` (#128) the pack key and the first clue of the Step by Step puzzle of the
  caller's plays.
- Versus payloads (the `versus.invite` and `versus.duel` events, the `versus` key of `GameResource`, every
  `/api/versus/*` answer) come only from `App\Versus\DuelState` and `App\Versus\InviteState`: hand-built from ids,
  names, `plays.total_score`, `play_rounds.score`, finish times and deadlines, never a model, `play_rounds.state`, a
  guess, `rounds.payload` or `rounds.secret` (`tests/Feature/Versus/SecrecyTest.php`). A notification's player names
  are rendered at read time from `NotificationType::userIds()`, never stored.
- Notifications are written only through `App\Notifications\Notifier` (never `$user->notify()`, a Laravel
  `Notification` class or `Notification::create`), and rows are deleted only by its prune, `forget()`, `delete()` and
  `deleteAll()`. Exempt: `App\Accounts\AccountDeleter` deletes a deleted player's rows. What leaves the server is
  `Notification::payload()`. Every broadcast event extends
  `App\Events\Realtime\UserEvent` and builds its payload only in `broadcastWith()`, never from a model or public
  properties.
- Catalogue writes go through `App\Catalogue\EntityWriter`; `puzzle_entities` is derived, never written by hand: only
  `Puzzle::syncEntities()` and `App\Puzzles\PuzzleTags::sync()` (the `tag` rows, from `puzzles.tags`) write it.
  Exempt: migrations that backfill or reshape existing rows; they use the query builder (e.g.
  `src/database/migrations/2026_11_29_100000_add_years_to_spells_table.php` backfills `spells` with `DB::table()`).
  `scope_entities` and `puzzle_scopes` are derived by `App\Scopes\ScopeResolver`, never written by hand.
  `lexicon_words` rows of source `entity` are derived by `App\Lexicon\EntityLexicon`, never written by hand.
- Content changes go only through the pack in `src/database/content/` (format, sources, reviewer checklist: its
  `README.md`) and a reviewed PR. No hand edits of puzzles or words in the database, no content edits in
  `prototype.json`: `PrototypeContentSeeder` is only the Pest fixture behind `seedContent()`. Exception (#86): the
  generated Connections puzzles (`source` `generated`) are written only by
  `App\Content\Generation\ConnectionsGenerator` from the catalogue tables (`ConnectionsGeneratorSeeder` in `db:seed`,
  `content:generate-connections`), never by hand.
  `src/database/content/step-by-step-generated.json` is written only by `content:generate-step-by-step`, never by
  hand, reviewed as a git diff in a PR and synced by `db:seed`, not by `content:sync`. Two exceptions to the pack's
  rules, for those generated puzzles only: a clue needs exactly one source, built from the catalogue's source references (no
  second source, no tier 1 or 2), and an answer or tag may name any entity of `entities.json` or of the catalogue
  snapshot.
  Exception for hand-written Quickfire items (owner decision 2026-12-06): an item whose `sources` are all English
  Wikipedia revision permalinks (`https://en.wikipedia.org/w/index.php?title=…&oldid=<digits>`) is valid with 1 or 2
  of them, with no tier 1 or 2 source and none outside the derived group (`ContentPack::isWikipediaOnly()`); a plain
  page or any other host keeps the full rule, and the PR lists such items for a later primary source.
  `quickfire-generated.json` is written only by `content:generate-quickfire` from the committed catalogue snapshot,
  never by hand, and is reviewed as a git diff. Its items come from `confirmed` facts only, take their `sources` from
  the catalogue refs of those facts and are exempt from the pack README's tier 1 or 2 and independence rules: an
  exception for generated items only (#87).
- The catalogue beyond the pack (people, clubs, stadiums, nations, national teams, competitions, editions, spells,
  club stadiums, team names, matches, goals, shootouts, squads) comes only from the committed snapshot in
  `src/database/catalogue/` (format, sources, pinned SHAs and refresh steps: its `README.md`), loaded by
  `catalogue:sync`. Three sources, all CC0 and the only ones `config/catalogue.php` allows: Wikidata, openfootball (six
  repositories) and martj42/international_results, the GitHub ones read at the commit SHAs pinned in
  `App\Content\Drafting\Datasets::SHAS`. The snapshot is regenerated only by `catalogue:fetch --source=wikidata`, then
  `--source=openfootball`, then `--source=martj42` on a developer machine (`--source=wikidata --sitelinks-only`
  rewrites only `sitelinks.jsonl`), reviewed as a git diff and committed;
  servers never call a source. Every name a GitHub source writes resolves to a Wikidata QID or goes on `review.jsonl`;
  `identity-overrides.jsonl` is hand-reviewed, each row with a URL as evidence. Never imported: football-data.co.uk,
  StatsBomb/hudl, FBref, Transfermarkt (Wikidata P2446 link-out only), worldfootball.net, RSSSF (licence or terms).
  Wikipedia, OpenLigaDB, the Fjelstul World Cup DB and engsoccerdata only verify or give override evidence
  (`docs/research/data-sources.md`). Pack entities own their name and aliases; the snapshot fills their child columns,
  `entities.sitelinks`, spells and club stadiums.
- Tests run on MySQL only (`phpunit.xml` pins it): SQLite doesn't enforce the composite foreign keys the same way.
- Test first: every API or server change starts with a failing Pest test, then the code. A player-facing change has no
  browser test: it is verified by the browser walk. A change is done when its new and affected Pest tests and the
  static checks for the files it changed pass, and, when it is player-facing, the flow was walked in the browser.
- Playwright is not part of issue work: the issue skill's `work` and `qa` actions and their agents
  write no browser spec and no screenshot baseline and run no Playwright spec (owner decision 2026-12-05, #103).
  `src/e2e` holds only the smoke set (`smoke.spec.ts`), the bundle budget checks (`budget.spec.ts`) and the build tools
  (`tools/`). The smoke set and the budget checks run only in the production gate (`gate.sh`); the tools are not
  part of it and are run by hand.
- A player-facing acceptance criterion is verified by the browser walk (`browser-walk.md`), also when an older issue or
  plan asks for a Playwright spec. A missing browser spec is never a finding. The walk is done with the Chrome extension
  (`claude-in-chrome` tools) or, where its tools are absent or don't connect, with the headless Playwright fallback
  (the stack script's `walk`, `reference/walk.md` of the shared issue skill).
- Test selection is the written mapping of 'Targeted runs' and nothing else: Pest test files and static checks. Never
  add a test file, a check or a run beyond it, not to be safe and not because it is cheap. The mapping is "Verification
  mapping" in `plugins/issue/skills/issue/projects/footy/project.md` of the shared issue skill.
- No test or static check runs twice on unchanged code in one run. A coder runs only the tests it wrote or changed. The
  verification runs the affected set once. After a fix, only the commands whose input changed run again: a Pest file
  when it or a file the mapping maps to it changed, Pint on the PHP files changed since its pass, Larastan when a PHP
  file under `src/app/` or `src/database/` changed, vue-tsc and the build when a frontend file changed (no separate
  build when a successful `up` ran after that change).
- The production gate (`/issue footy` production step, `gate.sh` on main's head) runs Pest, Pint, Larastan, vue-tsc,
  the Vite build, the browser smoke set and the bundle budget checks; a failure releases nothing. Review runs no tests.
- Issue work is the shared skill `/issue footy <issue>` (repo `abekarovski/ai-skills`, checkout
  `~/PersonalProjects/ai-skills`, installed as the `issue` plugin of the `ai-skills`
marketplace (`scripts/setup-machine.sh`)): it runs unattended to staging and, after the gate,
  production. Failures go back to development (3 fix rounds, then a draft PR and On hold), a pass is merged and deployed
  by `ship.py`. It starts the coders on the plan's recommended answers and asks open plan questions while they run.
  Target: a simple issue is live on staging within 30 minutes, waits for the owner not counted. Issues are planned when
  work starts, not when they are created; `issue.py plan-status` says whether a plan is still current. The planner has
  30 minutes of planning time, enforced by `agent-clock.py`. Footy's rules for that skill are in
  `plugins/issue/skills/issue/projects/footy/project.md` of that repo; this file stays the authority for the project's own rules.
- Never delete Pest tests with the behaviour they cover while the frontend still calls it. Exception, owner decision
  2026-12-05 (#103): the Playwright specs were deleted with the frontend behaviour still in use; during development
  frontend behaviour is checked only by the browser walk (accepted risk).
- Never guess a checkable fact (versions, tags, commands, ports): check it at the source or with a real run.
- Everything runs in the compose services; nothing is installed on the host.
- No AI attribution anywhere: commits, comments, docs.
- Deploy workflows run on self-hosted runners of a public repo: they trigger only on `push` to `main` and
  `release: published`, never on `pull_request`/`pull_request_target`; `permissions: {}`; no `uses:`; no `${{ }}`
  inside `run:` (values come in through env vars). Deploy scripts never print a secret (MySQL passwords, `APP_KEY`,
  the registration token), because workflow logs are public. Never approve a workflow run on a fork PR.

## Commands

```bash
docker compose run --rm artisan test --parallel                            # Pest (mysql-testing)
docker compose run --rm --no-deps --entrypoint ./vendor/bin/pint artisan    # Pint (--test to check only)
docker compose run --rm --no-deps --entrypoint ./vendor/bin/phpstan artisan analyse --memory-limit=1G   # Larastan level 6
docker compose run --rm npm run build                                       # Vite build into src/public/build
docker compose run --rm npm run typecheck                                   # vue-tsc
docker compose run --rm artisan content:sync --dry-run                      # validate the content pack, write nothing
docker compose run --rm artisan content:generate-step-by-step               # rewrite the generated Step by Step file; content:sync and catalogue:sync first
docker compose run --rm artisan content:audit-step-by-step                  # audit the generated Step by Step file: repeats, first clues, clue types (--before=<dir>, --out=<file>)
docker compose run --rm artisan content:generate-quickfire                  # local only: rewrite quickfire-generated.json from the snapshot
docker compose run --rm artisan catalogue:sync --dry-run                    # validate the catalogue snapshot, write nothing (never skips)
docker compose run --rm artisan catalogue:sync --force                      # sync although the snapshot is the one the last sync recorded
docker compose run --rm artisan catalogue:fetch --source=wikidata           # local only: rewrite a source's files; then --source=openfootball, then --source=martj42
docker compose run --rm artisan catalogue:fetch --source=wikidata --sitelinks-only   # local only: rewrite only sitelinks.jsonl
docker compose run --rm artisan db:seed --force                             # pack sync, catalogue sync, Connections generator, entity words, generated Step by Step puzzles, scopes (idempotent)
docker compose run --rm artisan content:generate-connections [--dry-run]    # rebuild the generated Connections puzzles (db:seed runs it)
docker compose run --rm artisan lexicon:derive                              # derive the entity words of Longest Word (--dry-run, --path=)
docker compose run --rm artisan scopes:resolve                              # derive scope_entities and puzzle_scopes
docker compose run --rm artisan scopes:coverage                             # published puzzles per scope and game (Quickfire, Step by Step and Associations per difficulty), gaps
docker compose run --rm artisan guests:prune                                # delete the guests not seen for 30 days and their plays (the scheduler service runs it daily)
./e2e.sh                                                                    # the browser smoke set and the bundle budget checks (chromium; stack must be up)
docker compose run --rm -T -e E2E_TOOLS=1 e2e --project=tools               # render the app icons and the share card
bash ~/PersonalProjects/ai-skills/plugins/issue/skills/issue/projects/footy/gate.sh <sha>   # the production gate (Pest, static checks, smoke set); needs REPO_ROOT=<this checkout>
bash deploy/tests/run.sh                                                    # shellcheck, bats, node --test and actionlint for deploy/, .github/workflows/ and the smoke helper's Step by Step lookup
bash deploy/maintenance.sh --env local|staging|production on|off|status     # maintenance mode (README)
docker compose logs -f reverb queue                                         # the websocket server and the queue worker
docker compose restart reverb queue                                         # after a PHP change: they keep the code they started with
```

`artisan test --parallel` gives every process its own database `footy_knowledge_testing_test_<n>`;
`mysql_conf/testing-grants.sql` grants them to the test user at every start of `mysql-testing`. It takes one path at
most: select several files with `--filter` (by basename: `--filter='\\(FooTest|BarTest)::'`, "Verification mapping" in
`plugins/issue/skills/issue/projects/footy/project.md` of the shared issue skill). One run at a time per stack: parallel runs share those databases.

`./e2e.sh` passes its arguments to `playwright test`, not the environment: the `tools` project exists only with
`E2E_TOOLS=1` inside the container, so the icons run uses `docker compose run -e`. It writes
`src/public/icons/icon-{192,512,maskable-512}.png` (`tools/icons.ts`) and `src/public/images/og-card.png`, the
1200 x 630 share card of the public pages (`tools/og-card.ts`); commit them after editing `icon.svg` or the card.

## Layout

- `src/app/Enums/`: every category column (varchar in MySQL, backed enum cast on the model). `RoundSetKind::Solo` is
  the five-game match (the API's mode `match`), `RoundSetKind::Single` a single play of one game (mode `single`),
  `RoundSetKind::Duel` a versus battle (mode `versus`: one round set, two plays). Versus: `DuelStatus` (`Active`,
  `Finished`; a `duels` row exists only once an invite is accepted), `DuelInviteStatus` (`Pending`, `Accepted`,
  `Declined`, `Withdrawn`, `Expired`), `DuelEndReason` (`Completed`, `Deadline`, `Forfeit`, `Disconnect`,
  `Abandoned`). `PuzzleEntityRole::Tag` (`tag`): a puzzle's link to an entity of its `tags`. Catalogue facts:
  `DatePrecision` (`Day`, `Month`, `Year`: the `<x>_precision` columns), `FactSource`
  (`Wikidata`, `Openfootball`, `Martj42`: the `source` columns, the keys of `config/catalogue.php`), `Confirmation`
  (`Confirmed`, `Single`, `Conflicting`). Puzzles: `PuzzleSource` (`Seed`: the pack files `content:sync` reads,
  `quickfire-generated.json` included; `Generated`: `step-by-step-generated.json` and the
  puzzles of `ConnectionsGenerator`; no Associations puzzle is generated any more (#122), `ContentSync::run()` retires
  every one still in a database), `PuzzleCategory` (Connections only: `ClubStadium` `club_stadium`,
  `ClubCity` `club_city`, `ClubFounded` `club_founded`, `PlayerNationalTeam` `player_national_team`, `PlayerClub`
  `player_club`, `WinnerYear` `winner_year`; `title(?string $competition = null, bool $international = false)`:
  "Match the stadium to its club", "Match the club to its city", "Match the club to the year it was founded", "Match
  the player to his country", "Match the player to his current club" and "Match the <competition> winner to the
  season" ("to the year" when international); `WinnerYear` without a competition throws `LogicException`).
- `src/app/Models/`: accounts (`User`: soft deletes; a deleted account stays anonymised, name `User::DELETED_NAME`
  "Deleted player"; player lookups use `User::query()`, so a deleted account is never found; `Play::user` and
  `Duel::challenger|opponent|winner|forfeitedBy` and `DuelInvite::challenger|opponent` include trashed users; a guest
  (#51, "Guests" below) is a `users` row with `users.guest` true (cast boolean, set only with `forceFill`, not
  fillable), `name` `''`, `email` and `password` NULL (`users.email` is nullable) and `users.last_seen_at` (cast
  datetime, null on an account); `UserFactory::guest()` is that row in tests), catalogue (`Entity` + `Person`, `Club`, `Nation`,
  `Stadium`, `Competition`, `Edition`, `NationalTeam` (gender `TeamGender`), `EntityAlias`, `Spell` (`team_id` +
  `team_kind`: a club or a national team; `league_apps`, `league_goals`), `ClubStadium`, `Honour` (per `Edition`),
  `EditionTeam` (stage `Stage`), `Squad`, `FootballMatch` on `matches` (`Match` is a PHP keyword; home and away team,
  each `*_team_id` + `*_team_kind`; played day with its precision), `Goal`, `Shootout`, `TeamName` (a team's name for a
  date range); every fact row has `source`, `source_ref`, `retrieved_at`, `second_*` and `confirmation`;
  `Entity::$sitelinks` (`entities.sitelinks`, nullable int): the Wikidata sitelink count from the snapshot, written
  by `catalogue:sync`, null without one), scopes (`Scope`, kind `ScopeKind`), content (`Puzzle` (`context_id`;
  `category`: `puzzles.category`, cast `PuzzleCategory`, null for the other games; `difficulty`: 1 easy, 2 medium,
  3 hard for every game but Connections, whose generated puzzles are rated 1 to 5 (`PuzzleSchema::maxDifficulty()`);
  `tags`: a JSON list of QIDs; none of the three serialises, nor do `context_id`, `context` and `entityLinks`),
  `PuzzleEntity`, `LexiconWord`,
  `WordSuggestion`, `ContentReport` on `content_reports`, status `ReportStatus`), play (`RoundSet` (`scope_id`),
  `Round`, `RoundPuzzle`, `Play`, `PlayRound`, `Guess`, `Duel`, `DuelInvite`, `LeaderboardEntry`), friends (`Friendship`: one row
  per pair, the lower user id first, `pair()` orders two ids; `FriendRequest`: pending requests only), notifications
  (`Notification` on `notifications`, extends the framework's `DatabaseNotification`, `type` is `NotificationType`;
  `User::notifications()` returns them newest first). `Play` scopes `matches()` (kind solo) and `singles(Game)` (kind
  single, that game's round); every match query goes through `matches()`. `Play::markFinished()` (public) finishes a
  play with the sum of its `play_rounds.score`. `plays.ranked` (boolean, default true, fillable): false for a guest's
  play, also after the guest signed up.
  - `Duel` (table `duels`: `round_set_id` unique, `challenger_id`, `opponent_id`, `status`, `winner_id` (null on a
    draw and when abandoned), `started_at`, `finish_deadline_at` (set at the first Full Time), `finished_at`,
    `end_reason`, `forfeited_by` (set by a Forfeit, a reconnect timeout and an account deletion),
    `challenger_away_until` and `opponent_away_until` (the end of a disconnected player's reconnect window, null
    otherwise), `challenger_seen_at` and `opponent_seen_at` (the last heartbeat)): totals and per-round scores are
    not copied, they are `plays.total_score` and `play_rounds.score` of the round set. `plays()` (both plays), `invite()`,
    scopes `active()`, `involving($userId)` and `betweenPlayers($userId, $otherId)` (the duels of exactly that pair, either
    one the challenger), helpers `isActive()`, `isPlayer()`, `otherPlayer()`, `side()`
    (`challenger` or `opponent`), `awayUntil()`, `seenAt()`.
  - `DuelInvite` (table `duel_invites`: `challenger_id`, `opponent_id`, `status`, `expires_at`, `answered_at`,
    `duel_id` (unique, only an accepted invite has one), `rematch_of_duel_id`, `notification_id` (the invited
    player's bell entry, no foreign key because the notifications prune may delete it)): scopes `pending()` and
    `involving()`. `User::challengesSent()` and `challengesReceived()`.
- `src/app/Catalogue/`: `EntityWriter` (`create()`, `findOrCreate()` (merges aliases), `syncByQid()` (the pack
  sync), `syncCatalogue()` (both take an optional last `?int $sitelinks` for `entities.sitelinks`, null leaving the
  stored count; `catalogue:sync` gives it for every entity of the snapshot, pack ones included, the pack sync gives
  none), `replaceSpells()`, `replaceClubStadiums()`, and the fact writers `replaceMatches()` (one
  date range), `replaceGoals()`, `replaceShootouts()`, `replaceTeamNames()`, `replaceEditionTeams()`,
  `replaceSquads()`, `replaceHonours()`), `CatalogueSnapshot` (loads and validates the snapshot, every error in one
  run, streaming: it keeps no line, `stream()`, `chunks()` and `lines()` read a file again; `date()` gives a snapshot
  date's day, year, month and precision; every line of `nations`, `stadiums`, `clubs`, `people`, `national_teams`,
  `competitions` and `editions` ends with the key `sitelinks`, a whole number from 0 to `COUNT_MAX`, null refused),
  `JsonLines` (the line reader), `FactIndex` (the year of every match and goal
  line and the league tables' input, so matches are reconciled and written one year at a time), `CatalogueSync` (one
  transaction, writes only what differs, in foreign key order, streams people and matches; it leaves the framework's
  transactions manager off the connection while it runs (not when the caller already has a transaction open), so
  nothing inside it may register an after-commit callback, event or job (`CatalogueSyncSkipTest`); a match is deleted only when one of its sources has its files in the
  snapshot; `unchanged()`: the skip), `SyncFingerprint` (SHA-256 of the snapshot files, the pack's `entities.json`, every PHP file under
  `src/app/Catalogue/` at any depth, `src/config/catalogue.php`, the classes under `src/app/` those files use (`use`
  lines incl. grouped and aliased, fully qualified names, own-namespace classes; transitively) and the
  migrations; a real sync records it in `catalogue_fingerprints` (model `CatalogueFingerprint`) in its
  transaction when it differs from the newest row; `catalogue:sync` and `CatalogueSeeder` skip a snapshot whose
  fingerprint is the newest one, with one line, before reading it, and `catalogue:sync --force` syncs anyway; a dry
  run never skips and never records; a skip resolves no scopes), `Reconciler` (pure: pairs openfootball with martj42 and Wikidata with
  openfootball into `confirmed`, `single` or `conflicting` facts), `OpenfootballFacts` (pure static
  `leagueTables()`, `winners()` and `editionTeams()`: what openfootball says, shared by `CatalogueSync` and the
  Quickfire generator), `Identity/` (`IdentityResolver`, `NameForms`,
  `Resolution`: pure name to QID tiers, an override first), `Checks/ReferenceChecks` (2015-16 Premier League table,
  World Cup 2022 goals), `Season` (`years()`: "2022" and "2022-23" to first and last year, used by `Edition`), `Fetch/`
  (`CatalogueFetcher` (`sitelinksQuery()`, `fetchSitelinks()`: the Wikidata sitelink count per QID), `Competitions`
  (the eight fixed competitions: QIDs and edition classes), `TeamClassifier`,
  `PositionResolver`, `SitelinkCounts` (pure: the sitelinks query and the reader of its rows, QID => count; one query
  run per fetch, `CatalogueFetcher::LOOKUP_BATCH` (100) items per query, over every item of the seven entity files,
  every candidate and every pack entity, feeds both outputs: the `sitelinks` key of the entity lines and of the
  candidates (an item the answers lack is written as 0 and listed with the fetch's skipped lines) and `sitelinks.jsonl`
  (#87; an item the answers lack gets no row); the committed `sitelinks.jsonl` and entity-line counts can differ until
  the next `catalogue:fetch --source=wikidata`, because they were fetched on different dates), `SnapshotWriter`
  (per-source files; `sitelinks` is the last key of the seven entity files; carried `retrieved`, whose comparison
  ignores `sitelinks`), `GithubFiles` (the files at the pinned SHAs, the `ref` formats), `Openfootball/` and
  `Martj42/` (pure readers), `Github/` (`OpenfootballFetcher`,
  `Martj42Fetcher`, `NameResolution`, `ReviewList`, `InternationalsCheck`, `CatalogueData`); used only by
  `catalogue:fetch`). Commands
  `catalogue:sync`, `catalogue:fetch` in `src/app/Console/Commands/`. `Position` enum in
  `src/app/Enums/`.
- `src/app/Content/`: `ContentPack` (loads and validates the pack, every error in one run; `quickfire()` is the items
  of `quickfire.json`, then those of `quickfire-generated.json` (`ContentPack::GENERATED`; a missing file is empty);
  every Quickfire item needs `difficulty` 1 to 3 and non-empty `tags`; every Associations item needs `difficulty` 1 to 3
  and non-empty `tags` QIDs in `entities.json`; no generated Associations file is read; an Associations clue that starts
  with "Later", "Then", "Afterwards", "Also" or "Next" or holds "himself" or "herself", in any letter case, is refused
  (`ORDER_STARTS`, `ORDER_WORDS`, #125): a clue must read alone; one that holds a keyword of any group of its puzzle's
  `final.keyword_groups` (as `AnswerMatcher::hasKeys()` matches, on the normalised clue) or is its final's `text` or an
  `accept` form is refused with "a clue must not give the final away", #136), `ContentSync` (one
  transaction: create, update, supersede, retire puzzles; enable, disable words; an `entity` word the pack lists
  becomes a `seed` word with `display` = the word and no `entity_id`; a changed difficulty, tags or (Connections)
  category updates the row in place, also on a played puzzle; `run()` also retires, in its `associations` report
  section, every Associations puzzle of source `generated` that is not retired yet, on every sync, so a database that
  still holds the old generated puzzles loses them at the next `db:seed` (#122)), `SyncReport`, `Wikidata/` (client:
  User-Agent contact `CONTENT_CONTACT_EMAIL`, else the repo URL; retries 429, 502, 503, 504, maxlag; paced), `Drafting/` (Phase 2 drafters, write only into `database/content/drafts/`;
  `DraftWriter::encode()` is the JSON format of the drafts and of the generated files). Commands `content:sync`,
  `content:reports`, `content:draft-people|winners|results`, `content:generate-connections`,
  `content:generate-quickfire` (local and testing only; `--catalogue=`, `--out=`) in `src/app/Console/Commands/`;
  `content:sync` syncs the pack and retires the generated Associations puzzles. A Connections item of the pack has
  exactly 8 `pairs` and a `category`, which `ContentSync` stores.
  - `Generation/` (Quickfire, #87): `QuickfireGenerator`: the generated questions from
    confirmed catalogue facts, families winner and shootout, keys `gen-<family>-…`, the
    same snapshot and pack give a byte-identical file; `QuickfireDifficulty`: the pure formula with
    `REFERENCE_YEAR` 2026, documented in the pack README; `SourceRefs`: catalogue ref to source URL.
  - `Generation/` (Connections, #86): `ConnectionsGenerator::run(bool $dryRun = false): SyncReport` (one report line per
    `PuzzleCategory`; one transaction, a dry run rolls it back; no HTTP request) writes the `generated` Connections
    puzzles and never reads or writes a `seed` one. A puzzle's label is its category and a hash of its pair keys (a
    winners puzzle hashes its competition too): a new one is published, an equal one gets no statement, a changed one
    is updated in place unless it was played, then superseded (the old row retired, its solution unchanged), and a
    label no longer wanted is retired. `ConnectionsPool` (reads only) builds the `Pair`s from the catalogue tables:
    every entity with a `wikidata_qid`, players and clubs with at least `min_sitelinks` sitelinks, a "recent club" is
    one of an edition ending 2020 or later (entered or won) or of a club match from 2020-07-01. Disputed rows
    (`confirmation` `conflicting`) and the facts `content.connections.excluded` names as wrong by QID (`honours`:
    edition and winner, the 1992-93 Ligue 1 and Marseille; `founded_years`: club to wrong year, Torino FC 2005) never
    support a pair and count against uniqueness; only the fact is left out, the entities stay in every other pair.
    `player_club` needs exactly one open club spell, started 2018 or later. Per category: `club_stadium` (the club's one
    open `club_stadiums` row, at a stadium no other club has an open row at), `club_city` (a city text found at least
    twice across `clubs.city` and `stadiums.city`; not when the club's name holds the city, as written in any letter
    case or as `TextNormalizer::norm()` reads both, e.g. "Southampton F.C.", "Udinese Calcio" for Udine, "FC Zürich"
    for Zurich (#97); an exonym stays, e.g. "1. FC Köln" for Cologne), `club_founded` (`founded_year`; not when the
    club's name gives it away with the full year or its last two digits, e.g. "Como 1907", "Schalke 04"),
    `player_national_team` (50 or more league apps at the men's national teams of one nation; the right text is the
    nation's name), `player_club` (such a player, his one open club spell at a recent club), `winner_year` (per
    competition, editions with one `honours` row: winner to
    season, `context_id` the competition; fewer than 8 distinct eligible winners, e.g. the Premier League's 7, make no
    puzzle and add a note). `PairComposer` (pure, seeded, deterministic) makes puzzles of 8 pairs in which no two
    pairs clash (no entity, left or right text twice, no player next to another of his clubs); a pair added to or
    removed from a category recomposes it, so a catalogue refresh can retire and recreate its puzzles. `Difficulty::of()`
    (pure): 1 (easiest) to 5 from the 4th lowest pair score (a pair's lowest sitelink count, a right-side nation left
    out) against the tiers. `facts_as_of` is set only on `club_stadium` and `player_club` (the date of the newest
    `spells.retrieved_at`; none, and those two make nothing). `config('content.connections')`: `min_sitelinks` 30,
    `per_category` 100, `per_competition` 15, `difficulty` `[100, 70, 50, 35]`, `excluded`.
  - `Generation/` (Step by Step, #88): the generated Step by Step puzzles (ladders, accepted short forms, threshold and
    difficulty: `src/database/content/README.md`). `PersonClues`, `ClubClues`, `NationClues`, `StadiumClues`,
    `CompetitionClues` (`candidates($minSitelinks, $asOfYear)`: `StepCandidate`s with their `Clue`s, read from the
    synced tables through the models, never HTTP; the popularity counts are `entities.sitelinks`, loaded by
    `catalogue:sync`, not `sitelinks.jsonl`; a nation takes the count of its men's national team; no auto-increment id
    decides a choice or a text, ids differ between databases), `StepSources` (a clue's `{url, note}` sources),
    `StepAliases` (short forms, the words that give an answer away), `StepDifficulty`, `StepPuzzles` (assembly: extra
    aliases, clue filter, first clue, fact and key dedupe, cap per type, order, 7 clues, difficulty, tags, skip
    reasons), `FirstClueCounter` (#135: counts the entities of the answer's kind a first clue's `match` predicate is true
    of, from the catalogue tables, `conflicting` rows left out; `RULES`), `StepAudit` (#135, pure `report()` over the
    items of the file, `firstClues()` and `conflicting()` against the database, `markdown()`),
    `StepByStepGenerator` (the builders beside
    the pack's hand-written puzzles; writes nothing, sends no request), `StepByStepFile` (loads and validates
    `step-by-step-generated.json`, `checkDatabase()`, `encode()` with 1-space indent), `StepByStepSync` (one
    transaction; a new or changed item goes through the public `ContentSync::puzzleByKey()` with source `Generated`, an
    unchanged one is not touched; report section `step_by_step_generated`; retires the keys that left the file).
    Command `content:generate-step-by-step {--path=}`; it refuses a database whose last catalogue sync was not of the
    current snapshot (`CatalogueSync::unchanged()`) and a pack with errors. Command `content:audit-step-by-step
    {--path=} {--before=} {--out=}` prints the repetition and first-clue audit of the file (Before and After columns
    with `--before=<dir>`), recounts every `first.candidates` and checks every step's source row against the database
    when the file has `first`, and exits 1 on a violation; the committed result is `docs/research/step-by-step-audit.md`.
    `config/content.php`: `generated_path`,
    `step_by_step.{min_sitelinks,tiers,max_per_type,first_clue_max_candidates,stadium,player}` (#119: `min_sitelinks` player 60, club 50, nation
    60, stadium 45, competition 80; `tiers` player `[80, 65]`, club `[100, 70]`, nation `[90, 75]`, stadium `[70, 50]`,
    competition `[100, 80]`; `max_per_type` 1 (#135); `first_clue_max_candidates` 5 (#135: the first clue is true of at most
    this many entities of the answer's kind); `stadium.rate_by_home_club` true; `player`: `career_from` 2000,
    `min_caps` 30, `club_competition_types` `['league', 'continental']`, `any_era_sitelinks` 90). `Clue` has
    `type` (the kind of information, at most `max_per_type` per puzzle), `rank` (the place in the kind's ladder, 1
    hardest, the order of the steps), `fact` (what it states, `<name>:<QID or ref>`, once per puzzle), `keys` (#135:
    what its text names, `edition:<QID>`, `entity:<QID>` (a national team by its nation) and `place`; no key twice in a
    puzzle) and `match` (#135: the predicate `FirstClueCounter` counts, a `rule` of `FirstClueCounter::RULES` with QIDs
    and numbers, null: never a first clue); `StepCandidate` has `rating` (the count the difficulty is read from, null:
    `sitelinks`). Every step of the file is `{type, rank, fact, keys, text, sources}` in that order, with exactly one
    source, and every item has `first` `{match, candidates}` (the first step's predicate and its count, 1 to
    `first_clue_max_candidates`); `StepByStepSync` stores `text` only, so `type`, `rank`, `fact`, `keys`, `first`,
    `difficulty` and `tags` never reach `puzzles.content`. `StepPuzzles` orders a candidate's clues by rank, then the
    sitelinks of the entity the clue names (fewest first), then text; of clues with the same words one stays; the
    first clue is the first ordered clue that is not of a bare type (`born`, `position`, `capacity`, `caps`), has a
    `match` and a count of at most `first_clue_max_candidates` (the clues before it are dropped; none: `no_first_clue`);
    from there a clue is dropped when a kept one has its fact, shares a key with it (one clue per edition, club, nation,
    person and stadium, one `place`) or has its type (`max_per_type` 1, the first stays); fewer than 7 left is
    `repeated_facts` (7 or more before the drops) or `too_few_clues`; of more than 7 the first four and the last three
    stay; difficulty is
    `StepDifficulty::level($candidate->rating ?? $candidate->sitelinks, tiers[kind])`. `StepByStepFile` refuses a step
    without a `type`, `fact` or integer `rank` of 1 or more, without `keys` or with one twice in an item, without
    exactly one source, a type above `max_per_type`, a fact twice and a rank below the one before, and an item without
    a valid `first` (a `rule` that is not in `FirstClueCounter::RULES`, `candidates` outside 1 to the maximum, a first
    step of a bare type). Generated puzzles may share a first step (the file does not compare first
    steps); `StepPuzzles::build()` skips a candidate only when its first step is that of a hand-written puzzle
    (`same_first_step`). Player pool (`PersonClues::passes()`, public static, pure): a person is a player answer when
    they have `any_era_sitelinks` sitelinks or more, or their career reaches `career_from` (the latest end year of a
    usable spell, the start year of an open one) and they have a spell at a club that is a side of a match of a
    competition of one of `club_competition_types` or at least `min_caps` caps in one national team spell. Stadium
    rating (`StadiumClues`): with `rate_by_home_club` the lower of the stadium's own count and the highest count of
    the clubs that call it home, else (or without a home club) its own; the floor `min_sitelinks.stadium` stays the
    own count. Ladders (type, rank; #135, texts and catalogue tables: `src/database/content/README.md`): player `shirt` 1
    ("Wore number <n> for <nation> at the <edition>"), `final_goal` 2, `tournament_goals` 3, `two_clubs` 4, `club_goals`
    5, `club` 6 (least known, not the best known), `born` 7, `position` 8, `international` 9 (`caps` without plausible
    goals), `title` 10 (with the shirt number when the squad has one), `best_club` 11; exactly one clue names the nation
    (`title`, else `shirt`, else `tournament_goals`, else `international`); club `stage` 1, `result` 2, `final` 3,
    `runner_up` 4, `honour` 5, `founded` 6, `top_scorer` 7, `place` 8, `stadium` 9, `player` 10; nation `stage` 1,
    `shootout` 2, `result` 3 (its widest win in a closed, undisputed edition, fact `match:<source_ref>`), `exit` 4,
    `host` 5, `final` 6, `honour` 7 (one), `confederation` 8, `scorer` 9, `club` 10, `caps` 11, `fifa_code` 12 (no
    "Played at the ..." clue; a UEFA nation whose edition clues name only the European Championship gets no
    `confederation` clue (`NationClues::confinedTo()`); the `scorer` goal count must pass
    `PersonClues::plausibleGoals()`); stadium `club_stage` 1, `club_title` 2, `club_founded` 3, `in_use` 4, `opened` 5,
    `capacity` 6, `former_club` 7, `place` 8 (one location clue: city and nation in one text), `club` 9; competition
    `runners_up` 1, `final` 2, `points` 3, `host` 4, `winners` 5, `result` 6, `top_scorer` 7, `type` 8, `top_winner` 9
    (no `entrant`). A builder offers one clue per type and edition-naming types take different editions. The catalogue
    stores no `edition_teams.stage`, so the types that read it (club and nation `stage`, nation `exit`, stadium
    `club_stage`, competition `runners_up`) stay empty. `ContentPack` holds a hand-written Step by Step item to a `difficulty` of 1 to
    3, `tags` that include the answer (QIDs checked for their format only, as Quickfire's: a tag need not be in
    `entities.json`), distinct steps and a key outside the generated ones; `ContentSync` stores `difficulty` and `tags`
    and updates them in place, also on a played puzzle.
- `src/app/Scopes/`: `ScopeResolver` (its constructor takes `App\Puzzles\PuzzleTags`, a new one by default;
  `resolve()`: `PuzzleTags::sync()` first, then `scope_entities` from each scope's
  rule, then `puzzle_scopes` from `puzzle_entities`, one transaction, writes only what differs; `resolvePuzzle()`,
  called by `Puzzle::syncEntities()`). Run by `ScopeSeeder`, `scopes:resolve`, and `content:sync`, `catalogue:sync` and
  `content:generate-connections` after a run that is not a dry run. `scopes:coverage` prints the published puzzles per
  scope and game and the combinations below what one round needs (a report, always exits 0); each rated game
  (Quickfire, Step by Step and Associations) also gets a difficulty line: after the scope's line of that game
  `<slug> <game> by difficulty: easy E, medium M, hard H, unrated U` (unrated: null), and after the scopes
  `all <game> by difficulty: …` over every published puzzle of the game (games `quickfire`, `step_by_step` and
  `associations`).
  `puzzle_scopes` has a rule per game (#88): a puzzle of a `TAG_DECIDED_GAMES` game (Step by Step) with `tag` links is
  in a scope when a person, club or national team tag (`TAG_KINDS`) is in the scope's `scope_entities`, or a competition
  tag is the competition of that competition scope (never an era, club or nation scope), and its context, if any, is in
  the scope; nation, stadium and edition tags never decide, and its other links don't count. Every other puzzle
  (another game's, tagged or not, and a Step by Step puzzle without a tag link) is in a scope when it links an entity
  of `MEMBERSHIP_KINDS` (any role, `context` and `tag` included) in it and none outside it.
- `src/app/Lexicon/`: the name words of Longest Word, derived from the catalogue snapshot (#85). `NameWords` (pure,
  both through `TextNormalizer::lexiconWord()`, so 2 to 12 letters A-Z: `oneWords()`, the names of one word after
  `norm()`; `family()`, a person's family name: quoted nicknames removed and cut at `(` or `,`; trailing Jr, Sr,
  Junior, Filho, II, III, IV dropped; two tokens of a China (`Q148`) name, or of a Korea (`Q884`, `Q423`) name with a
  hyphen in the second, give the first; cut before a conjunction `i`, `y`, `e`; the last token with every surname
  particle directly before it, never the first token (DELPIERO, VANDIJK, DEBRUYNE; the list: `NameWords::PARTICLES`);
  over 12 letters with particles, the last token alone (NISTELROOY)). `EntityLexicon::derive($cataloguePath,
  $dryRun)`: reads the snapshot line by line without validating it (a missing required file throws before anything is
  written) and writes `lexicon_words` in one transaction, only what differs. Notable: the clubs of `clubs.jsonl` that
  are a team of an edition or of an openfootball match or squad (the eight competitions), the people with a spell at
  one of them or at a national team, every nation. An entity's words: its names of one word (name, pack aliases,
  `names.jsonl`) and a person's family name, the name being the pack's for a pack entity. A word without a row is
  inserted as `entity`; `display` is the name of the producer with the lowest QID number (60 characters), `entity_id`
  the entity of the only producer, else null; an `entity` row is updated, disabled when no longer derived (row kept)
  and enabled again; a disabled `seed` row that derives becomes an `entity` row; no other row is touched. Run by
  `lexicon:derive`, `LexiconSeeder`, and by `catalogue:sync` (not when skipped) and `content:sync` after a sync that
  is not a dry run. Report section `entity_words`, notes with the counts. It is outside `SyncFingerprint`. Measured
  on the committed snapshot (2026-12-04): 79 841 people (357 without a family word), 447 clubs, 288 nations, 43 732
  words, 38 of them in `words.json`, 43 694 entity words, 10 722 with several producers; `lexicon:derive` takes
  4.8 s on the 101 seed words (peak 83 MB) and 2.5 s unchanged (no write), and `db:seed` with a full catalogue sync
  before it peaks at 232 MB of the 512 MB limit. A pending `word_suggestions` row for a derived word stays
  `pending`; the word counts because its row is enabled.
- `src/app/Game/`: the game API. `GameTexts` (#64; static `all()`, `find($key)`): the titles and descriptions of the
  five games by API key, in play order, read from `resources/js/games.json`, their one source, which `GAMES` in
  `stores/game.ts` reads too. `GameService` (start(user, ?scope), current, refresh, finish, act under a row lock)
  stores a match as a `RoundSet` (kind solo, `scope_id`) with one `Play`; `startSingle()`/`currentSingle()` do the
  same for a single play of one game (kind single, one round at position 1, no scope). A player has one match and one
  single play per game in progress at once; starting one finishes only the play in progress of the same scope. A play
  finishes on its own once every round is completed and settled (`Round::isSettled()`; Longest Word with a word
  outside the list is not). `Rounds/` has one handler per game (`prepare(?Scope, ?RoundSet $previous)`: with a scope, puzzles only from
  `puzzle_scopes`; with `$previous` (the round set of the battle a Rematch follows, `Round::previousPuzzleIds()`) the
  puzzles of that set are left out when enough others exist, else the pick is made again from all of them; Longest
  Word draws another seed word than that set's when the lexicon has one; `puzzlesNeeded()`: Quickfire 10, Connections, Step by Step and Associations 1, Longest Word 0;
  actions, `view`, `score`; `Round::eligiblePuzzles($scope, $without)` is the query behind a pick: game, published,
  scope, left-out puzzles; `pickPuzzles()` takes an optional narrowing closure on top of it (Connections: the drawn
  category). `QuickfireRound` asks a mix by difficulty, easy to hard, random within a level: `mix(10)` is 4 easy, 4
  medium, 2 hard; a null difficulty counts as medium; a short easy or hard level fills from medium, then from the other
  outer level, a short medium level from easy, then hard; the Rematch exclusion is dropped only when fewer than 10
  puzzles are left in total, and with fewer than 10 even then the round fails), `StepsRound` (#119: `prepare()` draws
  the difficulty first, by the weights of `config('game.steps.mix')` (`[1 => 50, 2 => 35, 3 => 15]`: easy, medium,
  hard) through the pure `StepsRound::level(Randomizer $random, array $weights, array $available): ?int` over the
  levels the eligible puzzles have (a null difficulty counts as medium; a level without a puzzle is left out; the
  Rematch exclusion is dropped when no level is left), then `pickPuzzles()` narrowed to that level; the constructor
  takes a `Random\Randomizer`, bound by the container, replaced by a seeded one in tests; when none of the levels the
  puzzles have carries a weight, one of them is drawn at random) and `Rounds` (play order, API keys:
  `longest_word`, `connections`, `quickfire`, `steps`,
  `associations`; `forKey()`: the handler of a key, null when unknown). `ConnectionsRound::prepare()` picks a puzzle
  category first, uniformly among the categories that have a published puzzle (null is one group of its own), then a
  puzzle in it; with `$previous` the groups are read without the previous puzzle, so a category that only had that one
  drops out. A Connections round's size is the number of entries in its own `payload['right_order']`, 8 for a new one:
  a round stored with 10 pairs keeps them. `Round::maxFor(PlayRound)` is the maximum of a stored round (`max()` unless
  the handler overrides it; Connections: its size times the pair points), `Rounds::maxOf(Play)` the sum over a play's
  rounds (the caller loads `playRounds.round`); `max()` and `Rounds::maxTotal()` (120) stay the configured maxima of
  new rounds. No player can choose a scope yet. Every answer is written to `guesses`; Longest Word's "count it" writes
  a pending `word_suggestions` row. `writePlay()` stores `ranked` = the player is not a guest.
  Round clock (#132): every round has `seconds()` (`config('game.<key>.seconds')`, 60 for each of the five keys;
  `game.<key>.grace_seconds`, 3 for each of the five keys, read with default 0). The clock lives in the round's
  `play_rounds.state`: `play_ends_at` (epoch ms, absent or null until started) and `timed_out` (absent or false until
  the clock closed the round); a round stored before #132 has neither key and starts its clock like a new one, no
  migration. `Round::begin(PlayRound): bool` starts the clock of a round that has none and is not completed (idempotent);
  `Round::tick(PlayRound): bool` closes a round whose clock and grace have run out (the four games at the first
  moment `now >= play_ends_at + grace`; Longest Word's own `tick()` strictly after its grace) through
  `expire()` (the handler's own Finish or Give up state change: Connections and Step by Step `done`, Associations every
  unsolved column and the final `miss` with the message "Time is up. No points for the unsolved parts.", Quickfire
  nothing) and sets `timed_out`; the score is untouched and nothing is written to `guesses`. Quickfire's
  `isCompleted()` and `view()` count `timed_out` (no `question` or `options` once done), and its `answer()` refuses a
  timed out round with 409 "The round is over.". `view()` of the four games carries `seconds`, `play_ends_at` and
  `timed_out` (scalars only). `GameService::act()` ticks, then begins the clock, before the move, so the first move on
  a round without a clock starts it and no client plays a round untimed; `play_ends_at` is start + 60 s and never moves; a move
  before `play_ends_at` plus the grace is accepted and scored, one at or after it gets 409 "The round is over." (from
  `assertOpen()`) and the round closes in that request (the close is kept); the view reports `timed_out` only after the
  close; `refresh()` ticks every round of an unfinished play
  and so closes and finishes a play without a request of the player. `LongestWordRound` overrides `begin()` (returns
  false: its clock starts at Stop) and is otherwise unchanged. The start routes (guests too, inside `games/{game}`, no
  throttle, answer 200 `GameResource`, idempotent): `POST /api/games/{game}/connections/start`, `.../quickfire/start`,
  `.../steps/start`, `.../associations/start` (`RoundController::begin()`, each controller's `start()`).
  `LongestWordRound::draw(?string $avoid = null, ?Randomizer $random = null)` (#115; the `Randomizer` is for tests,
  default `new Randomizer`; same return keys as before): the seed word is one enabled `seed` or `term` word of 7 to 10
  letters (never an `entity` word), padded to 12 letters with fillers by the unchanged rule (40 % vowels, no J Q W X
  Y), then shuffled. A board must make at least `short_words_min` (3) enabled `seed` or `term` words of
  `short_min_length` to `short_max_length` (4 to 5) letters (`shortWordCount(array $letters)`, counted with
  `Dictionary::canMake()`; `entity` words never count). Per seed word, taken in a shuffled order, up to
  `redraws_per_seed` (50) filler draws are made; the first board that reaches the minimum is used. When no seed word
  reaches it, the board with the highest count seen (the first on a tie) is used, so a board is always produced, also
  on a lexicon too small for the minimum. A seed word that cannot reach the minimum within 50 filler draws (e.g. a 10
  letter word with 2 fillers) seeds fewer boards or none. The draw reads `Dictionary::seedWords()` once and loads no
  lexicon inside its loops; `Dictionary::bestWord()` runs once, on the chosen letters. The minimum is the same on
  staging and production: it is counted over the seed and term words, which both have, and entity words change
  nothing about it. Config: `config('game.longest_word')` keys `short_min_length`, `short_max_length`,
  `short_words_min`, `redraws_per_seed`. `Rounds/LongestWordCheck::check(Play, string $word):
  array{ok: bool, reason: 'board'|'list'|null}` (#115): read only: no transaction, no row lock, no
  `GameService::act()`, no `tick()`, no `DuelReferee` and no write (no `guesses` row, no `word_suggestions` row, no
  change of `play_rounds.state`). In order: a play of a duel whose `duels` row is not active is refused with 409 "This
  battle is over."; a finished play with 409 "This game is finished. Start a new one."; a play without a Longest Word
  round with 404; a round whose phase is not `play`, or whose lock window (`play_ends_at` plus `grace_seconds`) has
  passed, with 409 "The round is over."; then the word (upper-cased) not makeable from the board's letters is
  `{ok: false, reason: 'board'}` (decided before the list), a word not in the lexicon (`Dictionary::has()`, one
  lookup, the list is never loaded) `{ok: false, reason: 'list'}`, else `{ok: true, reason: null}`. The answer never
  carries the seed word, the best word, another word, a count or a list.
  `createDuel(User, User, ?Duel $after)` (called inside `VersusService::accept()`'s transaction) writes one round set
  of kind duel with one round per game and one play per player: the same puzzles, Longest Word letters, Quickfire order
  and Connections `right_order`, and the same `play_rounds.state` at the start; it starts nothing else, so a solo match
  in progress stays in progress and `GET /api/games/current` still returns it. A play of a duel goes through
  `refresh()`, `finish()` and `act()` with the `duels` row locked before the `plays` row: a declared duel refuses an
  action and a finish with 409 "This battle is over."; a passed finish deadline is applied on `refresh()`;
  `DuelReferee::afterPlay()` runs after every change of the play's progress.
  `PlayerStats` (reads only, answers only counts, scores and bucket bounds; `MeStatsController` and
  `FriendController::stats()` use it): `matches(User, bool $rankedOnly = false)` (`played`, `best`, `average` (one
  decimal) of the player's finished matches, the last two null without one; `$rankedOnly` leaves out plays with
  `ranked` false; `MeStatsController` reads its `played`, `best` and `average` from it), `singles(User, bool $rankedOnly =
  false)` (per API round key, in play order: `max`, the handler's `max()`, and `best`, the best total of the player's
  finished single plays of that game, null without one; the rule of `GET /api/single-games/{key}`), `perGame(User)`
  (per API round key, in play order: `played`, the player's finished matches and single plays that include the game's
  round, rounds with no guess too; `guesses`, every `guesses` row of those rounds; `accepted`; `accuracy`, accepted over
  guesses in percent to one decimal, null without a guess), `games(User)` (per API round key, in play order, over the
  player's finished matches only: `plays`, the matches that include the game's round; `best` and `average` (one decimal)
  of that round's score, 0 without a play round, both null without a play; `max`, the handler's `max()`),
  `histogram(User)` (the finished match totals counted into
  `buckets(minTotal(), Rounds::maxTotal())`), `percentile(?int $best)` (its population is accounts: `users.guest`
  false), and the statics `minTotal()` (-10, every
  Quickfire question wrong), `buckets($min, $max)` (tens from 0, the last cut at `$max`, and one bucket from `$min`
  to -1 before them when `$min` is negative) and `bucketOf($total, $buckets)` (a total above 120 goes in the last
  bucket, one below -10 in the first).
- `src/app/Accounts/`: `AccountDeleter`, one transaction per call (up to 3 runs on a deadlock); no user foreign key
  cascades. Each first locks, in one statement in id order, the deleted users rows and the rows of the receivers of the
  pending requests they sent (read before the transaction), the lock every `FriendGraph` write takes first; the
  `Notifier::forget()` below then re-locks a row already held.
  - `delete(User)`: the soft delete of `DELETE /api/account`. Keeps the `users` row, anonymised (`deleted_at`, name
    "Deleted player", email `deleted-<id>` (`deleted-<id>@e2e.test` for an `@e2e.test` account), empty password, null
    `remember_token` and `email_verified_at`), every duel the user took part in with its round set, both duel plays
    with `total_score` and both players' `play_rounds.score`. Removes the user's own `guesses` and
    `play_rounds.state` on those duel plays (the other player's stay). First, in the same transaction and before the
    anonymisation, `VersusService::leave()`: the player's pending invites close (a sent one is withdrawn, a received
    one declined) and a running battle ends as a forfeit by the player (winner the opponent, reason "Deleted player
    forfeited."). The old email can register again.
  - `purge(list<int> $userIds)`: the hard delete of `e2e:prune` and `guests:prune`, trashed users included:
    `duel_invites` (they point at duels and users), then the duels (challenger, opponent, winner or `forfeited_by`),
    then `removeOwned()`, then
    `forceDelete()`.
  - `removeOwned()` (both): word suggestions, reports, leaderboard entries, the plays but `keepPlays` (the duel plays
    of `delete()`; play rounds and guesses cascade), round sets left without plays and without a duel, nulls
    `word_suggestions.reviewed_by` and `puzzles.created_by`, deletes the player's `notifications` rows (no foreign
    key covers them), the friend requests sent or received (for each pending request the account sent, first the
    receiver's `FriendRequest` notification through `Notifier::forget()`, which broadcasts `notification.deleted` to
    the receiver (no `FriendsChanged` on an account deletion); their `FriendAccepted` notifications stay, as a
    historical fact that then reads "Deleted player"), the friendships on
    either side, the sessions and the user identities (`user_identities`: a later Google sign-in with that `sub` starts
    a new account).
  - `GuestClaim` (final): `claim(User $guest, array $attributes, bool $emailVerified = false): ?User` turns a guest row
    into an account in place, inside the caller's transaction: it locks the row (`guest` true) and sets `name`, `email`
    and `password` from `$attributes` (`password` null for Google), `guest` false, `last_seen_at` null, a new
    `remember_token`, `email_verified_at` (now when `$emailVerified`, else null) and `created_at` now. Null when the
    row is no guest any more (another request claimed it): the caller creates a new user. The id stays, so
    `plays.user_id` and `word_suggestions.user_id` need no move; the plays keep `ranked` false.
- Guests (#51): a visitor without an account plays matches and single plays as a guest, a `users` row bound to the
  browser by the session and the remember cookie. `users.guest`, `users.last_seen_at` and `users.email` nullable come
  from `2026_12_05_100000_add_guest_columns_to_users_table.php`, `plays.ranked` from
  `2026_12_05_100100_add_ranked_to_plays_table.php`. `UserResource` is `{id, name, email (string or null),
  has_password, guest}`. Pest: `tests/Feature/Guest/`.
  - `POST /api/guest` (`GuestController`, outside `auth:sanctum`, `throttle:guest`): with nobody signed in it creates a
    guest, signs it in with the remember cookie and answers 201 `{user}`; with somebody signed in (guest or account) 200
    `{user}` and creates nothing. The limiter `guest` (`AppServiceProvider::boot()`) allows 10 a minute per IP, whoever
    is signed in; the 11th is 429.
  - Two route groups in `src/routes/api.php`. `['auth:sanctum', 'account']`: `account/*`, `DELETE /api/account`,
    `friends/*`, `me/versus`, `me/versus/stats`, `notifications` (all four), `realtime/ping`, `versus/*` and
    `dev/versus/duels/{duel}/expire`; `games/{game}/report` has the `account` middleware too. `auth:sanctum` alone, so
    open to guests: `leaderboard`, `me/games`, `me/stats`, `single-games*`, `games`, `games/current`,
    `dev/connections`, `dev/steps`, `games/{game}` with `finish` and every per-game action (Longest Word `accept` and `check` included), and
    `auth/logout` and `auth/me`. `account` is `App\Http\Middleware\EnsureAccount` (alias in `src/bootstrap/app.php`):
    a guest gets 403 `{"message":"Sign up to use this."}`. A guest is refused its own `users.{id}` channel
    (`src/routes/channels.php`) and is never found by id: `FriendGraph::send()` ("No player matches that email or id.")
    and `VersusService::findPlayer()` ("No player found.") read accounts only; an email never matches a NULL email.
  - Ranking: `GET /api/leaderboard` and `GET /api/single-games/{key}/leaderboard` read `ranked` plays only (the match
    side panel's top five reads those two). `/api/me/games`, `/api/me/stats` and `GET /api/single-games/{key}`
    (`played`, `best`, `average`, `history`) count the player's own plays, ranked or not. The percentile population is
    accounts only.
  - Activity and prune: `App\Http\Middleware\TouchGuestActivity` (appended to the `api` group) writes
    `last_seen_at` after a guest's request when it is null or older than 1 hour (query builder, `updated_at`
    untouched); accounts are never written. `guests:prune` (`App\Console\Commands\GuestsPrune`, `DAYS` 30) hard
    deletes the guests whose `last_seen_at` is older than that through `AccountDeleter::purge()`, in chunks of 500, and
    prints "Deleted <n> guest player(s).". `src/routes/console.php` schedules it
    `->daily()->evenInMaintenanceMode()`, the app's only scheduled command; the `scheduler` compose service runs the
    schedule. Guest rows of test runs are left to it.
  - Sign-up converts the guest row (`GuestClaim`). `AuthController::register()` with a guest session claims that row in
    one transaction (without one, or when the claim answers null, it creates a user), answers 201 and expires the
    guest's remember cookie. `AuthController::login()` into an existing account moves nothing: the guest row keeps its
    plays until the prune, and a login without `remember` from a guest session expires the guest's remember cookie.
    Google: below.
- Google sign-in (Socialite, `laravel/socialite`): `GET /auth/google/redirect` (`throttle:10,1,google-redirect`) and
  `GET /auth/google/callback` (`throttle:10,1,google-callback`; own counters, so Google round trips never use up the
  password login's 5 a minute) in `src/routes/web.php` (web group, above the SPA catch-all),
  `App\Http\Controllers\Auth\GoogleController`. Both answer 404 unless `GOOGLE_CLIENT_ID` and `GOOGLE_CLIENT_SECRET`
  are set (`config/services.php` `google`; `App\Accounts\GoogleSignIn::enabled()`, the only switch). Accounts are
  matched by Google `sub` in `user_identities` (`UserIdentity`, provider `IdentityProvider::Google`), never by email,
  and an account has at most one Google identity (unique indexes on `(provider, provider_user_id)` and
  `(user_id, provider)`; `GoogleSignIn::link` maps a clash on the second, `GoogleSignIn::ONE_PER_PROVIDER_INDEX`, to
  `already_linked` and any other to `taken`). A guest (#51) counts as signed out in `redirect()` and `callback()`: no
  `auth.google_started_by`, no `prompt`, no `not_needed`, no link, no confirm. `callback()` passes it to
  `GoogleSignIn::resolve(string $sub, string $email, bool $emailVerified, ?string $name, ?User $guest = null)`: where
  an account would be created, the guest row is claimed first (`GuestClaim::claim()` with the Google name and email, no
  password, `email_verified_at` set) and gets the identity; a known `sub` and every refusal leave the guest row as it
  is. A signed-out callback, a guest's included (`GoogleSignIn::resolve`): a known `sub` signs in
  to its account; an unknown `sub` with an unverified email creates nothing (`google_unverified`); an unknown `sub`
  whose email belongs to an account is refused (`google_email_taken`, also for a second Google account with that
  email): Google is never linked by email, the app does not verify emails, so anyone could have registered that
  address; otherwise it creates the account (`GoogleName`: the Google name cut to whole graphemes of at most 30 code
  points, `AccountRules::NAME_MAX` of `AccountRules::name()`, else (empty, or not a string in Google's answer) the
  email local part; `password` NULL). Refusals (`App\Enums\GoogleSignInRefusal`) and cancels go to
  `/login?error=google_cancelled|google_failed|google_unverified|google_email_taken`; success always lands on `/` (a
  `next` is not carried) and sets the remember cookie. Only Google's `error=access_denied` is a cancel
  (`google_cancelled`, `link_cancelled`, `cancelled`); any other `error` value ends in the failed code of the mode
  (`google_failed`, `link_failed`, `failed`) and is `report()`ed as a `RuntimeException` naming the value
  (`GoogleController::googleError`). The redirect of a signed-in player who goes to Google stores
  `auth.google_started_by` (the user id; a signed-out or guest redirect forgets it); the callback pulls it in every
  outcome, and a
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
  requests"), and a Google-only account's credential is the Google session itself. A signed-out or guest sign-in sends
  no `prompt`. Google tokens are never stored.
  `User::getAuthPassword()` returns `''` for a NULL password: the session guard refuses a remember cookie for a user
  whose password is not a string. `app.blade.php` writes `<meta name="google-enabled" content="1|0">`, never a key.
  `App\Auth\E2eGoogleProvider` (registered only when `app()->isLocal()`) reads a code `e2e:<base64url JSON of a Google
  profile>` itself only for an `@e2e.test` email with a `sub` starting `e2e-` (`E2eGoogleProvider::SUB_PREFIX`) and
  passes everything else to Google.
- `src/app/Friends/`: `FriendGraph` (`send()`, `accept()`, `decline()`, `cancel()`, `remove()`, `friends()`,
  `requests()`, `incomingCount()`). `friend_requests` holds pending requests only: accept, decline and cancel delete
  the row; accept, and a send to a player who has a request pending to the sender (it accepts that request), create
  the `friendships` row and delete every request between the two in either direction. Changes that depend on what
  the pair already has lock both `users` rows first, in id order. The database refuses a second friendship row for a
  pair in either direction (unique `user_one_id, user_two_id` plus `CHECK (user_one_id < user_two_id)`), a request to
  yourself (`CHECK`) and a second request from the same sender to the same receiver (unique). A new request notifies
  the receiver (`FriendRequest`); an accept and an accepting send notify the original sender (`FriendAccepted`), never
  the player who answered; decline, cancel and remove send no notification. Accept, an accepting send, decline and
  cancel keep the receiver's `FriendRequest` row of that request and close it with an outcome (`Notifier::close()`,
  keyed by `request_id`: `accepted`, `declined` or `cancelled`), only when the request was found. Flood guard: before a
  new request notifies, `send()` deletes the receiver's earlier `FriendRequest` rows from that sender
  (`Notifier::forget()`, keyed by `user_id`). Each goes through `Notifier`, after the `friend_requests` and
  `friendships` writes, inside the same transaction, under the `users` locks already held (the notified player is one of
  the two locked rows); a refused or rolled back write
  leaves no row. When `accept()` or `decline()` finds no such request, `FriendRequestController` closes the caller's
  own row of that `request_id` that has no outcome as `gone`, then answers the 404. Every change also sends
  `FriendsChanged` to both players after the commit: `sent`, `accepted` (accept and accepting send), `declined`,
  `cancelled`, and `removed` (`request_id` null, only when the friendship row was deleted). `FriendGraph` takes
  `Notifier` in its constructor.
- `src/app/Versus/`: versus mode (1v1 battles over the classic match). Two lock orders, which cannot cycle because
  they never share a first lock: paths that lock `users` rows (the invite actions of `VersusService`,
  `AccountDeleter` through `VersusService::leave()`, `GameService::start()`) take the `users` rows in ascending id,
  then the invite, then the duel, then the plays; battle paths (`VersusService::forfeitDuel()`, `DuelReferee`,
  the jobs, `GameService` actions on a duel play) take the duel, then the plays, and never a `users` row.
  - `VersusService`: `challenge(User, string $player, ?Duel $rematchOf)` (`$player`: digits only is a player id,
    anything else an account email, trimmed; a Rematch passes the duel it follows), `accept()`, `decline()`,
    `cancel()`, `expireInvite(int)` (the job's body), `forfeit(User)`, `forfeitDuel()`, `leave(User)` (called by
    `AccountDeleter`), `heartbeat(User)`, `activeDuelOf()`, `pendingInviteOf()`, `current(User)` (the open invite and
    the active duel, an overdue invite expired and a passed deadline applied first). A refusal is a `VersusException`
    returned out of the transaction and thrown after the commit, so what the request settled on the way (an invite
    found overdue, expired by `settleOverdueInvites()`) is kept. `challenge()` refuses, in this order and under the
    users' row locks: unknown, deleted or guest player (404), yourself (422), the challenger in a battle, the
    challenger with a
    pending invite (sent or received), the invited player in a battle, with a pending invite, offline (presence not
    `true`: false and unknown both refuse); no invite and no notification on a refusal. A new invite lives
    `invite_seconds`, creates the invited player's `Invite` notification in the same transaction and queues
    `ExpireInvite`. `accept()` creates the duel (`GameService::createDuel()`, `status` Active, `started_at`, both
    `*_seen_at` now), one `CheckHeartbeat` per player and tells both players; accept, decline and cancel on an invite
    that is not pending or is past `expires_at` (it expires on the spot) answer 409 "This challenge is no longer open.".
  - `DuelReferee`: the rules of a running duel; every method that changes a duel locks its row and does nothing when
    the duel is no longer active, so a late job or a second call is harmless. `afterPlay(Duel, Play, array $before)`
    (called by `GameService` after every change of a duel play): nothing when the play's progress (total, finished,
    each round's score and completion) is the same, so a Longest Word letter tap sends no event; the first Full Time
    sets `finish_deadline_at` (`finish_seconds` from now) and queues `DeclareAtDeadline`; both plays finished declares
    `Completed`; otherwise both players are told. `declare(Duel, DuelEndReason, User|int|null $forfeiter)`: once, under
    the lock; every unfinished play finishes with the score it has; `Forfeit` and `Disconnect` give the win to the other
    player and store `forfeited_by` whatever the totals; `Abandoned` has no winner; otherwise the higher total wins and
    equal totals leave `winner_id` null. `settle(Duel)` applies passed deadlines (finish deadline, reconnect windows),
    read by `GET /api/versus/current*` and `/duels/{duel}` and by `GameService::refresh()`, so a stopped queue never
    shows a stale battle. Presence: `isAway()` (socket gone, or no heartbeat for `heartbeat_timeout_seconds`; unknown
    presence leaves it to the heartbeat), `markAway()` (sets `*_away_until` = `reconnect_seconds` from the drop, or from
    the end of the heartbeat timeout; a window already set never moves; queues `ForfeitIfAway`), `markBack()`,
    `checkPresence()`, `checkHeartbeat()`, `clearIfBack()` (after a heartbeat of an away player), `sweep()`. At the end
    of a reconnect window the player who is still away forfeits (`Disconnect`), unless the other one is away too: then
    the duel is `Abandoned`. The player's Longest Word clock is the play's own and keeps running while they are away.
  - `DuelState::for(Duel, int $viewerId)`: `id`, `game_id` (the viewer's own play), `status`, `started_at_ms`,
    `finish_deadline_at_ms`, `finished_at_ms`, `me` and `opponent` (`id`, `name`, `total`, `finished`,
    `away_until_ms`, `rounds` keyed by API round key with `score`, `max`, `completed`) and `result` (null while
    active; `outcome`, `reason`, `winner_id`, `forfeited_by`). `InviteState::for(DuelInvite, int $viewerId)`: `id`,
    `status`, `role` (`challenger`|`opponent`), `challenger` and `opponent` (`id`, `name`), `expires_at_ms`, `duel_id`.
    HTTP answers add `now` (server epoch ms); events carry none. `Outcome::for(Duel, int $userId)` (`win`, `loss`,
    `draw`, `forfeit`, `abandoned`): abandoned first, then `forfeited_by` is the player (a Forfeit, a reconnect timeout
    and an account deletion all count as `forfeit`), then won, then draw (`winner_id` null), else loss.
  - `VersusStats` (reads only): `totals(User)` (`played`, `won`, `drawn`, `lost`, `points` over the player's finished,
    non-abandoned battles; `MeVersusStatsController` and `MeStatsController` use it), `headToHead(User, int $opponentId)`
    (`played`, `won`, `drawn`, `lost`, no `points`: the same tally over the battles between the two players, either one
    the challenger; `FriendController::stats()` uses it) and `form(User, int $limit = 5)` (the `Outcome` values of the
    newest of those battles, newest finished first).
  - `Presence` (`isOnline(int $userId): ?bool`: true some socket is subscribed to `private-users.{id}`, false none, null
    unknown) with `ReverbPresence` (pulls the Reverb server's channel API, `GET /channels/private-users.{id}`,
    `occupied`; an unreadable answer or an unreachable server is null, never false), bound in `AppServiceProvider`.
    Tests bind `Tests\Support\FakePresence` in `TestCase::setUp()` (`$this->presence`: everybody offline until
    `online()`, `offline()` or `unknown()` says otherwise). `PresenceListener` (registered in
    `AppServiceProvider::boot()` on `Laravel\Reverb\Events\ChannelCreated` and `ChannelRemoved`, so it runs inside the
    `reverb:start` process): a `private-users.{id}` channel of a player in an active battle queues `CheckPresence`
    `drop_check_seconds` later; it only writes a queued job and never throws into the websocket server. The
    `CommandStarting` listener of `reverb:start` queues `SweepActiveDuels` `restart_check_seconds` later.
  - `VersusException` (`{message, reason?}` JSON with its status, like `RoundActionException`; `reason` `battle`, `busy`
    or `offline` on the three refusals about the invited player).
- `src/app/Jobs/Versus/` (all queued; a delayed job may run before its stored deadline (whole seconds), so the ones
  with a deadline re-read their row and, when it is not reached, `release()` themselves for the seconds left, the
  release-before-deadline rule; `$tries = 5` because a release counts as an attempt and the property wins over the
  worker's `--tries=3`): `ExpireInvite(inviteId)`
  (delay `expires_at`; expires a pending invite), `DeclareAtDeadline(duelId)` (delay `finish_deadline_at`; declares
  `Deadline`, the unfinished play keeps its score so far), `ForfeitIfAway(duelId, userId)` (delay `*_away_until`; the
  player is back, forfeits or the duel is abandoned), `CheckPresence(userId, droppedAtMs)` (pulls presence, then
  `markAway` from the drop or `markBack`), `CheckHeartbeat(duelId, userId)` (one per player per battle, first run
  `heartbeat_timeout_seconds` after the start; marks the player away `heartbeat_timeout_seconds` after the last beat and
  releases itself until the next check; `$tries = 0` (unlimited) with `$maxExceptions = 3`), `SweepActiveDuels`
  (`CheckPresence` for both players of every active duel). A job whose invite or duel is settled does nothing.
- `src/config/versus.php` (read only through `config('versus.*')`; every value a whole number of seconds, stored
  deadlines are whole seconds): `invite_seconds` 15, `finish_seconds` 120 (after the first Full Time),
  `reconnect_seconds` 30, `heartbeat_seconds` 3 (the client's interval, sent as `heartbeat_ms`),
  `heartbeat_timeout_seconds` 10, `drop_check_seconds` 3 (the wait after a dropped socket before presence is pulled, so
  a page reload is no disconnect; the 30 s are still counted from the drop, so the opponent's notice shows about 4 to
  5 s after it), `restart_check_seconds` 10.
- `src/app/Notifications/Notifier.php`: `send(User, NotificationType, array $data = [])` (row, prune to the player's
  newest 50, `NotificationCreated`, one transaction), `update(Notification, array $data)` (merges `data`, keeps
  `read_at`, `NotificationUpdated`), `close(User $user, NotificationType $type, string $key, int|string $value, string
  $outcome): int` (under the player's `users` row lock, merges `outcome` into the player's rows of that type whose
  `data->$key` equals the value and that have no outcome yet, keeps `read_at`, one `NotificationUpdated` per changed
  row, answers how many changed), `delete(User $user, string $id): bool` (one row of the player; false and no event
  when there is none), `deleteAll(User $user): int` (every row of the player; no event when there was none),
  `forget(User, NotificationType, string $key, int|string $value)` (deletes the player's rows of that type whose
  `data->$key` equals the value, under the player's `users` row lock, answers the count) and `markAllRead(User)`
  (every unread row of the player, no broadcast; called by `POST /api/notifications/read`). `delete()`, `deleteAll()`
  and a `forget()` that deleted rows send one `NotificationsDeleted` with the deleted ids and the unread count left.
  Rows are deleted only by the prune, `forget()`, `delete()`, `deleteAll()` and `AccountDeleter`.
  `NotificationType` (`src/app/Enums/`): `text($data, $names)` renders the text when the payload is built (never
  stored), `userIds($data)` names the users whose names it needs (loaded in one query, so a rename shows),
  `actions($data)` lists the action keys of the row and `link($data)` the route it leads to (or null); `data` holds
  scalars only; the client shows `text` as plain text. `actions()` and `link()`: `Test` none and null; `Invite`
  `accept`, `decline` while `data` has no `outcome` (missing or null), else none, and `/versus`; `FriendRequest` the
  same actions by the same rule, and `/friends?tab=requests`; `FriendAccepted` none, and `/friends`. A new type: a
  case, its `text()`, `userIds()`, `actions()` and `link()`, a Unit test, and for each action a runner in
  `resources/js/notifications/actions.ts`; the bell and its list name no type. Types: `Test`, `Invite` (`data`:
  `invite_id`, `challenger_id`, `outcome`: null while the invite is open, then `accepted`, `declined`, `expired` or
  `withdrawn`; the text is "<name> challenged you." plus " Accepted.", " Declined.", " Expired." or " Withdrawn.", the
  name read at payload time and `User::DELETED_NAME` when the account is gone), `FriendRequest` (`data`: `request_id`,
  `user_id` the sender, and `outcome` only once answered; "<name> sent you a friend request." plus, by `outcome`,
  `accepted` " Accepted.", `declined` " Declined.", `cancelled` " Request cancelled.", `gone` " No longer pending."),
  `FriendAccepted` (`data`: `request_id`, `user_id` the player who accepted; "<name> accepted your friend
  request."); both friend types read the name at payload time and show
  `User::DELETED_NAME` when the account is gone. `VersusService` sends one `Invite`
  entry per delivered invite (a Rematch too, none for a refused challenge), stores its id in
  `duel_invites.notification_id`, and calls `Notifier::update()` with the outcome when the invite is answered,
  withdrawn, expires or its challenger deletes the account (nothing when the entry was pruned or the player deleted
  it). `Notification::payload()` and `payloads()` give `id`, `type`, `text`, `data`, `actions` (a list of strings),
  `link` (string or null), `created_at`, `read_at`.
- `src/app/Events/Realtime/`: `UserEvent` (abstract: `ShouldBroadcast`, `ShouldDispatchAfterCommit`, private channel
  `users.{userId}`, abstract `broadcastWith()`), `NotificationCreated` (`notification.created`),
  `NotificationUpdated` (`notification.updated`), `NotificationsDeleted` (`notification.deleted`,
  `{ids: list<string>, unread: int}`: the player's other tabs and devices drop those rows; sent by `Notifier`),
  `FriendsChanged` (`friends.changed`, `{change: 'sent'|'accepted'|'declined'|'cancelled'|'removed', request_id:
  int|null}`: sent by `FriendGraph` to both players), `VersusInviteChanged` (`versus.invite`: the invite as the
  recipient sees it, `InviteState`, sent to both players after every change: created, accepted, declined, withdrawn,
  expired) and `VersusDuelChanged` (`versus.duel`: `DuelState` for the recipient, sent to both players when the battle
  starts, a score or a round's completion changes, the finish deadline starts, a player goes away or comes back and
  the result is declared; broadcast from `DuelReferee::broadcast()` and `VersusService`, after the commit and from
  fresh rows, so a player anonymised in the same transaction reads as "Deleted player"), `SessionsEnded` (`session.ended`, empty payload; sent by
  `AccountController` through `defer()` after "log out other devices" and a password change, so after the response; `AppShell` answers
  it with `auth.checkSession()`, an authenticated `GET /api/me/stats` whose 401 the interceptor in `app.ts` turns
  into the login page, so a device whose session ended leaves the channel at once while the one that made the
  change stays). `src/routes/channels.php` authorises `users.{id}` for that user
  only, and never for a guest; `POST /broadcasting/auth` is Laravel's, so `routes/web.php`'s catch-all excludes
  `broadcasting/`.
  `src/config/reverb.php` allows only the `APP_URL` host as origin (none when `APP_URL` has no host). `phpunit.xml` pins `BROADCAST_CONNECTION=null` and
  `QUEUE_CONNECTION=sync`: Pest needs no websocket server. Delayed jobs run 1 to 2 s after they are due (whole-second
  `available_at`, `--sleep=1`); check one with `Artisan::queue(...)->delay(...)`, not a tinker closure.
- `src/app/Http/`: `Controllers/Api/` (auth, `GuestController`, `AccountController`, games, one controller per game, `ReportController` for
  "Report a problem", leaderboard, my games, my stats, `SingleGameController`, `FriendController`,
  `FriendRequestController`, `NotificationController`, `RealtimePingController`, `VersusController`,
  `VersusInviteController`, `MyVersusController`, `MeVersusStatsController`, `DevVersusController`,
  `DevConnectionsController`, `DevStepsController`), `Requests/Game/` (`CheckWordRequest`, #115: `word`, required string, 1 to 12 letters A to
  Z in either case, else 422 on `word`),
  `Requests/Versus/` (`ChallengeRequest`: `player`, required string, at most 255; `VersusHistoryRequest`: optional
  `opponent`, a positive integer), `Requests/Account/`
  (`AccountRules` holds the name, email and password rules that `RegisterRequest` shares (name at most 30 characters);
  the name "Deleted player" is refused in any letter case, 422 on `name`, and an email `deleted-<digits>@e2e.test` in any letter case, 422 on
  `email`), `Requests/Friends/`, `Resources/GameResource` (the whole game as the player may see it; `mode` `match`, `single` or `versus`, `max`
  and each round's `max` from `maxFor()`, so the sum of the rounds present; a play of a duel carries `versus`: the
  `DuelState` for its player), `Resources/PlayerResource` (another player: `id` and `name` only;
  every other player in a friends answer goes through it, never `UserResource`, which carries `email`),
  `Resources/FriendRequestResource`, `Policies/PlayPolicy`, `Middleware/EnsureAccount` and
  `Middleware/TouchGuestActivity` (Guests). The account endpoints (auth, accounts only, answer `{user}` with `id`,
  `name`, `email`, `has_password`, `guest`): `PUT /api/account/name` (10 a minute), `PUT /api/account/email` and
  `PUT /api/account/password` (current password required), `DELETE /api/account` (current password, 204, soft
  delete; the three share 5 tries a minute; an account without a password (Google only) sends no current password and
  needs a Google confirmation of the last 300 s instead, else 422 on `current_password` "Confirm with Google first.";
  a confirmation never replaces an existing password), `POST /api/account/logout-other-devices` (5 a minute),
  `GET /api/account/google` (`{"linked": bool}`) and `POST /api/account/google-link` (`LinkGoogleRequest`, 404 when
  Google sign-in is off; the current password, a wrong or missing one 422 on `current_password`; 422 on `google`
  "This account is already linked to Google."; 204 marks `GoogleLink`, then the SPA goes to `/auth/google/redirect`;
  shares the 5 tries a minute of the three password-gated actions). A password change and "log out other devices"
  delete the player's other `sessions` rows and rotate `remember_token`. `GET /api/leaderboard` rows carry `is_me` (true on the
  caller's rows); `GET /api/me/stats` (auth) returns, in this order, `played`, `best`, `average` of the caller's
  finished matches (`best`/`average` null when none), `per_game` (the five round keys, each `{played, guesses,
  accepted, accuracy}` over the caller's finished matches and finished single plays; every `guesses` row counts, a
  Quickfire skip is a wrong answer; `accuracy` null without a guess), `histogram` (the caller's finished match totals,
  always 14 buckets `{from, to, count}`: `{-10,-1}`, `{0,9}` to `{110,119}`, `{120,120}`; a stored total above 120
  counts in the last), `percentile` (the share, in whole percent, of the players with a finished match, soft deleted
  accounts and guests left out, whose best match is below the caller's best; a tie is not below; null without a
  finished match, and for a guest also while no account has one),
  `points` (the sum of the caller's finished match totals, 0 without one), `versus` (`played`, `won`, `drawn`, `lost`,
  `win_rate`, `points`: `VersusStats::totals()` over finished, non-abandoned battles, with `win_rate`, the battles won
  in whole percent, null without a battle), `games` (the five round keys, each `{plays, best, average, max}`:
  `PlayerStats::games()`, finished matches only; `max` is the maximum of a new round) and `form`
  (`VersusStats::form()`: up to 5 of `win`, `loss`, `draw`, `forfeit`, the newest battle first).
  `/api/leaderboard` and `/api/me/games` count matches only, and so does every value of `/api/me/stats` except
  `per_game` (matches and single plays), `versus` and `form` (battles). `/api/leaderboard` lists `ranked` plays only.
  The `max` of a row of `/api/leaderboard` and `/api/me/games` is that play's `Rounds::maxOf()`; a `/api/me/games` row
  also carries `rounds_max`: the five round keys, each the `maxFor()` of the play's round, else the game's `max()`.
- Local only: `GET /api/dev/connections` (auth; 404 unless `app()->isLocal()`) answers
  `{data: [{game_id, title, pairs: [[left text, right text], …]}]}` for the caller's 10 newest plays (any mode) that
  have a Connections round, the pairs in solution order, so a browser test can link a generated puzzle.
- Local only: `GET /api/dev/steps` (auth; 404 unless `app()->isLocal()`) answers `{data: [{game_id, key, clue}]}` for
  the caller's 10 newest plays (any mode) that have a Step by Step round, newest first: `key` is the puzzle's pack key
  (`puzzles.label`), `clue` its first clue. No solution, difficulty, tags, context or entity links. The smoke helper
  needs it because many generated puzzles share a first clue (#128).
- Longest Word check (#115; `auth:sanctum` alone, open to guests): `POST /api/games/{game}/longest-word/check`
  (`LongestWordController::check()`, `CheckWordRequest`, `Gate::authorize('play', $game)` so owner only, 403 for anyone
  else; `throttle:30,1,longest-word-check`: 30 a minute per player, the 31st is 429). Answers 200 with exactly the keys
  `ok` (bool) and `reason` (`board`, `list` or null). It is read only (`Rounds/LongestWordCheck`, above): it locks
  nothing and writes no `guesses` or `word_suggestions` row. Refusals: 422 on `word` (characters outside A to Z, more
  than 12 letters, empty), 409 "This battle is over." (declared battle), 409 "This game is finished. Start a new
  one.", 409 "The round is over." (not in the play phase, or past the lock window), 404 (no Longest Word round).
  Secrecy: the body never carries `Round::$secret` (`seed_word`, `best_word`), another word, a word count or a list
  (Pest asserts the body holds none of the play's secret values).
- Notifications (auth, accounts only): `GET /api/notifications` returns `{data: [the newest 50, newest first], unread}`,
  `POST /api/notifications/read` marks all the caller's read and returns the same shape,
  `DELETE /api/notifications/{id}` deletes one of the caller's rows (204; 404 `{"message":"Notification not found."}`
  for an unknown, foreign, already deleted or non-uuid id), `DELETE /api/notifications` deletes all of them (204, also
  on an empty list), `POST /api/realtime/ping` sends the caller a `Test` notification (202, 10 a minute). Deleting a
  notification changes nothing about the friend request or invite it is about.
- Versus (auth, `src/routes/api.php`; a battle is played through the game routes below, its play is a game; a refusal
  answers `{message, reason?}`; a visitor without a session gets 401, a guest 403):
  - `POST /api/versus/invites` (`{player}`: an account email or a player id; 201 `InviteState` and `now`; 404 "No
    player found." (unknown, deleted or a guest), 422 "You cannot challenge yourself.", 409 "You are in a battle.", 409 "You
    already have a challenge waiting.", 409 `reason` `battle` "<B> is in a battle.", `busy` "<B> is busy.", `offline`
    "<B> is offline."; `throttle:5,1,versus-invite`: 5 a minute per player, refused attempts count, 429 before the
    controller runs) and `POST /api/versus/duels/{duel}/rematch` (same refusals, 201; 403 for a third player, 404 "No
    player found." for a deleted opponent; a battle still running is refused as "You are in a battle."; stores
    `rematch_of_duel_id`; the same throttle prefix, so invites and Rematches share one counter).
  - `POST /api/versus/invites/{invite}/accept` (invited player only; 201 `{invite, duel, now}`), `/decline`
    (invited player only) and `/cancel` (challenger only) (200 `InviteState` and `now`); 403 "This action is
    unauthorized." for anyone else, 409 "This challenge is no longer open.", 404 for an unknown id.
  - `GET /api/versus/current` (`{invite, duel, now, heartbeat_ms}`: the pending invite sent or received, and the
    active duel; both null when none), `GET /api/versus/current/duel` (`DuelState` and `now`), `GET
    /api/versus/current/game` (`GameResource` of the caller's play), `POST /api/versus/current/forfeit` (`DuelState`
    and `now`); with no battle in progress the three answer 404 "No battle in progress."; a forfeit that meets a
    declared battle answers 409 "This battle is over.". `POST /api/versus/heartbeat`: 204 always, also with no battle,
    no throttle; it stores the beat and clears an away mark of a player whose socket is open.
  - `GET /api/versus/duels/{duel}` (the caller's own battle, running or finished: `DuelState` and `now` with `result`;
    403 for a third player).
  - `GET /api/me/versus` (the caller's finished battles, abandoned ones too, newest first, 10 a page: `id`,
    `opponent {id, name}`, `my_total`, `opponent_total`, `outcome`, `reason`, `finished_at`, `rounds` and `rounds_max`
    (both keyed by the five round keys: the caller's own score per round, 0 when missing, and the configured
    `Round::max()`, as `me.rounds.<key>.max` of `DuelState`; nothing per round of the opponent); `?opponent=<id>` (a
    positive integer, else 422 on `opponent`) lists only the battles between the caller and that player, either one the
    challenger; an unknown id or no battles gives an empty `data`; the page links keep the filter) and
    `GET /api/me/versus/stats` (`played`, `won`, `drawn`, `lost`, `points` over finished, non-abandoned battles; a
    forfeit and a reconnect timeout are a loss for the player who left). Versus plays never appear in `/api/me/games`
    or `/api/leaderboard`, and never count in the match values, `per_game` or `games` of `/api/me/stats`; its `versus`
    and `form` are theirs.
  - A play of a duel works through `GET /api/games/{game}`, `POST /api/games/{game}/finish` and the per-game actions
    for its owner only (`PlayPolicy`: the opponent gets 403); on a declared battle an action, a finish or a Longest Word
    check answers 409 "This battle is over.".
  - Local only: `POST /api/dev/versus/duels/{duel}/expire` (`{timer: "finish"|"away", user_id?}`; 404 unless
    `app()->isLocal()`, 403 for a third player, 422 for another timer or a `user_id` outside the battle, 409 "That timer is not set." when the battle has
    no such deadline): sets the stored deadline to now and runs the job's code (`DeclareAtDeadline` or `ForfeitIfAway`;
    for `away` without `user_id` the player who is marked away), so a local check does not wait 2 minutes or 30
    seconds; answers `DuelState` and `now`.
- Single plays (`SingleGameController`, `{key}` a round's API key, unknown key 404): `POST /api/single-games`
  (`{"game": key}`, 201 with the game, unknown key 422), `GET /api/single-games/{key}` (`game`, `max`, `played`,
  `best`, `average`, `in_progress`, `history`: the newest 20 finished single plays),
  `GET /api/single-games/{key}/current` (404 "No game in progress."), `GET /api/single-games/{key}/leaderboard`
  (top 20 `ranked` plays, the row keys of `/api/leaderboard`). The `max` of a `history` or leaderboard row is that
  play's
  `Rounds::maxOf()`; the top-level `max` is the game's configured maximum. Playing, finishing and reporting go through
  `/api/games/{game}` as in a match.
- Friends (auth, accounts only; other players only as `{id, name}`, except the numbers of `GET /api/friends/{user}/stats`):
  `GET /api/friends` (`{friends}`, by name),
  `DELETE /api/friends/{user}` (204; 404 `{"message":"Not a friend."}` for a non-friend or an unknown id),
  `GET /api/friends/{user}/stats` (#53; digits only; 200 `{friend, you, versus}`: `friend` is `{id, name, matches,
  singles}`, `you` is `{matches, singles}` for the caller, `matches` is `{played, best, average}` (`best` and
  `average` null without a finished match, `average` a float) and `singles` is the five round keys in play order, each
  `{max, best}` (`best` null without a finished single play of that game), both from `PlayerStats::matches()` and
  `singles()`; `versus` is `{played, won, drawn, lost}` from `VersusStats::headToHead()`, the caller's side. `friend`
  counts ranked plays only (a play made as a guest is shown to no other player), `you` counts every own play, as
  `/api/me/stats` does. 404 `{"message":"Not a friend."}`, the same body each time, for a player without a friendship
  row with the caller, an unknown id, the caller's own id and a soft deleted account; the body holds ids, names and
  numbers only, never an email, a round, a puzzle or a play),
  `GET /api/friends/requests` (`{incoming, outgoing}`, newest first), `GET /api/friends/requests/count`
  (`{incoming: n}`), `POST /api/friends/requests` (exactly one of `email` (trimmed, case-insensitive) or `user_id`;
  10 a minute per player; 201 `{request}` pending outgoing, or 200 `{request}` with status `accepted` and direction
  `incoming` when it accepted the other player's pending request; 422 under `player`: "No player matches that email
  or id.", "You cannot add yourself.", "You are already friends.", "A request is already pending."),
  `POST /api/friends/requests/{id}/accept` and `/decline` (receiver only, 200 `{request}` with status `accepted` or
  `declined`), `DELETE /api/friends/requests/{id}` (sender only, 204). A request item is `{id, status, direction,
  created_at, user}`. A request that is not the caller's, unknown or already handled answers 404
  `{"message":"Request not found."}`, the same body each time.
- `src/app/Puzzles/`: one schema per game (`links()`: the solution's entities and the context;
  `ConnectionsSchema::PAIRS` 8, like `game.connections.pairs`; `PuzzleSchema::maxDifficulty()` 3, `ConnectionsSchema` 5),
  `PuzzleValidator` (runs on `Puzzle` saving; the schema rules only for a new puzzle or changed content or solution,
  so a stored 10-pair puzzle can still be retired; on every save `difficulty` null or 1 to its game's
  `maxDifficulty()`, `tags` null or a list of distinct QIDs, `context_id` and `category`, `category` allowed on
  Connections only), `PuzzleTags` (`sync()`: brings the `tag` rows of `puzzle_entities` in line
  with `puzzles.tags` and the entities that exist now; needed because `db:seed` syncs the pack before the catalogue.
  `Puzzle::syncEntities()` writes the same rows when a puzzle's solution, context or tags change; a QID with no entity
  gives no row), `PuzzleLockedException`.
- `src/app/Support/`: `TextNormalizer` (norm, lexiconWord) and `AnswerMatcher` (lev, near, isName, hasKeys). Their
  expected values in `src/tests/Fixtures/matching.json` come from running the original JavaScript in Node.
- `src/database/content/`: the content pack (seven hand-written JSON files and the generated `quickfire-generated.json`;
  `associations.json` holds only the verified puzzles of the off-pitch trivia batch 2 (#122) and the 40 of batch 3
  (#143), hand-written, 2 sources per column, none generated; `README.md`; `drafts/` that `content:sync` never reads;
  `drafts/step-by-step-{players,teams}.json`: hand-written Step by Step puzzles waiting for a tier 1 or 2 source) and
  `step-by-step-generated.json` (generated, not part of the pack: `content:sync` neither reads nor validates it).
- `src/database/catalogue/`: the catalogue snapshot: Wikidata (`nations`, `stadiums`, `clubs`, `people`,
  `national_teams`, `competitions`, `editions`, `team_names`, `names` `.jsonl`, `team-name-links.json`), `openfootball/`
  and `martj42/` (`matches`, `goals`, `shootouts`, `squads`, `team_names` `.jsonl` as each source has them),
  `review.jsonl` (names and facts a person must look at), `identity-overrides.jsonl` (hand-reviewed),
  `sitelinks.jsonl` (Wikidata: `qid`, `sitelinks`, the popularity signal of the Quickfire difficulty; read only by `content:generate-quickfire`,
  `catalogue:sync` neither loads nor fingerprints it), `README.md`. Each line of the
  seven Wikidata entity files carries `sitelinks` too (`catalogue:sync` reads it into `entities.sitelinks`, the
  popularity signal of the Connections and Step by Step generators). One `catalogue:fetch` query run feeds both, but the
  committed files can differ until the next `catalogue:fetch --source=wikidata`: their counts come from different fetch
  dates.
- `src/database/seeders/`: `ContentPackSeeder`, then `CatalogueSeeder`, then
  `ConnectionsGeneratorSeeder`, then `LexiconSeeder`, then `StepByStepGeneratedSeeder`, then `ScopeSeeder` (run by
  `db:seed`: the `content:sync` pack sync, the `catalogue:sync` sync (skipped when unchanged), the
  Connections generator, `EntityLexicon::derive()`, the sync of the generated Step by Step file (`StepByStepSync`; a
  file or database error stops the seed before any of its puzzles is written) and `ScopeResolver::resolve()`, all
  always), `PrototypeContentSeeder` (from `data/prototype.json`, the first 8 pairs of each Connections set, no category;
  only the Pest fixture behind `seedContent()`), `PlaytestUserSeeder` (a local test account for browser checks; not run
  by `db:seed`).
- `src/tests/`: `TestCase` fakes every HTTP request (`Http::preventStrayRequests()`) and `Sleep`, points
  `content.generated_path` at `tests/Fixtures/generated/empty` (no test syncs the committed generated Step by Step file)
  and points `content.catalogue_path` at `tests/Fixtures/catalogue/empty`: no test reaches Wikidata or waits. Fetch
  tests serve the recorded answers in `tests/Fixtures/catalogue/wikidata/`, `openfootball/` and `martj42/`. `lexicon/`
  is `snapshot/valid` plus four people with a spell at Arsenal, one whose only club played in no competition and a
  `names.jsonl` line (`tests/Feature/Lexicon/EntityLexiconTest.php`). A test that needs the live pack but no generated
  item points `content.path` at `ContentPackFixture::liveWithoutGenerated()`.
- `deploy/`: `server-deploy.sh` (the deploy, run on the server by the runners and by `deploy.sh`; `--dry-run` prints
  the state), `deploy.sh` (manual deploy over SSH), `runner-setup.sh` (registers a self-hosted runner as a systemd
  service), `server-setup.sh`, `traefik-setup.sh` with `traefik/`, `staging-tailscale.sh` (once per server),
  `tests/` (`run.sh`, `compose.yml`, `deploy-test.dockerfile`, bats files, `helpers.bash`,
  `step-lookup.test.mjs`: `node --test` of
  `src/e2e/step-lookup.mjs` over the committed Step by Step files), `env-keys.sh` (adds the
  missing `BROADCAST_CONNECTION` and `REVERB_*` keys to an env file, generates the Reverb app id, key and secret once,
  rewrites `BROADCAST_CONNECTION=log` to `reverb`, prints no value; `init.sh` runs it on `src/.env`). The deploy
  writes `docker/labels/traefik.reverb.labels` (only `/app/` goes to `reverb`), sets the `REVERB_*` connection keys,
  restarts `php nginx reverb queue scheduler`, waits for `reverb`, `queue` and `scheduler` to be healthy and checks a
  websocket handshake (101) through Traefik. How to deploy and set up a runner: README "Deploy", "Realtime".
- Compose services `reverb` (`reverb:start`, port 8080 in the network, `/app/` routed by its own Traefik router),
  `queue` (`queue:work --sleep=1 --tries=3 --max-time=3600 --force`; `--force` keeps it running in maintenance mode) and
  `scheduler` (#51; `schedule:work`, healthcheck `pgrep -f schedule:work`: the daily `guests:prune` of
  `src/routes/console.php`). Issue stacks (`stack-laravel.sh` of the shared issue skill) start `reverb` and `queue` too, with
  Reverb on `127.0.0.1:<port>+30000`; they don't start `scheduler`.
- `.github/workflows/`: `deploy-on-staging.yml` (push to `main`, `[self-hosted, staging]`) and
  `deploy-on-production.yml` (`release: published`, `[self-hosted, production]`); `.github/actionlint.yaml` names
  the runner labels.
- `src/app/Seo/`: `SitePages` (the paths of the Vue router the server knows and the head of each: `find($path)`
  returns a `SeoPage` or null for an unknown path, in any letter case like the router but a game key only as
  written (`/PLAY` 200, `/games/Quickfire` 404), with the lowercase path as canonical; `knownPaths()`, every path
  `find()` knows, concrete (`/versus/123`, `/friends/123`, `/dev/kit` local only); `indexable()`, the sitemap's paths: `/`, `/games/<key>` for the
  five keys, `/privacy`, `/terms`; `games()`, `GameTexts::all()`; `gameKey($path)`, the key when the path is a game's
  own page (`/games/<key>`, matched as `find()` does, slashes at either end ignored), else null (its play and
  leaderboard pages too); `url($path)`, `https://<host of APP_URL><path>`; `notFound()`). Public pages are indexable;
  `/login`, `/register`, `/account`, `/play`, `/games`, `/games/<key>/play`, `/games/<key>/leaderboard`,
  `/leaderboard`, `/stats`, `/history` (the router redirects it to `/stats`), `/friends`, `/versus`, `/versus/play`,
  `/versus/history`, `/versus/<digits>` and `/friends/<digits>` (no database lookup) and `/dev/kit` (local only) are known but noindex.
  `SeoPage` (readonly: `title`, `description`, `url`, `image`, `indexable`, `jsonLd`), built from config, constants
  and `games.json` only, never a model. A new router path needs an entry here and a new game one in `games.json`:
  `tests/Feature/Seo/DriftTest.php` reads `router.ts` and fails when one of its paths is unknown here or a path of
  `knownPaths()` is missing from it, when the games differ from the round handlers' keys, and when `stores/game.ts`
  does not import `games.json` or has a `description:` string of its own.
- `src/routes/web.php`: the Google routes, `/robots.txt` and `/sitemap.xml` (`CrawlerController`), then the SPA
  catch-all (`SpaController`, same `where` as before, name `spa`): a path `SitePages` knows answers 200, any other 404
  with the same shell (the SPA still renders); a page that is not indexable and the 404 add `X-Robots-Tag: noindex`.
  For a visitor (`$request->user()` null; a guest is a user) it renders a public page inside the app element (#64):
  `public.home` at `/`, `public.game` at `/games/<key>` (`gameKey()`). A guest, an account, every other path and the
  404 get the empty shell.
  The two crawler routes run `withoutMiddleware` of `EncryptCookies`, `AddQueuedCookiesToResponse`, `StartSession`,
  `ShareErrorsFromSession` and `PreventRequestForgery`: no cookie, no `sessions` row (they were static files).
  `CrawlerController`: in production robots.txt is `User-agent: *`, an empty `Disallow:` and
  `Sitemap: https://<host>/sitemap.xml`, and the sitemap is `application/xml` with the indexable URLs; in any other
  environment robots.txt is `Disallow: /` and the sitemap 404. There is no `src/public/robots.txt`: nginx serves a
  file in `src/public` before Laravel. `Http/Middleware/NoIndexOutsideProduction` (prepended to the global middleware
  in `src/bootstrap/app.php`) sets `X-Robots-Tag: noindex` on every response outside production, 404s, API, `/up` and
  the maintenance 503 included; static files nginx serves itself carry no header.
- `src/resources/views/public/` (#64): `home.blade.php` (h1, `SitePages::HOME_DESCRIPTION`, Play to `/play`, Log in,
  Register, the five games with their texts and links to their pages), `game.blade.php` (brand link to `/`, the
  game's title as h1 and its text, Play to `/games/<key>/play`, Log in, Register, links to the other four games) and
  `legal.blade.php` (Privacy policy, Terms of service; included by both). The root is
  `<main class="pub floodlit" data-public>`, a direct child of `#app` (`app.ts` looks for it); plain `<a href>` links,
  no script or form, static texts only, never a model: they read without JavaScript
  (`tests/Feature/PublicPagesTest.php`, whose game texts are a literal copy of the artifact's).
- `src/resources/views/app.blade.php`: the page shell (`viewport-fit=cover`, `theme-color`, the manifest
  `src/public/manifest.webmanifest` with `src/public/icons/`; `<div id="app">` is empty unless `SpaController` passes
  the public view `$public` with its `games` (and `key`, `game`)), the head from `partials/seo.blade.php` (`$seo`, the
  only view data of the head: title and description on every page; on an indexable page the canonical, Open Graph with
  `og:image` `https://<host>/images/og-card.png` 1200 x 630, the Twitter card `summary_large_image`, and on `/` one
  `WebSite` JSON-LD script; on any other page `<meta name="robots" content="noindex">`), the `reverb-key` meta (the public app key; none
  without it) and `reverb-port` meta (from `REVERB_CLIENT_PORT`, when set; the secret is never rendered) and the
  `dev-kit` meta, written only when `app()->isLocal()`. The head starts, right after `<meta charset>`, with the
  temporary #77 diagnostic reporter (an inline classic script; removed in step 3 (PR C) of #77 with its tests): on every
  page load it sends snapshots at 3 s and 8 s, and at 17 s when the page had not mounted by 8 s, as `GET /__diag?r=<id>&s=<1|2|3>&v=<img|fetch>&i=<part>&n=<parts>&d=<base64url
  JSON chunk>` (both transports without a `Referer`, so the page's query string stays out of the log; the image transport
  only where `img.referrerPolicy` exists (Safari 14 and later), the fetch transport always; a mounted iOS page also
  re-fetches each entry asset once from the cache at 3 s (it downloads what the cache lacks), reported at 8 s; a page not
  mounted at 8 s, whatever it was at 3 s, re-fetches each asset three ways, reported at 17 s: per asset `force-cache` first
  (4 s at most), then `no-store` and `no-store-q` together (4 s at most; their URLs differ), different assets in parallel,
  so everything has settled by about 16 s and `probes.pending` lists what has not; each probe's `hop` comes from the resource
  timing entry of its own fetch; the page's path, how far the page loaded, which of the site's own files and requests (same origin and
  `static.cloudflareinsights.com` only) loaded and their timing, error messages with every query string and fragment
  cut, the user agent, whether the app runs installed, the service worker and offline cache URLs, the names of cookies and
  localStorage keys; URLs cut to origin plus path; the stylesheets and style preloads of the site's own origin only, a sheet
  of another origin (an extension's, a third party's) only as the count `sheetsForeign`; a lone surrogate in a message becomes U+FFFD). Mounted means Vue's `#app[data-v-app]` or the server-rendered
  public page `#app > [data-public]`: a visitor's public page never mounts Vue and counts as mounted (#64). It reads no cookie value, no storage value except its own `footy-diag-last` report, and no csrf token. The last
  snapshot stays in localStorage `footy-diag-last` and goes out as `previous` of the next load's snapshot 1 only when it
  was not delivered: a stored snapshot is marked `sent: true` once every request of its send got a 204 (nginx's; no
  answer, a proxy's 502 or a load that ended first leave it unmarked), and the next load attaches no marked report; while a report is unsent
  (a fetch of the next load's snapshot 1 got no answer or one other than 204) it stays in storage as `previous` of the newer stored report,
  one level only, and goes out nested in the next snapshot 1 that gets through. A report is sent in at most 10 parts of
  6000 characters (the base64url text): over that it drops the bulky parts first, and when that is not enough it sends
  a minimal report (`truncated: true`, the id, snapshot, `mounted`, `marks`, `rtFull`, user agent, the first 5 errors and `assetCount`). The probes' own fetches carry no `Referer` either. The script raises the resource timing buffer to 1000 entries and reports `rtFull` (true when `resourcetimingbufferfull` fired, so entries were dropped). `/__diag` is only a sink: nginx
  answers it (below), it never reaches Laravel, the data lands in the nginx access log. `src/tests/Feature/PageShellTest.php` covers the head (the reporter first after the charset and before every
  `<link>`, no csrf token, cookie or storage value read, none on the 503 page).
  `src/resources/views/errors/503.blade.php`: the maintenance page ("The quiz is in development
  and coming soon."), standalone HTML without `@vite`, a form or session helpers; it inlines `tokens.css` and loads
  the two fonts from `src/public/fonts/`. It renders every HTML 503; `/api/*` gets 503 JSON.
- `src/public/fonts/`: byte copies of `barlow-latin-400-normal.woff2` and `barlow-condensed-latin-800-italic.woff2`
  from `@fontsource` for the 503 page (the card tool `e2e/tools/og-card.ts` reads the second too); outside the Vite
  build, so not in the font budget.
- Service worker (#63): `src/resources/sw/` holds the templates `sw.js` and `offline.html`. The `footy:service-worker`
  build plugin in `src/vite.config.ts` (`apply: 'build'`, `generateBundle`) emits `public/build/offline.html`
  (`__TOKENS__` replaced by `tokens.css`, the two fonts by their built `/build/assets/…` URLs) and `public/build/sw.js`
  (`VERSION`: the first 16 hex of a sha256 over the sorted file names of the bundle, the rendered `offline.html` and
  the `sw.js` template, so the same tree gives the same `VERSION` and any change to code, CSS, fonts or the offline
  screen a new one; `PRECACHE`: `/build/offline.html`, the built `barlow-latin-400-normal` and
  `barlow-condensed-latin-800-italic` woff2). URLs are written from the site root, not the build base (`ASSET_URL` on
  the servers). The build fails on a missing font asset or a `__PLACEHOLDER__` left in either file. The worker:
  install precaches `PRECACHE` into `footy-app-<VERSION>` and calls `skipWaiting()`; activate deletes every other
  cache and claims the open pages. Fetch: never handles a non-GET request, another origin or a path under `/api`,
  `/sanctum/`, `/broadcasting/`, `/up`, `/auth/` or `/app/` (Reverb); navigations go to the network first and get
  `offline.html` only when `fetch()` rejects (no network), so every server answer (503, 500, redirect) passes through
  and no cached HTML ever replaces one; the precached paths are served from the cache. It never writes to the cache
  after install and holds no app code, game state or answers. Offline screen texts: "You are offline", "Check your
  connection and try again.", "Try again" (reloads the page); standalone HTML like the 503 page, colours, sizes and
  fonts from the tokens only.
- `nginx/default.conf`: `location ~ ^/build/(sw\.js|offline\.html)$` serves the two files itself (`try_files $uri
  =404`, so a missing build never falls through to the SPA; not through Laravel, so maintenance mode never blocks a
  worker update) with `Cache-Control: no-cache` and `Service-Worker-Allowed: /` (the worker lives in `/build/`,
  registered with scope `/`). `location = /__diag` (temporary, #77, removed in step 3 (PR C)) answers 204 with
  `Cache-Control: no-store` and stores nothing; never Laravel. `nginx.dockerfile` copies the config into the image: a change needs the nginx image
  rebuilt (the deploy builds the images).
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
- `games.json` (#64): the five games in play order (`key`, `title`, `description`), the one source of their texts:
  `GAMES` in `stores/game.ts` is this list plus Full Time, and PHP reads it through `App\Game\GameTexts`.
- `app.ts` `boot()` (#64) installs the router and mounts. On a public page (`#app > [data-public]`) it first awaits
  `auth.load()`: without a user, or when that throws, it does neither, so the server page and its URL stay and no guest
  is made; with a user the app takes the page over. Keep that second case: `budget.spec.ts` "/ requests no motion-*.js"
  stubs `GET /api/auth/me` with a player while the server sees a visitor, and expects Home.
- `notifications/actions.ts`: what the buttons of a notification do, the only client file with notification type
  names; imported only by `stores/notifications.ts` and `components/NotificationsBell.vue`. `runners`, keyed
  `<type>:<action>` (`friend_request:accept`, `friend_request:decline`, `invite:accept`, `invite:decline`), each
  `{ label, run(n) }` with the labels "Accept" and "Decline"; `labels` is key to label; `run` answers an
  `ActionResult`: `done`, `gone` or `failed`. A friend request runs `useFriends().accept|decline` with
  `data.request_id`: success and a 404 (`gone`, no toast) read the badge count again, any other error toasts (the
  server's message, else "Could not answer the request. Try again.") and is `failed`. An invite runs
  `useVersus().accept|decline` with `data.invite_id`: 404 and 409 are `gone`, any other refusal `failed`; the versus
  store toasts the message.
- `pwa/` (#63): `installPrompt.ts` (in the entry: `app.ts` calls `captureInstallPrompt()` at start, because Chromium
  fires `beforeinstallprompt` once per page load, often before Home's or Account's chunk; it calls `preventDefault()`
  and keeps the event in `installPrompt`; `appinstalled` clears it and sets `installed`) and `register.ts`
  (`registerServiceWorker()`: `navigator.serviceWorker.register('/build/sw.js', { scope: '/', updateViaCache: 'none'
  })`, a failure ignored; a lazy chunk, imported dynamically from `app.ts` on `window` `load`, only when
  `import.meta.env.PROD` and `'serviceWorker' in navigator`: the dev server writes no `sw.js`).
- Routes: `/` Home, `/play` the match, `/games` (Games), `/games/:key` (a game's page), `/games/:key/leaderboard`,
  `/games/:key/play` (the single play; meta `match` like `/play`), `/leaderboard`, `/stats` (Stats), `/history`
  (redirects to `/stats`), `/account`, `/friends`, `/friends/:id(\d+)` (a friend's profile), `/versus` (challenge page), `/versus/play` (the battle: `Play`, meta
  `match` like `/play`), `/versus/history`, `/versus/:id(\d+)` (one finished battle) inside `layouts/AppShell.vue` (Versus has no nav entry:
  Home's Versus card, `data-testid="home-versus"`, leads to `/versus`; Account has none either: the top bar's account
  button, `data-testid="nav-account"`, leads to `/account`); a `:key` without a board goes to `/games` (a global `beforeEach`); `/login`,
  `/register`, `/privacy` and `/terms` outside it (the last two with meta `open`: everyone sees them, no redirect;
  none of the four creates a guest);
  `/dev/kit` only where the `dev-kit` meta exists (local), elsewhere the catch-all goes to `/`. The server answers
  a path the router lacks with 404 and the same shell (`App\Seo\SitePages`), so the catch-all still runs. A
  `router.afterEach` in `router.ts` sets `document.title` to "Footy Knowledge" once a navigation lands on a path other
  than the one the server rendered (`window.location.pathname` at load) and back to the server's title (read at load)
  when a navigation lands on that path again.
- Guests in the frontend (#51): `types.ts` `User` has `email: string | null` and `guest: boolean`;
  `auth.startGuest(): Promise<boolean>` (`stores/auth.ts`: the CSRF cookie, `POST /api/guest`, sets `user`; false on any
  error). The first `router.beforeEach`, after `auth.load()`: meta `open` passes; with no user, meta `guest` (Log in,
  Register) passes, route `home` or `game` with a path other than `window.location.pathname` is loaded from the server
  (`window.location.assign`, #64: the visitor's public page, no guest; the catch-all's redirect to `/` too; with equal
  paths, as on a shell the server answered at `/games/<unknown>`, the guard goes on, so no reload loop), meta `account`
  (`account`, `friends`, `friend`, `versus`, `versus-play`, `versus-history`, `versus-battle`) goes to `/login?next=…` and
  creates no guest, and any other navigation calls `startGuest()` (false, e.g. a 429: to Log in); a guest on meta
  `account` goes to `/register` and passes everywhere else, Log in and Register included; an account on meta `guest`
  goes to `/`. The 401 interceptor of `app.ts` reloads the page for a guest (its row is gone;
  the guard makes a new one). `router.ts`, `app.ts` and `stores/auth.ts` are in the entry closure: they import nothing
  more for guests.
- `pages/`: `Home` (Install app last, outside the loading and error branches, so an API error does not hide it; no
  Versus card for a guest), `Play` (the match on `/play`, the single play on `/games/:key/play`, the battle on
  `/versus/play`; a guest's score bug reads "Guest" and its MatchShell gets `guest`), `Games`, `GameDetail`,
  `Login` (a guest who logs in has the game store cleared, `useGame().clear()`, before the redirect), `Register`,
  `Privacy` and `Terms` (the public legal pages, each a `LegalPage` with sections; "Last updated"
  is set in the page and changes with every change of the text), `Leaderboard` (optional `game` prop: that game's
  single-play board), `Stats` (`/stats`, `data-testid="stats-page"`: three sections, always in the DOM in this order,
  each with its own loading skeleton and its own "Something went wrong" with "Try again" that reloads only that section.
  A guest (#51) gets the page too, without the battle parts: no `versus-section`, no `stats-versus` and `stats-form`
  block, and no `GET /api/me/versus` (403 for a guest).
  `stats-overview` ("Overview"): `StatsOverview` from `GET /api/me/stats`, read once on mount. `versus-section`
  ("Versus"): "All battles" (`all-battles`, to `/versus/history`) and the first page of `GET /api/me/versus`, at most 10
  `versus-row`s as on `VersusHistory`, each with `RoundPoints`; "No battles yet."; no pager. `solo-section` ("Solo
  games"): the finished matches of `GET /api/me/games`, one `game-card` each with `game-score` and `RoundPoints`, "No
  finished games yet.", Newer and Older when there is more than one page; a page change keeps the cards until the
  answer), `Account`
  (the Profile card shows the Player id, `data-testid="account-id"`; Install app, full width, right above Log out), `Friends` (sub tabs Friends and Requests;
  each friend row's name block (name and "Player id N") is the link `friend-link` to `/friends/<id>`, at least 48 px
  high, and it has three icon buttons, labelled "Battle <name>" (`Swords`: `versus.challenge()` with the friend's
  id, so the refusals are those of `/versus`, shown under that row as `data-testid="battle-error"`; the player stays on
  `/friends` and the shell's invite banner shows the outgoing invite), "Battle history with <name>" (goes to
  `/versus/history?opponent=<id>`) and "Remove <name>" (`Trash2`, red; the same confirm as before);
  Requests has Incoming with Accept and Decline, Outgoing with Cancel and the "Email or player id" form: digits only
  are sent as `user_id`, anything else as `email`; `?tab=requests` selects Requests, on mount and on a change of the
  query, and a tab chosen by hand while the query is set replaces the URL with `/friends`; the lists are live: on
  `friends.changed` and on every join of the player's channel (not the call `onUserSubscribed` makes at once on a
  channel joined already, skipped by a microtask flag, so a real join during the first read reads once more) the page
  reads friends and requests again without a skeleton (tab, form, busy rows and a Battle refusal stay) and sets the
  badge from Incoming; one read at a time, calls during it read once more; an answer asked for before the player's
  own accept, decline, cancel, send or remove is dropped and read again; a failed read keeps the lists, and after a
  failed first read a later one that succeeds replaces "Something went wrong" with them; an Accept or Decline whose
  row a live read already took away still toasts (an Accept adds the friend) and lowers the badge no second time),
  `FriendProfile` (#53, `/friends/:id(\d+)`, prop `id`, `data-testid="friend-profile"`: `GET /api/friends/{id}/stats`
  once and again on a change of the id, the newest answer wins; always first `back-to-friends` ("Back to Friends", to
  `/friends`); loading `loading`; a 404 shows `friend-missing` "This player is not in your friends." and nothing else
  but the back link; any other error shows "Something went wrong" with "Try again"; loaded: the friend's name as the
  heading and one table `friend-stats` with the columns "You" and the friend's name and three groups, each row a
  `row-<id>` with `cell-you` and `cell-friend`: "Versus" (`battles`, `won`, `drawn`, `lost`; the friend's Won and Lost
  are the caller's Lost and Won), "Matches" (`matches-played`, `best-match`, `average-match`) and "Single games" (one
  row per round key, `best / max`); a value without a play reads "No play yet"),
  `Versus` (the player's own ID with Copy, `data-testid="player-id"`;
  the "Email or player ID" challenge form, the server's refusal text under the field,
  `data-testid="challenge-error"`; the battle stats from `GET /api/me/versus/stats`; a link to History; an active
  battle sends the player on to `/versus/play`), `VersusHistory` (10 a page, "No battles yet."; the `opponent` query lists only the battles against that player, and
  a change of it reloads from page 1; rows
  `versus-row` with `versus-score` and `versus-outcome`: "Win", "Loss", "Draw", "Forfeit", "Abandoned"
  (`OUTCOME_LABELS` of `components/stats/outcome.ts`); a reconnect timeout reads "Forfeit"), `VersusBattle`
  (`GET /api/versus/duels/{id}` in `VersusResult`, no Rematch),
  `DevKit` (every `ui/` and `kit/` part in every state, sections in `pages/devkit/`).
- `layouts/`: `AppShell` (a top bar (not on the match) with, for an account, the notifications bell and directly right of
  it the account button (an `<a>` to `/account`, `data-testid="nav-account"`, accessible name "Account", the `User` icon
  in a round 48 px button, `aria-current="page"` on `/account`); one `<nav aria-label="Main">`
  with Home, Games, Leaderboard, Stats and Friends: bottom bar below 1024 px, hidden on `/play` and
  `/games/:key/play`; left rail from 1024 px, also there; Account is not in the nav and not a sheet: the account button
  leads to the page `/account`, and the match screens have none; the
  Friends link carries the incoming request badge, `friends-badge`, with the accessible name "Friends, N pending
  requests", read by `friends.loadCount()` when AppShell mounts, read again by `friends.refreshCount()` on each
  `friends.changed` event and on every join of the player's channel, the first
  included (`onUserSubscribed`; a change made before a join or while the socket was down sent its event to
  nobody) and set by `pages/Friends` from the
  Incoming list it loads; one watch on the account's id (none for a guest) starts and stops realtime, the
  notifications store and versus, so it also stops them on unmount. A guest (#51) gets a nav of Home, Games,
  Leaderboard and Stats, the link "Sign up to save your score" (`data-testid="nav-signup"`, to `/register`) in the
  top bar where an account has the bell and the account button, and no account button, friends count read, realtime,
  notifications store or versus. Versus
  there: `versus.listen()` first, then `versus.load()`; an active
  battle on any other screen of the shell is a `router.replace('/versus/play')` (a reload or a reopened tab lands in
  the battle, a redirect, not a banner); `kit/InviteBanner` (an async chunk) hosts the open invite between the top
  bar and the page on every route, the match included, but is not rendered while the bell's list is open (the banner
  would cover the list's first rows, and the invite row carries Accept and Decline itself; the shell places it with
  `--invite-top` and `--invite-right`: left of the bell and the account button from 480 px, under the top bar across the
  width below 480 px, unchanged on the match): `incoming` for the invited player, `outgoing` (waiting state
  with Cancel) for the challenger),
  `MatchShell` (HUD: ScoreBug, RoundRail (the rounds the play has and Full
  Time), Home, Rules below 1024 px, New game, Report (`ReportProblem` in a Sheet, not on Full Time), Notifications
  (`NotificationsBell.hud-bell`, grid area `bell`; the button labels are hidden below 640 px, the ScoreBug is compact
  below 480 px, the bell is 44 px in the narrow-short layout, below 640 px of width and of height, where the buttons
  take a HUD row of their own that stays while an input has the focus, so the dock under the board does not move under
  a tap on its buttons; with the prop `guest` (#51, default false) neither Report, its sheet nor the bell is rendered
  and the HUD gets `is-guest`, whose grid areas leave their two tracks out); under the HUD the stage (`GameStage`) with
  the dock (`ActionDock`) in its `dock` slot, hidden
  on Full Time; below 1024 px the finished banner and the versus notice are a HUD row of their own while shown (the
  board is 14 px lower and shorter then); from 1024 px the round list and the side panel with the rule, `#side-tried`
  and the top five of the leaderboard from the `leaderboard` prop (default `/leaderboard`, null for none); sound and
  haptics through `useGameFx`). A battle adds four props: `opponent` (the opponent's `DuelSide`: `OpponentBug` under
  the ScoreBug, the HUD gets `is-versus` and its own grid areas `opp` and `forfeit`), `forfeit` (Forfeit, `data-testid="hud-forfeit"`, replaces New game; emits
  `forfeit`), `notice` (`VersusNotice` in the banner's place, `kind` `away` or `deadline`) and `offset` (server clock
  minus browser clock for the notice). `Play` decides what they are: the scope `{ mode: 'versus' }` loads
  `GET /api/versus/current/game` and never starts a game (no battle in progress leaves for `/versus`); the VS intro
  (`kit/VersusIntro`) shows once per battle before the first round intro (remembered in `localStorage`
  `footy-vs-<battle id>`); Forfeit asks "Forfeit this battle? It counts as a loss." and sends
  `POST /api/versus/current/forfeit`; the notice is the opponent's reconnect countdown ("<name> disconnected 0:27"), else
  the finish deadline ("Waiting for <name>: 1:58" for the player who reached Full Time, "<name> reached Full Time. 1:58
  to finish." for the other; not on the Full Time tab, where the result shows it); a declared battle shows the banner
  "This battle is over." on a round tab; the Full Time tab shows `components/games/versus-result/VersusResult` instead of
  `FullTime`, and a declared battle opens it for both players without a reload; an own score the page does not have
  (another tab) is read again.
- `components/`: `LegalPage` (brand link, h1, "Last updated" line, sections in the slot, `LegalLinks` at the foot) and
  `LegalLinks` (`<nav aria-label="Legal">`, Privacy policy and Terms of service, 48 px links; below the form on Log in
  and Register, last card "Privacy and terms" on Account). `/privacy` must match what the code stores and what
  `AccountDeleter::delete()` removes; the contact address is `mailto:aleks.bekjarovski@gmail.com`. Its device
  paragraph names the service worker's copy of the offline screen with two font files (#63; "Last updated 2 December 2026"
  since #77, which adds one sentence on the temporary diagnostic reporter: what goes to the server log (the page's path, which of the site's files and requests loaded and how long they took,
  how each app file was delivered (cache status, age, request id, size, a short hash fingerprint), the addresses of the offline copies' files, the service worker's state, the stylesheets' addresses and rule counts, error messages, the user
  agent, installed or not, online and visible, a random id per load, and the names of cookies, stored settings and offline copies), what stays on the device: the paragraph before it says the stored settings' contents never leave the device); a change to `PRECACHE` changes that text. "Last updated 5 December 2026" since #51, whose entry "Playing without an
  account." in "What we store" says what a guest stores, that guest scores are never shown to other players, the 30 day
  deletion and the move to the account on sign-up. "Last updated 6 December 2026" since #53, whose "Who sees what"
  says what a friend sees: name, player id, matches played, best and average match score, best score in each game played
  on its own and the result of the battles between the two, guest plays left out. `InstallApp` (#63, on Home and Account; prop `block`): a
  `ui/BaseButton` "Install app" (`data-testid="install-app"`), hidden when the app runs standalone
  (`matchMedia('(display-mode: standalone)')` or `navigator.standalone === true`) or was installed from this page,
  shown with a captured `beforeinstallprompt` (a click calls its `prompt()` once; the event is spent, so the button
  hides after an accept or a dismiss until the browser fires a new one), else on iOS (user agent `iPhone`, `iPad`,
  `iPod`, or `Macintosh` with `maxTouchPoints > 1`) where a click opens a `ui/Sheet` "Install app" with "Tap Share,
  then Add to Home Screen.", else hidden.
- `ui/` (no store access, CSS animation only, never imports `fx/motion.ts`): `BaseButton`, `Sheet` (bottom sheet
  below 768 px, centred dialog from 768 px, `role="dialog"`; open sheets form a stack: only the last one handles
  Escape and Tab, and a sheet's layer is `z-index` 50 plus its place in the stack, so the confirm over the bell's list
  paints above it and Escape closes only the confirm; a lone sheet stays at 50, below `InviteBanner` at 55), `Toast`
  (renders the `composables/toasts` queue),
  `Skeleton`, `Icon` (wraps `lucide-vue-next`; `LayoutGrid` is Games, `Users` is Friends, `Bell` is Notifications, `Swords` is Battle, `Trash2` is Remove), `NumberRoll`, `ProgressRing`, `Chip`.
- `kit/` (props in, events out, no store access): `ScoreBug`, `RoundRail`, `RoundResult`, `RoundIntro`,
  `PointsFly`, `GameStage`, `ActionDock`, `AnswerSheet` (#115: optional props `checkLabel` (no default: no Check button), `checking` and `checkDisabled`, emit `check` with the typed value; with `checkLabel` set it renders a secondary Check button directly before the submit button and both buttons are `size="sm"` (48 px high), so input, Check and submit share one row; without it, as before: Step by Step and Associations), `Tile`, `TimerRing`, `BellButton` (48 px, unread badge, `9+`
  above nine; `ring`: each increment shakes the icon, `.fx-shake` on a span keyed by `ring`,
  `data-testid="bell-ring"`, none at 0 and none under reduced motion; dev kit demo `kit-bell-ring`), `NotificationList`
  (props `items`, `highlight`, `labels`, `busy`, `gone`; emits
  `open`, `act`, `remove`, `removeAll`; it names no type. "Delete all" (`data-testid="notifications-delete-all"`) only
  with rows; a row `notification` shows the text and time, as the link `notification-open` when it has a `link`, a
  button per key of its `actions` that `labels["<type>:<key>"]` names, a delete button "Delete notification", and, for
  an id in `gone`, no action buttons and "No longer pending." (`notification-gone`); dev kit demo
  `kit-notifications-actions`), `OpponentBug` (name, total, one pip per round filled when the opponent finished it;
  `compact`, `away`), `InviteBanner` (`variant` `incoming` or `outgoing`, `name`, `expiresAtMs`, `offset`, `busy`; a
  countdown in whole seconds, rounded up, from the server clock; emits `accept`, `decline`, `cancel`; fixed at the top,
  placed by the shell's `--invite-top` and `--invite-right`, without them 56 px free at the right), `VersusIntro` (names slide in and "VS" pops in, about 1.8 s, a tap or key skips it; under reduced
  motion one 120 ms fade; emits `done`), `VersusNotice` (the three countdown lines, `m:ss`); their dev kit section is
  `pages/devkit/KitVersusDemos.vue` (`data-testid="devkit-kit-versus"`, every state as `kit-<part>-<state>`);
  `report.ts` (`useReportSubject()`: the
  board on screen sets what "Report a problem" files: round, target, the form's wording, choices).
- `components/stats/` (the Stats page, no store access): `StatsOverview` (props `stats: MeStats` and `guest`, which
  leaves out `stats-versus` and `stats-form`; four blocks.
  `stats-matches` "Matches": `stat-played`, `stat-best`, `stat-average`, `stat-points`, the percentile line
  (`my-percentile`, hidden when null) and the match score histogram, an inline SVG (`my-histogram`) with one
  `hist-bucket` bar per bucket. `stats-versus` "Versus": Played, Won, Drawn, Lost, Win rate (`stat-win-rate`, "-"
  without a battle), Points. `stats-per-game` "Per game": a row per game (`game-stat-<key>`: `game-stat-played` and
  `game-stat-best`, `game-stat-average` from `games`, `game-stat-accuracy` from `per_game`, as "62.5 %" or "No guesses
  yet"). `stats-form` "Form": a `form-item` per outcome of `form`, newest first, or "No battles yet."), `RoundPoints`
  (props `rounds`, `max`: five `round-bar`s in play order, each with the game's glyph, a bar and `game-points`
  "<points> / <max>"; used by the battle rows and the match cards), `gameKit.ts` (`ORDER`, `KIT`: each game's colour
  and glyph, `title()`) and `outcome.ts` (`OUTCOME_LABELS`).
- `components/games/registry.ts`: keyed by the API's round key (`title`, `description` from `GAMES` in
  `stores/game.ts`, `kit` token, `glyph`, `load()` of the board); `roundOrder`, `nextRound`, `nextLabel` ("Next: …",
  "See your result"). One folder per game with its board and own SVG `Glyph.vue`: `longest-word/`
  (`LongestWordBoard`, `Rack`, `WordSlots`), `connections/`, `quickfire/`, `step-by-step/`, `associations/`. Each board
  is its own async chunk; Play prefetches the next round's board when idle. The Connections board has two columns of
  eight rows of at least 48 px; a round stored with ten pairs gets `cn--long` and 44 px rows. Rows are equal, so one
  long text makes every row taller: the board fits itself to the stage (#100). `fit()` compares the board with a
  hidden probe of `100cqh` and raises `data-fit` on the root (`data-testid="connections-board"`) while the board is
  higher than the stage and its tiles are above the row minimum: 1 item texts in `--fs-12`, 2 also the title in
  `--fs-16` and no number badges, 3 also no Check icons (a wrong tile keeps its X, so it is never marked by colour
  alone, `kit/Tile.vue`); it runs on mount, on a resize of the board or the stage room, on every view change and once
  the fonts are loaded. `data-overflow="true"` marks a board that is still higher than the stage (screens 640 px high
  or less). No text is clamped. Once a round is done the right column is rendered in the left column's order
  (`rightItems`, from the view's `solution`), so every line is horizontal; a round that ends while the board is open
  slides the right tiles to their rows (`connections-slide`, `--dur-show`) with the lines redrawn every frame, then
  draws the missed lines (`--dur-reveal`); under reduced motion the board fades (`--dur-fade`) and nothing slides; a
  board mounted on a finished round shows the order at once
  (#112). `pages/Stats` takes
  each round's maximum from the row's `rounds_max`. `full-time/FullTime.vue` is the Full Time
  tab. `components/ConfirmDialog.vue` is the confirm on `ui/Sheet`. `versus-result/VersusResult.vue`: the headline
  ("<name> wins.", "Draw." or "Abandoned"), the reason ("<name> forfeited.", "<name> disconnected." or "Both players
  disconnected."), both totals, the score of each round for both players, and Rematch
  (`data-testid="versus-rematch"`, a finished battle only); a battle still running whose player reached Full Time
  shows the same totals with the finish countdown instead of the result.
- `fx/`: `motion.ts` (the only importer of motion-v; reduced-motion preference, presets), `viewTransition.ts`
  (`withViewTransition`, `installRouterViewTransitions`; in the entry, reads `matchMedia` itself), `sound.ts` (Web
  Audio synthesis, AudioContext created on the first play after Sound is on; `chime` is the bell's sound, the one
  sound no gesture starts: played only while the context is `running`, skipped (never scheduled, so nothing queues
  and bursts on the next tap) while it is suspended, and before any gesture (`navigator.userActivation.hasBeenActive`,
  false where the browser cannot tell) it creates no context), `haptics.ts` (`navigator.vibrate` where
  it exists), `confetti.ts` (`burst()`, imports canvas-confetti on first call), `useGameFx.ts` (sound and haptics on
  game events).
- `stores/`: `game` (the game, `scope` (`{ mode: 'match' }`, `{ mode: 'single', key }` or `{ mode: 'versus' }`), `open(scope)` (switches
  the play shown), `tab` as round key or `'end'`, `go(key)`, `pending`, `act(path, data, pendingKey?)`, `GAMES`),
  `gameEvents` (`points`, `roundCompleted`, `gameFinished`, emitted by `set()` only when old and new game have the
  same id), `settings` (`footy-sound`, off by default), `auth`, `confirm`, `friends` (`incoming`: the badge count,
  null until read or when the read failed; `loadCount()`, `refreshCount()` (reads the count again without clearing it
  first, keeps the value on a failed read), `mark()` (the read count now; `pages/Friends` takes it right before it
  sends the lists request, an accept, a decline or a send), `set(n, since)` and `lower(since)` (a count read in flight
  no longer writes; when one was in flight, or one started after `since` (it may hold a live request the page's
  answer does not, or have answered after that answer was committed), both read the count again; with none, no
  read), and the friends API calls; imported only from
  lazy chunks, never from the entry, `api.ts` or `stores/auth.ts`), `notifications` (`items`, `open`,
  `highlight`, `unread`, `busy` (notification id to the action key in flight), `gone`, `start`, `stop`, `openList`,
  `closeList`, `act(n, key)`, `remove(id)`, `removeAll()`: loads each time the player's private channel is joined (first
  join and every re-join; without a
  `reverb-key` once at start; a join that takes over 5 s loads anyway), follows `notification.created`,
  `notification.updated` and `notification.deleted`; opening the list marks all read;
  each list answer (load, mark read) replaces the list, keeping only the live items it lacks that arrived after its
  request was sent (a sequence number per live arrival): a live item that arrived before the request was committed
  on the server, so an answer without it means it was deleted or pruned (the prune sends no event), and it leaves the
  bell; an id deleted here or by `notification.deleted` is never taken back from a later list answer or event until
  `stop()`; `act()` runs the runner of `<type>:<key>` (nothing while that row is busy or without a runner), reads the
  list again, and puts the id in `gone` when the result is `gone` and the row still has actions (an outcome from the
  server wins); `remove()` and `removeAll()` call the delete endpoints and drop the rows; a 404 on `remove()` drops
  the row too, any other error toasts "Could not delete the notification." or "Could not delete your notifications."
  (or the server's message) and keeps the rows; `onArrive(cb)`
  (returns its unsubscribe) calls `cb` and plays `chime` only on a live `notification.created` of an id the list
  does not hold, never on a load; each listener runs in its own `try`/`catch` (a throwing one goes to `console.error`
  and the others still run); `components/NotificationsBell.vue` counts arrivals into BellButton's `ring`, hands the
  list `labels`, `busy` and `gone`, closes the list and pushes a tapped row's `link`, and asks "Delete all
  notifications?" ("Delete all", `useConfirm()`) before `removeAll()`; it names no type).
  `versus` (`invite`, `duel`, `offset` (server clock minus browser clock, from HTTP `now` only), `heartbeatMs`,
  `busy`, `load()`, `challenge()`, `accept(id?)`, `decline(id?)`, `cancel()`, `forfeit()`, `rematch()`, `listen()`,
  `startBeat()`, `stopBeat()`, `reset()`; imported only from lazy chunks. `accept` and `decline` answer the invite
  held unless an id is given (a bell row), and drop the held invite only when it is that one; a failed `CallResult`
  carries the HTTP `status`. `listen()` follows `versus.invite` and
  `versus.duel` and, after every reconnect of the socket, reads the battle and the open invite again. An ended invite
  toasts once ("<B> declined." for the challenger, "<B> did not answer." and "The challenge from <A> expired." for
  expiry, "<A> withdrew the challenge." for the invited player; a player's own decline or cancel is quiet), and a late
  `pending` for an ended invite is ignored. A new active battle is entered (`/versus/play`) once; the store counts
  down only to the deadlines the server sent. While a battle is active it sends `POST /api/versus/heartbeat` every
  `heartbeat_ms` (3000), at once when the tab becomes visible and on every reconnect; a tab whose timers the browser
  stops (a hidden tab under intensive throttling, a suspended phone) stops beating and counts as disconnected after
  10 s).
  `composables/`: `toasts`, `ticker`.
- `realtime/`: `index.ts` (`liveState` (`connected`, `connecting`, `offline`), `startRealtime(userId)`,
  `stopRealtime()`, `onUserEvent(event, cb)` and `onUserSubscribed(cb)` (called at every join of the channel; both queue subscriptions made
  before the client has loaded), `realtimeConfigured()`, `userChannel`,
  `socketId`; host, TLS and port come at runtime from the page and the `reverb-key` and `reverb-port` metas, no
  `VITE_` key; without a key it stays offline) and `client.ts`. laravel-echo and pusher-js only through
  `realtime/client.ts`, which only `realtime/index.ts` imports, dynamically. `components/NotificationsBell.vue` is the
  bell with its list in a `ui/Sheet`. `pages/Account.vue` has a "Live connection" row (`data-testid="live-state"`)
  and a "Test" button that calls `POST /api/realtime/ping`.
- Round clock (#132): `components/games/RoundClock.vue` (props `round`, `path` (`connections`, `quickfire`, `steps` or
  `associations`) and `kit`; first node of the four boards, never of Longest Word's, which keeps its own ring on the
  board). While the round is open it teleports a 48 px `kit/TimerRing` (`data-testid="round-clock"`) to `#dock-action`;
  `kit/ActionDock` styles it with `.kit-dock-action > :deep(.kit-timer) { flex: none; order: -1; align-self: center; }`,
  so it stays left of Finish, Skip, Next step or Give up and no board changes size. It asks the store to start the
  clock (`store.startRound(path)`) once the board is shown and no intro covers it, shows `play_ends_at` minus
  `store.serverNow()` on every ticker beat (a still `seconds` while the clock is null) and 0 from `play_ends_at` on,
  and from then on reads the game again (`store.reload()`, every second until the round is completed, at most the 3 s
  grace later): the server closes the round, the client never marks one closed. `stores/game.ts`: `covered` (true while an intro lies over the board; `pages/Play.vue` sets
  it from the round intro and the VS intro, and resets it on unmount) and `startRound(path)` (`POST
  /games/{id}/<path>/start`; no `busy`, `pending` or toast, errors swallowed; its answer is used only when the scope
  and game id are unchanged, `busy` is false and no `act()` started meanwhile). `types.ts` `RoundClockView`
  (`seconds`, `play_ends_at`, `timed_out`) is extended by the four views. The result plate of a round closed by the
  clock starts with "Time is up." (Connections "Time is up. 3 of 8 linked. Dashed lines show the ones you missed.",
  Quickfire "Time is up. 4 of 10 right.", Step by Step "Time is up. No points this round.", Associations the server's
  message). The four rule texts in `resources/js/games.json` end with "You have 60 seconds."; Longest Word's keeps "in 60
  seconds".
- Board-to-dock contract: a board renders only the board inside GameStage (`stage`, `board`). Round result, main
  action, answer input and tried guesses go to the dock with `<Teleport to="#dock-status|#dock-action|
  #dock-input|#dock-tried" defer>` (targets in `kit/ActionDock`, in that order, so the tried chips are the dock's last
  row); tried guesses go to `#side-tried` (side panel) from 1024 px instead, rendered once. `#dock-status` holds only
  the round result plate (`kit/RoundResult`) and is empty during a round. A board shows no message of its own: a
  refusal no board element shows is a toast (`composables/toasts`), and `act()` in `stores/game.ts` toasts every failed
  move except a 401. Longest Word's Check (#115) is such a result: a toast, never a panel, sent with `api.post` to
  `/games/{id}/longest-word/check`, not through `act()` (it replaces no game and changes no input): "On the board and
  in the list." (success), "Not on the board." (also decided in the browser from the board's letters, no request),
  "Not in the word list.", "Too many checks. Wait a moment." (429); a 409 reads the game again and toasts the
  server's message; any other error toasts the server's message. MatchShell starts PointsFly from the last pointerdown in the stage or dock; boards pass a
  `pendingKey` to `act()` so the tapped tile shows `aria-busy` until the response.
- Stage and dock (#73): GameStage's root (`data-testid="stage-scroll"`) is the one scroller under the HUD and holds the
  board (`stage`) and then the dock (its `dock` slot) in normal flow. It is the `stage` size container, and its bottom
  padding reserves the dock's height (GameStage's props `dock`, a dock is shown, and `reserve`, in px; ActionDock emits
  `reserve`: its height with its bottom margin, without the keyboard room, the tried row and an answer sheet). With a
  board that fits, the dock sits at the bottom and nothing scrolls; a taller board pushes the dock down. A tried chip
  and the Associations input (`AnswerSheet` variant `sheet`) never resize the board. Below 1024 px Step by Step and
  Associations bring a new wrong guess into view themselves (`useTriedReveal`, exported by `kit/ActionDock`, called
  after the player's own wrong guess, never on mount): the scroller goes to the dock's end and the chip row sideways to
  the new chip (last in Step by Step, first in Associations). During a round the dock is the
  action row and, where a game has them, the input and the tried row (#105: no status line); the result plate keeps
  `--dock-result-h` (the box it had before #105), so the board takes the smaller room once when a round ends. While the
  on-screen keyboard covers the page, the dock's bottom padding grows by its height (`--dock-lift`) and the focused
  input is scrolled into view.
  GameStage's root is a flex column: the two floodlight layers (`.floodlit-dim`, `base.css`) are sticky, come first and
  take no room, so they stay put while the content scrolls; they cover the whole scroller, the dock's room included,
  so the turf glow and the stripes at its bottom lie behind the dock. The dock's wrapper (`.kit-stage-dock`) keeps the
  12 px under the stage as `padding-top`, not as a margin: with a dock as high as the reserve its margin box is then
  empty and a board that fits leaves nothing to scroll. On a screen too low for a board, the board grows and the
  scroller scrolls: Quickfire's options box has no `min-height: 0`, so the board grows with its four options (none
  spills out under the dock), and Step by Step scrolls the scroller to the current (or solved) card when its board
  mounts and when the step or `done` changes, not for a wrong guess that changes neither (that one scrolls to the new
  chip). The Associations rows are a minimum (`--assoc-row`, `grid-auto-rows: minmax(var(--assoc-row), auto)` in
  `AssociationsBoard.vue`): a row grows with its longest clue, so no clue is clipped or overlapped, and a board taller
  than the stage scrolls in `stage-scroll` and pushes the dock down; after the player's own successful open the board
  scrolls that clue into view (`scrollIntoView({ block: 'nearest' })`), never on mount, on a solved column's cascade or
  on Give up (#125).
- CSS: `src/resources/css/tokens.css` (prefixed tokens `--c-*`, `--kit-*`, `--fs-*`, `--r-*`, `--dur-*`, `--ease-*`,
  `--font-*`; `color-scheme: dark`) and `base.css` (`@layer reset, tokens, base, kit, game`; fonts, reset, ground,
  floodlit background, focus ring, `.fx-*` motion helpers, `.sr-only`, `.t-display`, `.t-number`). Components use
  `<style scoped>` with an `@layer kit { … }` (ui/, kit/, layouts, pages) or `@layer game { … }` (boards, Full
  Time) block in plain CSS. `base.css` also holds the `pub-*` classes (an `@layer kit` block) of the public Blade views
  (`views/public/`, #64), which have no component. Rules: colours, sizes, radii and durations from the tokens only;
  animate `transform` and `opacity` only; no `backdrop-filter`; touch targets at least 48 px (the match's smaller
  targets on narrow phones,
  accepted by the owner for #73: the round rail tabs are 45 px wide at 360 px and 40 px at 320 px, the Associations
  tiles and buttons at least 45 px high at 390x844 and 44 px at 360x640 and 320x640 (a row grows with its longest clue,
  #125), and at 320 px only the Longest Word rack
  letters are 43 px wide and the Associations column input beside Guess and Cancel 46 px wide); real
  `<button>`/`<input>`; no hover-only control. Under `prefers-reduced-motion: reduce` flips and flights become 120 ms fades (`--dur-fade`),
  shake, confetti and the round intro are off.
- Budgets (`e2e/budget.spec.ts`): entry JS with its static imports at most 70 kB gzip, all CSS at most 20 000 B gzip -9 (`CSS_BUDGET`, summed over the CSS files),
  fonts woff2 only (8 files: Barlow Condensed 800 and 900 italic, Barlow 400 and 600, latin and latin-ext, declared
  in `base.css`). motion-v, canvas-confetti, `@vueuse/core` and laravel-echo with pusher-js (the `echo` group, not
  `realtime`: rolldown already names the chunk of `realtime/index.ts` that) are chunk groups in `src/vite.config.ts`
  and load only from lazy chunks: never import `fx/motion.ts` from the entry (`app.ts`, `App.vue`, `router.ts`,
  `AppShell`, `ui/`, auth pages), canvas-confetti only through `fx/confetti.ts` from Full Time; the entry closure
  holds no notifications store, bell, realtime code or friends store (a budget test greps it for
  `friends/requests/count`), none of the versus store, `InviteBanner`, `VersusIntro`,
  `VersusNotice` or `OpponentBug` (a budget test greps the entry closure for their API paths, event name and test ids),
  and `/login` loads no echo chunk and opens no websocket. The CSS budget was 12 kB until #25
  (single-game mode): main measured 11 990 B gzip -9 (`style-D_RNfXwg.css`), the branch with the Games and game
  pages 12 599 B; owner decision 2026-11-29: 13 kB. #37 (realtime and the bell): CSS measured 12 920 B, so the
  limit stays 13 kB; entry measured 68 490 B only with `features.optionsAPI: false` on the vue plugin in
  `src/vite.config.ts` (it was 70 168 B without; about 1.7 kB gzip saved; every component is `<script setup>`, so
  no Options API: a new component must not use one). #47 (/privacy and /terms): CSS on main 6ab77b1 measured 13 242 B
  (`style-Cu94MDPD.css`, already over the 13 kB limit), on the branch 13 398 B (`style-PETW3FPf.css`); owner
  decision 2026-11-30: the limit is 20 kB, so the next CSS additions do not need a new raise. The entry closure
  measured 68 642 B (limit 70 000 B, unchanged: the legal pages are lazy chunks).
  #39 (versus): CSS measured 14 865 B gzip -9 (`style-PPrM7YYU.css`); owner decision 2026-11-30: 20 000 B (`CSS_BUDGET` in
  `e2e/budget.spec.ts`); entry closure measured 68 986 B (limit 70 kB).
  #63 (installable app): the entry closure measured 69 368 B gzip -9 on the #63 branch before the merge with #50, with
  `pwa/installPrompt.ts` in it (68 986 B on main before; main's figure and the 70 kB limit above are unchanged; the
  merged tree's entry has to be re-measured by `budget.spec.ts`). The service worker registration stays outside the entry: `budget.spec.ts` checks that no entry chunk
  holds `serviceWorker.register`, `build/sw.js` or `offline.html`, that the entry imports `pwa/register.ts`
  dynamically, that `sw.js` carries a 16-hex `VERSION` and exactly the three `PRECACHE` paths, and that
  `offline.html` inlines `tokens.css` and the two built font URLs with no hex colour of its own.
  #87: CSS measured 15 362 B gzip -9 (limit 20 000 B).
  #52: CSS measured 15 637 B gzip -9 (limit 20 000 B).
  #73 (the dock follows the board; figures from its branch before the merge with #52 and #72, `budget.spec.ts`
  passes on the merged tree): CSS measured 15 415 B gzip -9 (`style-DBSc7gNR.css`), the entry closure 69 436 B
  (limit 70 000 B).
  #64 (public pages): CSS measured 15 810 B gzip -9 (limit 20 000 B), the entry closure 69 528 B (limit 70 000 B).

### Browser tests (`src/e2e`)

Not part of issue work. The smoke set and the budget checks run only in the production gate (`gate.sh`); the tools
are not part of it and are run by hand. The smoke set and the budget checks together must finish in under 5 minutes on
the developer machine.

- `smoke.spec.ts`, on the real stack: "a new player registers, logs out and logs in again"; "a full match: every round
  scored, Full Time, the leaderboard and Stats"; "a versus battle between two players: challenge, accept, both
  finish, the result on both pages" (real API, Reverb and queue, two players in browser contexts).
- `budget.spec.ts`: the bundle budget checks ("Budgets" under Frontend).
- `support.ts`, what those two use: accounts on `@e2e.test` (`register`, `login`, `logout`, `kickOff`; `login` keeps
  under the login throttle); a fixture that fails a test on console errors, page errors, unexpected API errors or
  "Something went wrong"; the `newPlayerPage()` fixture (another registered player in a browser context of their own, on
  the realtime channel, watched like `page`, closed when the test ends). Answers are read from the pack files in
  `src/database/content/`, the generated Quickfire and Step by Step files included; a Connections round
  may get a generated puzzle, so its pairs come from `GET /api/dev/connections`. Many generated Step by Step puzzles share a first clue, so the
  puzzle on screen is named by its pack key from `GET /api/dev/steps` (`src/e2e/step-lookup.mjs`, `identifyStep`;
  `deploy/tests/step-lookup.test.mjs` proves every puzzle of the two files resolves to itself). Longest Word also accepts names derived
  from the catalogue (#85), which the tests do not read: they lock in the longest pack word and expect the computer's
  word to be that or a longer one the board makes. Then the game and versus helpers of the smoke tests (`startBattle`,
  `finishPlay`, `versusResult`, `duelState`) and, for the budget's browser checks, `stubApi` (stubbed API answers, some
  from `fixtures/*.json`) with `signedInNoGameStubs` and `fakeRealtime` (a fake Pusher server in place of the page's
  websocket, so a stubbed page reaches no Reverb).
- `tools/icons.ts` renders the icons and `tools/og-card.ts` the share card (build tools, not tests).
- Projects (`src/playwright.config.ts`): `chromium` (Desktop Chrome, reduced motion; everything but `tools/`) and
  `tools` (only with `E2E_TOOLS=1`). `use.serviceWorkers: 'block'` for every project and every `browser.newContext`
  (#63): `page.route` does not see the requests a worker answers, so a stubbed page would stop being stubbed after a
  navigation.
- `e2e.sh` builds the frontend, runs Playwright in the `e2e` compose service and then `artisan e2e:prune` hard deletes
  the test accounts, including the ones soft deleted during the run. Local maintenance mode must be off before it runs.

## Decisions that differ from the original

- Content lives in MySQL and every game picks one set or puzzle per game at random (the original always used the
  first; Connections picks a category first, below); a Quickfire round asks 4 easy, 4 medium and 2 hard questions, in
  that order, random within a level; a short level fills from the adjacent level, then the other outer one (#87).
  Scoring of the other four games stays as in the original.
- Quickfire scoring (#137, owner decision 2026-12-07): right +3, wrong -1, skip 0 (the original `kzRight` +10 and
  `kzWrong` -5 in `docs/reference/artifact.html` no longer apply to Quickfire). 10 questions, so a round is at most 30
  and at least -10 (every question wrong); the match maximum is 120 (`Rounds::maxTotal()`) and the lowest total -10. The rule text reads "Ten
  questions. Right is +3, wrong is −1, skipping is 0. You have 60 seconds." A play stored before the change keeps its
  stored score and reads the new maxima; no migration rewrites it.
- Quickfire's pool (new, #87) is the hand-written questions and trivia of `quickfire.json` plus questions generated
  from the catalogue (`quickfire-generated.json`). Every question has a difficulty and tags (the entities it names,
  which place it in scopes); the player sees neither.
- Quickfire answer pause (#131): after an answer (right, wrong or skip) the answer shows for 1.3 s, then the next
  question; the original uses 2.2 s. The drain bar empties over the same time, read from the one constant `PAUSE_MS`
  of `QuickfireBoard.vue`. No rule, text or scoring change.
- Connections (#86): 8 pairs, 2 points each, round maximum 16 and match maximum 120 (the original: 10 pairs, 20). A
  round stored with 10 pairs keeps its pairs, score and maximum 20 (a battle already running at the change shows a
  Connections maximum of 16). A round picks a category uniformly, then a puzzle. The pool is the two pack puzzles and
  the generated ones: six categories, difficulty 1 to 5 from Wikidata sitelink counts, players and clubs with at least
  `content.connections.min_sitelinks` (30) sitelinks. No player can filter by category or difficulty yet.
- Connections board (#112): the pair colour of left item 2 is the green `#34d363` (the original's palette has the
  salmon `#ff7a7f` there, which read as wrong), and at the end of a round the right column is rearranged so every
  right item sits in the row of its left match, linked or missed (the original keeps the shuffled order and crossing
  lines). It adds no rule, text or score.
- Step by Step (#88): puzzles are also generated from the catalogue (`step-by-step-generated.json`), with templated
  clues. Their accepted short forms are extra aliases, a player's family name first of all, also when another player
  shares it; catalogue aliases that are words many clubs share (`City`, `United`) stay accepted (owner decision).
  Every Step by Step puzzle has a `difficulty` (1 easy, 2 medium, 3 hard) and `tags`, never sent to the browser. Rules,
  texts, points and `AnswerMatcher` are unchanged.
- Step by Step (#135): a generated puzzle's first clue is true of at most `content.step_by_step.first_clue_max_candidates`
  (5) entities of the answer's kind in the synced catalogue; a bare "Born in <year>", "Played as a <position>", "Holds
  <n> spectators" or "Won <n> caps" is never the first clue, and a candidate without such a first clue gets no
  puzzle. No fact is repeated in a puzzle: a puzzle has at most one clue per type (`max_per_type` 1), per tournament
  edition, per club, nation, person or stadium (a clue may name several of them in one sentence) and one location
  clue for a stadium or club; each step has exactly one source. New clue types for every kind ("Wore number 6 for Italy
  at the 2020 UEFA European Championship", "Scored in the final of the ...", "Played for X and Y in 2005"). The round's
  rules, texts and scoring are unchanged; the counts before and after are in
  `docs/research/step-by-step-audit.md`.
- Step by Step (#119): the pick is no longer uniform: a round draws a difficulty by `game.steps.mix` (easy 50, medium
  35, hard 15, a level without a puzzle left out), then a puzzle of it at random. A puzzle holds at most 2 clues of one
  type (`content.step_by_step.max_per_type`, 1 since #135) and no fact twice, its clues run hardest first by the rank of the kind's
  ladder, a stadium is rated by the lower of its own and its best known home club's sitelinks (floor 45, tiers
  `[70, 50]`), and a player is an answer only from 60 sitelinks with a career that reaches 2000 and a big-league club
  or 30 caps, or from 90 sitelinks in any era (tiers `[80, 65]`). The clue texts and the round's rules are unchanged;
  the difficulty, `type`, `rank` and `fact` never reach the browser.
- Round clock (new, #132): every game of a play lasts at most 60 seconds (`game.<key>.seconds`), in the match, a single
  play and a battle; the original has a clock only in Longest Word. Connections, Quickfire, Step by Step and
  Associations start their clock when the board is first shown after the round intro (`POST
  /api/games/{game}/<game>/start`, or the first move), stored on the server as `play_ends_at` (start + 60 s, never moved), with a 3 s
  grace (`game.<key>.grace_seconds`): a move before `play_ends_at` plus the grace is accepted and scored, one at or after
  it is refused with 409 "The round is over.". When the clock and grace have run out (a read, a refresh or a move) the
  server closes the round as the game's own Finish or Give up does: the points so far stand, nothing
  unanswered scores or costs, the answers Finish or Give up reveal are shown, a Quickfire question that was not reached
  is never shown, and the result plate starts with "Time is up.". Quickfire's 1.3 s answer pause (#131) counts against the
  60 s. The countdown of the four games is a ring in the dock's action row. The four rule texts end with "You have 60
  seconds.". Longest Word is unchanged (Stop, reveal, 60 s, 3 s grace). In a battle each player has their own clocks,
  and they run on server time while a player is away.
- Opening Full Time finishes the game; with rounds still open the player confirms first. A finished game is read only.
- Full Time's button reads "Play again" (the original: "Play again with new letters"); it starts a new game as before.
- Longest Word: a submit is accepted up to 3 s after the clock runs out (network latency); later, the round ends with
  no word the next time the game is read.
- Longest Word (#85): footballer, club and nation words derived from the catalogue (`lexicon_words` source `entity`,
  `App\Lexicon\EntityLexicon`) are accepted as "Football word", score 2 points a letter and can be the computer's
  word; among equally long words the others come first. They never seed a board: the 7 to 10 letter seed word is drawn
  from `seed` and `term` words only (`Dictionary::seedWords()`), and since #115 the board is redrawn until it makes at
  least 3 seed or term words of 4 or 5 letters (the next entries; entity words never count towards it).
  `Dictionary::has()` asks for the one word when the list is not loaded. Rule text, letters, time and scoring are
  unchanged.
- The name in the score bar is the account name, not an input; a guest's reads "Guest".
- Player names are up to 30 characters (code points, `AccountRules::NAME_MAX`); the original's name input has
  `maxlength` 20. Where a name does not fit it ends in an ellipsis and carries the full name as `title`.
- `/` is Home and the match is `/play`. Home's resume button is "Continue match" ("Kick off" without a game).
- Dark only; there is no light theme.
- The rule text shows in the round intro, the Rules sheet (below 1024 px) and the match side panel (from 1024 px),
  never above the board.
- The match dock is no fixed footer (#73): under the HUD one scroller (GameStage, `data-testid="stage-scroll"`) holds
  the board and then the dock; the page itself never scrolls and no part of the match lies over the board: the tried
  chips are the dock's last row, the Associations input opens in the dock, the finished banner and the versus notice are
  a HUD row below 1024 px, and the keyboard adds room under the dock instead of lifting it.
- The round intro, the Full Time sequence, confetti, sound and haptics are new and add no rule. Confetti plays right
  after a game finishes when its total is above 0 and equal to or above the previous best (any total above 0 when
  there is no previous game), not under reduced motion: for a match the best from `/api/me/stats`, for a single play
  that game's single best from `GET /api/single-games/{key}`. Sound is off by default.
- Log out and the Sound switch are on the Account page (`/account`).
- "Report a problem" is a HUD button on every round (not on Full Time) that opens the form in a Sheet; the thanks
  show as a toast and the button stays (the original replaced the link with the thanks).
- Longest Word: Lock is the submit button of the "Your word" AnswerSheet in the dock (#115: the original reads "Lock
  in"; the button, the dev kit, the smoke spec and every player-facing text say "Lock", among them the refusal "Only a
  locked word that is not in the football list can be counted." of "count it"). Rules, scoring and timing are
  unchanged.
- Longest Word, Check (new, #115): the "Your word" sheet has a Check button directly left of Lock, in the same row,
  enabled when the input holds a letter. It tells the player before committing whether the typed word is on the board
  and in the pool, by a toast only (no status panel, #105): "On the board and in the list.", "Not on the board." (a
  letter that is not on the board, decided before the list) or "Not in the word list.". It is read only: it does not
  lock the word, end the round, change the input or the score, or write a `guesses` or `word_suggestions` row, and it
  reveals no seed word, best word or other word. A Check is refused with 409 once the player can no longer lock a word
  (after the lock window, at Full Time) and on a declared battle; the word must be 1 to 12 letters A to Z (422).
  Throttle: 30 a minute per player, then "Too many checks. Wait a moment." The original has no check; the rules, texts
  of the round and scoring are unchanged.
- Longest Word, boards (new, #115): the original pads the seed word with random letters and checks nothing (a player
  could find only the seed word and no 4 or 5 letter words). A board is now redrawn until it makes at least 3 enabled
  `seed` or `term` words of 4 or 5 letters (50 filler draws per seed word, seed words in a shuffled order; when none
  reaches 3, the best board seen is used, so a round always starts). The words counted are the pack's seed and term
  words, not entity words: footballer family names nobody finds would pass any minimum, and the count means the same on
  staging and production. Entity words still never seed a board. A seed word that cannot reach 3 within 50 filler draws
  (a 10 letter word has 2 fillers) seeds fewer boards or none. Round length, reveal interval, lock window and scoring
  are unchanged. Production holds only the 101 pack words until entity words are synced there; this change does not
  sync them.
- No status panel during a round (#105): the original's status box (heading, instructions, counters, right and wrong
  messages, the Right/Wrong badge) is not shown in any of the five games, in the match, the single play and the battle.
  The board shows right and wrong (tile colours, dots, lines, tried guesses). A refusal no board element shows is a
  toast: "Pick an item on the left first.", "That word uses letters that aren’t on the board." and the server's message
  for a refused move. The end-of-round result plate is unchanged. Rules and scoring are unchanged.
- `/api/me/stats`: `played`, `best`, `average`, `histogram`, `percentile`, `points` and `games` count every finished
  match and nothing else; `per_game` also counts finished single plays (owner decision 2026-12-01, #52); `versus` and
  `form` count battles (#74).
- Accuracy per game, the match score histogram and the percentile (new, #52; on `/stats` since #74) add no rule:
  accuracy is accepted guesses over all guesses, a Quickfire skip counts as a wrong guess.
- Stats page (new, #74): the solo games page is now "Stats" at `/stats`, and `/history` redirects there. It adds no rule.
  A guest sees it without the versus section and the Versus and Form blocks. The Matches block counts finished matches. In the per-game rows "N played", best and average count matches only (owner
  decision 2026-12-02), accuracy also single plays. The Versus block and the form count finished, non-abandoned battles;
  a forfeit reads "Forfeit" in the form and counts as lost. The maximum of a round on a battle row is the configured one,
  as on `/versus/:id`, and so is a per-game row's, so a best from a round stored with ten Connections pairs can read
  "20 / 16". Points per game show on `/stats` only.
- Single plays (new): a play of one game alone from the Games tab, with the same board, rules, texts and scoring as
  that round in a match. It keeps the Full Time tab with one bar. It counts only in that game's best, history,
  leaderboard and `per_game` entry of `/api/me/stats` (the accuracy of that game's row on `/stats`), never in the
  match leaderboard, the solo games list of `/stats`, `played`, `best`, `average`, `histogram`, `percentile`, `points`
  or `games` of `/api/me/stats`, or Home.
- Longest Word: a locked word outside the list keeps the play (match or single) open so "count it" works; the play
  then finishes when Full Time opens.
- Friends (new): players send friend requests by email or player id and accept, decline, cancel and remove; the
  original has no friends. An answered request is deleted, not kept with a status: `friend_requests` holds pending
  requests only, and the answers still carry `status` (`accepted`, `declined`). Accept or decline on a request that
  is no longer pending answers 404, the same as an unknown id or another player's request. The nav badge count is
  read from `GET /api/friends/requests/count` when AppShell mounts (app load, refresh, after login), on every join of
  the player's channel (the first included) and on each `friends.changed` event (never by adding 1 locally,
  so a count read and a broadcast that cross cannot count a request twice); every read of the lists on the Friends page
  (on open, on Try again and the live ones) sets it from the Incoming list; the player's own accept, decline (a 404 on
  either too) or accepting send lowers it by one, never below 0 (the set and each lowering read the count again when a
  read was in flight), except an accepting send of a request the Incoming list does not hold (not read yet, or taken
  away by a live read), which reads the count again (`friends.refreshCount()`), and an accept or decline whose row a
  live read already took away, which lowers nothing. The lists on `/friends` are live: a request that arrives or is
  cancelled changes Incoming and the badge, an accept or a decline takes the row out of the sender's Outgoing (an accept
  also puts the new friend in both Friends lists), and a removed friend leaves the other player's list, all without a
  reload; after a reconnect they are read again. Notifications: a new request notifies
  the receiver ("<name> sent you a friend request.", with Accept and Decline, leading to `/friends?tab=requests`); an
  accept and an accepting send notify the original sender ("<name> accepted your friend request."), never the player
  who answered; decline, cancel and remove notify nobody. Once the request is answered the receiver's entry stays,
  without buttons, and says what happened: "Accepted.", "Declined.", "Request cancelled." or "No longer pending."
  (an Accept or Decline that finds no pending request). The sender's account delete deletes the entry, live. A new
  request deletes the receiver's earlier request entries from that sender, so a send and cancel loop leaves at most
  one and can't push other entries (an open Invite) out of the newest 50. Known limitation: entries of requests
  answered before #72 have no outcome and keep their buttons until the first click, which answers 404 and closes them
  as "No longer pending." (no backfill).
- Friend profile (new, #53): `/friends/<id>` shows an accepted friend's matches played, best and average match, best
  single play per game and the battle record of the pair next to the player's own. It adds no rule. The friend's figures
  count ranked plays only (a play made as a guest is shown to no other player); the player's own count every play.
- The notifications bell, the Live connection row on Account and the realtime connection are new and add no rule.
  Every live `notification.created` rings the bell: the icon shakes (not under reduced motion) and a chime plays only
  with Sound on and only once the player has acted on the page (a running audio context; before that it is skipped,
  not saved for later); items loaded with the list never ring. A friend request and a versus challenge can be answered
  from their entry (#72): Accept on a challenge enters the battle like the invite banner, Decline stays on the page,
  and a tap on the entry itself closes the list and opens `/friends?tab=requests` or `/versus`. An entry can be deleted
  on its own, or all of them with "Delete all" after a confirm; the player's other tabs and devices follow.
- Associations pool and metadata (new, #89; content #122): the pool is hand-written off-pitch trivia only (stories,
  quirks, jobs, films, songs, stadium names, nicknames; a stat may be in a clue, never a stats-only puzzle), 100 puzzles
  at most, every column with 2 sources; the puzzles generated from the catalogue (#89) are retired and nothing writes
  Associations puzzles any more. Every Associations puzzle has a difficulty (1 easy, 2 medium, 3 hard) and tags that count towards its scopes like its other
  links (nation and stadium tags never do). Neither reaches the browser, and no player sees or chooses them: a round
  still picks one published puzzle at random, with no difficulty mix. Rules, texts of the round, scoring, layout and
  `AnswerMatcher` are unchanged. Every clue reads alone (#125): it is true and unambiguous as the first or only open
  clue of its column and refers to no other clue. No clue names or implies what the final names (#136): no keyword of the
  final, and no tied fact (the event, club, nation, competition or property the final states, under any wording);
  hand-checked rules in the pack README. A puzzle with a clue no sourced replacement was found for leaves the pack; none did, all 91 remain.
- The Install app button (Home, Account) and the offline screen of the service worker (#63) are new and add no rule.
  The worker enables no offline play: answers are checked on the server and nothing about a round is stored on the
  device.
- Search and link previews (new, #65): the public pages (`/`, `/games/<key>`, `/privacy`, `/terms`) carry a
  server-rendered title, description, canonical, Open Graph and Twitter card; `/` is "Footy Knowledge – Football
  quiz" with "Footy Knowledge is a football quiz in five games: Longest Word, Connections, Quickfire, Step by Step and
  Associations.", a game page "<title> – Footy Knowledge" with the `GAMES` description. Every other page is
  noindex. A path the SPA has no page for answers 404 with the shell (the SPA still redirects it as before), and
  `/versus/<digits>` answers 200 whether or not the battle exists. Outside production every response is noindex and
  robots.txt disallows everything. The SPA keeps the server's title while the player stays on the path the server
  rendered, sets `document.title` to "Footy Knowledge" once a navigation (a redirect included, e.g. a guest's
  `/account` to `/register`) lands on any other path, and restores the server's title when a navigation lands on
  the rendered path again (`/privacy`, `/terms`, Back to `/privacy`).
- Versus (new, #39): a player challenges another by account email or player ID to a 1v1 battle over the classic match
  (all five games, Longest Word, Connections, Quickfire, Step by Step, Associations). It adds no rule, text or score to
  the five games: both players get the same puzzles, letters and orders and play at their own pace in any order. The
  original has no versus mode, so every versus text comes from the issue.
  - A battle never counts in the match values, `per_game` or `games` of `/api/me/stats`, in `/api/me/games`, the match
    leaderboard, Home or a game's single board; it has its own history (`GET /api/me/versus`) and stats
    (`/api/me/versus/stats`: played, won, drawn, lost, points), and `/api/me/stats` carries its totals and form under
    `versus` and `form` (#74).
    Abandoned battles count in none of the stats and are listed in the history as "Abandoned".
  - Invites: 15 s, 5 a minute per player (Rematches share the counter), no email, one open invite per player (sent or
    received), a refusal creates no invite and no bell entry. The invited player must have a socket open ("<B> is
    offline." also when the realtime server cannot say). The invite starts nothing else: a solo match in progress stays
    in progress and resumes after the battle.
  - Full Time in a battle finishes the player's own play and starts the 2 minute finish deadline for the other player (when
    that player finishes inside it the result is declared at once); the unfinished player's score so far stands at the
    deadline. The
    higher total wins, equal totals are a draw. A forfeit loses whatever the totals.
  - Disconnect: a closed socket marks the player away 3 s after the drop (`drop_check_seconds`, so a reload shows
    nothing), a missing heartbeat for 10 s too; the reconnect window is 30 s counted from the drop (or from the end of
    the heartbeat timeout). A player back inside it continues the same rounds, score and clocks; the Longest Word clock
    keeps running on server time while away. Not back in time: a loss by disconnect (shown as "Forfeit" in the history);
    both players away and neither back: abandoned, no winner.
  - Reloading or reopening the app during a battle redirects to `/versus/play` from any screen of the shell.
  - A Rematch is a new invite to the same opponent with new puzzles: it repeats none of the previous battle's puzzles
    (nor its Longest Word seed word) when enough others exist, else it is a fresh random pick.
  - Deleting an account (soft delete): its pending invites close, a running battle ends as a forfeit by that player, and
    every battle stays for the opponent with the name "Deleted player". The delete confirm reads "Delete your account?
    Your games and scores are deleted with it. Battles stay in your opponents' history as Deleted player. This cannot
    be undone."
  - Versus needs the `reverb` and `queue` services: the invite, the deadlines and the disconnect timers are delayed
    queue jobs and fire with no browser open; the battle's screens react to events on the player's private channel.
- Playing without an account (new, #51): a visitor plays matches and single plays as a guest; it adds no rule, text or
  score to the five games. The guest is created on the first visit to a page of the shell that needs no account (for
  `/` and a game's page see the public pages, #64, below). Guests get Home, Games, Leaderboard, Stats (their own plays,
  no versus parts) and the play screens; Account, Friends and Versus send a guest to Register; there is no
  notifications bell, realtime connection or "Report a problem".
  - A guest's plays are unranked (`plays.ranked` false): on no board, match or single game, for any viewer, also after
    sign-up. They count in the player's own Stats page (its solo games, match and per-game figures) and a game's single
    best and history, and so in
    the confetti rule (owner decision). The percentile population is accounts only.
  - Signing up in the same browser (email and password, or Google) turns the guest into the account, so its plays,
    finished and in progress, are the account's. Logging in to an existing account moves nothing.
  - A guest not seen for 30 days is deleted with its plays (`guests:prune`, daily).
- Public landing page and game pages (new, #64): they add no rule and no game text (one text per game, `games.json`;
  the line under the h1 of `/` is #65's `/` description). A visitor (no session) at `/` or `/games/<key>` gets the
  server page, which stays (owner decision 2026-12-05; #51 replaces the #64 issue's "playing requires an account"):
  Play starts a guest match or single play at once, with no login. Reading `/` or a game's page makes no guest row;
  opening `/play` or `/games/<key>/play`, where the Play links lead, makes one, also for a crawler that runs
  JavaScript. A guest and an account get Home and the game's page of the app. A visitor inside the app (Log in,
  Register, `/privacy`, `/terms`) who follows a link to `/` or `/games/<key>` loads the server page. An unknown key
  stays a 404 with the shell.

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
  - Playwright 1.65.1 Chromium 159.0.8154.6 (desktop and Pixel 7): `typeof document.startViewTransition`
    is `'function'`; a transition ran its update and `finished` resolved. With `reducedMotion: 'reduce'` the API is
    still there, so the wrapper checks reduced motion itself.
- CSS ships as one file (`build.cssCodeSplit: false`): split per chunk it was 27 files, about 23 kB gzip in all
  against 13 kB as one body. Two build plugins in `src/vite.config.ts` go with it: `footy:css-on-entry` puts the
  file on the entry chunk so Laravel's `@vite` links it, and `footy:dev-kit-css-in-chunk` keeps the dev kit's styles
  in its lazy chunk. `componentIdGenerator` gives scoped styles short ids (about 350 B gzip).
- lucide-vue-next stays at 1.0.0 (owner decision), although npm marks it deprecated ("Package deprecated. Please use
  @lucide/vue instead.", `npm view lucide-vue-next@1.0.0 deprecated`).
- Real devices: open: owner to check the dock input scrolled above the keyboard and the frame rate on a real iPhone
  and a real Android phone.
