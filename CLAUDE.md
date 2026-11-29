# Footy Knowledge

Single-player football quiz: Laravel 13 (PHP 8.5) API + Vue 3 SPA (inside Laravel, `src/resources/js`), MySQL 9.5,
Docker, served by the shared Traefik at https://local-footy-knowledge.com. Setup and aliases: `README.md`.

## Rules

- `docs/reference/artifact.html` (the original single-file quiz) is the source of truth for rules, texts, scoring and
  CSS. A difference from it is a bug unless written down as a decision here.
- Answers never reach the browser before they are revealed: `Puzzle::$solution` and `Round::$secret` are hidden from
  serialisation (tested). Keep it that way for every new field and endpoint.
- Catalogue writes go through `App\Catalogue\EntityWriter`; `puzzle_entities` is derived, never written by hand.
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
  walked in the browser. Never delete tests with the behaviour they cover while the frontend still calls it.
- Never guess a checkable fact (versions, tags, commands, ports): check it at the source or with a real run.
- Everything runs in the compose services; nothing is installed on the host.
- No AI attribution anywhere: commits, comments, docs.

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
docker compose run --rm artisan db:seed --force                             # content pack sync, then catalogue sync (idempotent)
./e2e.sh                                                                    # Playwright browser tests (stack must be up)
```

## Layout

- `src/app/Enums/`: every category column (varchar in MySQL, backed enum cast on the model).
- `src/app/Models/`: catalogue (`Entity` + `Person`, `Club`, `Nation`, `Stadium`, `Competition`, `EntityAlias`,
  `Spell`, `ClubStadium`, `Honour`), content (`Puzzle`, `PuzzleEntity`, `LexiconWord`, `WordSuggestion`,
  `ContentReport` on `content_reports`, status `ReportStatus`), play (`RoundSet`, `Round`, `RoundPuzzle`, `Play`,
  `PlayRound`, `Guess`, `Duel`, `LeaderboardEntry`).
- `src/app/Catalogue/`: `EntityWriter` (`create()`, `findOrCreate()` (merges aliases), `syncByQid()` (the pack
  sync), `syncCatalogue()`, `replaceSpells()`, `replaceClubStadiums()`), `CatalogueSnapshot` (loads and validates
  the snapshot, every error in one run), `CatalogueSync` (one transaction, writes only what differs), `Fetch/`
  (`CatalogueFetcher`, `TeamClassifier`, `PositionResolver`, `SnapshotWriter`; used only by `catalogue:fetch`).
  Commands `catalogue:sync`, `catalogue:fetch` in `src/app/Console/Commands/`. `Position` enum in `src/app/Enums/`.
- `src/app/Content/`: `ContentPack` (loads and validates the pack, every error in one run), `ContentSync` (one
  transaction: create, update, supersede, retire puzzles; enable, disable words), `SyncReport`, `Wikidata/` (client:
  User-Agent contact `CONTENT_CONTACT_EMAIL`, else the repo URL; retries 429, 502, 503, 504, maxlag; paced), `Drafting/` (Phase
  2 drafters, write only into `database/content/drafts/`). Commands `content:sync`, `content:reports`,
  `content:draft-people|winners|results` in `src/app/Console/Commands/`.
- `src/app/Game/`: the game API. `GameService` (start, current, refresh, finish, act under a row lock) stores a solo
  game as a `RoundSet` (kind solo) with one `Play`; `Rounds/` has one handler per game (`prepare`, actions, `view`,
  `score`) and `Rounds` (play order, API keys: `longest_word`, `connections`, `quickfire`, `steps`, `associations`).
  Every answer is written to `guesses`; Longest Word's "count it" writes a pending `word_suggestions` row.
- `src/app/Http/`: `Controllers/Api/` (auth, games, one controller per game, `ReportController` for "Report a
  problem", leaderboard, my games), `Requests/Game/`, `Resources/GameResource` (the whole game as the player may
  see it), `Policies/PlayPolicy`.
- `src/app/Puzzles/`: one schema per game, `PuzzleValidator` (runs on `Puzzle` saving), `PuzzleLockedException`.
- `src/app/Support/`: `TextNormalizer` (norm, lexiconWord) and `AnswerMatcher` (lev, near, isName, hasKeys). Their
  expected values in `src/tests/Fixtures/matching.json` come from running the original JavaScript in Node.
- `src/e2e/`: Playwright specs (`auth`, `game`, `content`, `report`) and `support.ts` (accounts on `@e2e.test`,
  answers read from the pack files in `src/database/content/`, a fixture that fails a test on console errors,
  unexpected API errors or "Something went wrong").
  `e2e.sh` builds the frontend, runs them in the `e2e` compose service (desktop and mobile Chromium) and then
  `artisan e2e:prune` deletes the test accounts.
- `src/database/content/`: the content pack (six JSON files, `README.md`, `drafts/` that `content:sync` never reads).
- `src/database/catalogue/`: the Wikidata catalogue snapshot (`nations`, `stadiums`, `clubs`, `people` `.jsonl`,
  `README.md`).
- `src/database/seeders/`: `ContentPackSeeder` and then `CatalogueSeeder` (run by `db:seed`: the `content:sync` and
  `catalogue:sync` syncs), `PrototypeContentSeeder`
  (from `data/prototype.json`; only the Pest fixture behind `seedContent()`), `PlaytestUserSeeder` (a local test
  account for browser checks; not run by `db:seed`).
- `src/tests/`: `TestCase` fakes every HTTP request (`Http::preventStrayRequests()`) and `Sleep`, and points
  `content.catalogue_path` at `tests/Fixtures/catalogue/empty`: no test reaches Wikidata or waits. Fetch tests serve
  the recorded answers in `tests/Fixtures/catalogue/wikidata/`.
- `src/resources/js`: the Vue app from the first version (`api.ts`, `router.ts`, `stores/`, `pages/`,
  `components/games/`). `resources/css/app.css` is the original CSS plus the
  app-only part at its end.

## Decisions that differ from the original

- Content lives in MySQL and every game picks one set or puzzle per game at random (the original always used the
  first); Quickfire asks its 10 questions in random order.
- Opening Full Time finishes the game; with rounds still open the player confirms first. A finished game is read only.
- Longest Word: a submit is accepted up to 3 s after the clock runs out (network latency); later, the round ends with
  no word the next time the game is read.
- The name in the score bar is the account name, not an input.
