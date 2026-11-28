# Footy Knowledge

Single-player football quiz: Laravel 13 (PHP 8.5) API + Vue 3 SPA (inside Laravel, `src/resources/js`), MySQL 9.5,
Docker, served by the shared Traefik at https://local-footy-knowledge.com. Setup and aliases: `README.md`.

## Rules

- `docs/reference/artifact.html` (the original single-file quiz) is the source of truth for rules, texts, scoring and
  CSS. A difference from it is a bug unless written down as a decision here.
- Answers never reach the browser before they are revealed: `Puzzle::$solution` and `Round::$secret` are hidden from
  serialisation (tested). Keep it that way for every new field and endpoint.
- Catalogue writes go through `App\Catalogue\EntityWriter`; `puzzle_entities` is derived, never written by hand.
- Tests run on MySQL only (`phpunit.xml` pins it): SQLite doesn't enforce the composite foreign keys the same way.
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
docker compose run --rm artisan db:seed --force                             # prototype content (idempotent)
```

## Layout

- `src/app/Enums/`: every category column (varchar in MySQL, backed enum cast on the model).
- `src/app/Models/`: catalogue (`Entity` + `Person`, `Club`, `Nation`, `Stadium`, `Competition`, `EntityAlias`,
  `Spell`, `ClubStadium`, `Honour`), content (`Puzzle`, `PuzzleEntity`, `LexiconWord`, `WordSuggestion`), play
  (`RoundSet`, `Round`, `RoundPuzzle`, `Play`, `PlayRound`, `Guess`, `Duel`, `LeaderboardEntry`).
- `src/app/Catalogue/EntityWriter.php`: `create()` and `findOrCreate()` (merges aliases).
- `src/app/Puzzles/`: one schema per game, `PuzzleValidator` (runs on `Puzzle` saving), `PuzzleLockedException`.
- `src/app/Support/`: `TextNormalizer` (norm, lexiconWord) and `AnswerMatcher` (lev, near, isName, hasKeys). Their
  expected values in `src/tests/Fixtures/matching.json` come from running the original JavaScript in Node.
- `src/database/seeders/`: `PrototypeContentSeeder` (from `data/prototype.json`), `PlaytestUserSeeder` (a local test
  account for browser checks; not run by `db:seed`).
- `src/resources/js`: the Vue app from the first version (`api.ts`, `router.ts`, `stores/`, `pages/`,
  `components/games/`); its game calls wait for the game API. `resources/css/app.css` is the original CSS plus the
  app-only part at its end.

## Decisions that differ from the original

The game decisions below came from the first version of the game API and carry over when it is rebuilt.


- Content lives in MySQL and every game picks one set or puzzle per game at random (the original always used the
  first); Quickfire asks its 10 questions in random order.
- Opening Full Time finishes the game; with rounds still open the player confirms first. A finished game is read only.
- Longest Word: a submit is accepted up to 3 s after the clock runs out (network latency); later, the round ends with
  no word the next time the game is read.
- The name in the score bar is the account name, not an input.
