# Footy Knowledge

Single-player football quiz: Laravel 13 (PHP 8.5) API + Vue 3 SPA (inside Laravel, `src/resources/js`), MySQL 9.5,
Docker, served by the shared Traefik at https://local-footy-knowledge.com. Setup and aliases: `README.md`.

## Rules

- `docs/reference/artifact.html` (the original single-file quiz) is the source of truth for rules, texts, scoring and
  CSS. A difference from it is a bug unless written down as a decision here.
- Answers never reach the browser before they are revealed. Every round `view()` returns only what the player may see;
  the feature tests assert it. Keep it that way for every new field.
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
docker compose run --rm artisan db:seed --force                             # game content (idempotent)
```

## Layout

- `src/app/Game/Rounds/{LongestWord,Connections,Quickfire,Steps,Associations}Round.php`: one class per game:
  `start()` picks content and the empty state, action methods change `state` and throw `RoundActionException`
  (409 conflict, 422 invalid), `view()`, `score()`, `max()`, `isCompleted()`, `tick()` (Longest Word's clock).
- `src/app/Game/GameService.php`: start (finishes the game in progress), refresh (lazy clock expiry), act (lock, tick,
  action, score sync, auto-finish when all five rounds are completed), finish.
- `src/app/Game/Support/`: `AnswerNormalizer` (norm), `AnswerMatcher` (lev, near, isName, hasKeys), `Dictionary`.
  Their expected values in `src/tests/Fixtures/matching.json` come from running the original JavaScript in Node.
- `src/config/game.php`: the scoring constants.
- `src/app/Http/Controllers/Api/`: thin controllers; FormRequests in `src/app/Http/Requests/`.
- `src/resources/js`: `api.ts`, `router.ts`, `stores/` (auth, game, confirm), `pages/`, `components/`,
  `components/games/`. `resources/css/app.css` is the original CSS plus the app-only part at its end.

## Decisions that differ from the original

- Content lives in MySQL and every game picks one set or puzzle per game at random (the original always used the
  first); Quickfire asks its 10 questions in random order.
- Opening Full Time finishes the game; with rounds still open the player confirms first. A finished game is read only.
- Longest Word: a submit is accepted up to 3 s after the clock runs out (network latency); later, the round ends with
  no word the next time the game is read.
- The name in the score bar is the account name, not an input.
