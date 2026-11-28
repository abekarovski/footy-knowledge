# Footy Knowledge

Single-player football quiz: Laravel 13 (PHP 8.5) API + Vue 3 SPA (inside Laravel, `src/resources/js`), MySQL 9.5,
Docker, served by the shared Traefik at https://local-footy-knowledge.com. Setup and aliases: `README.md`.

## Rules

- `docs/reference/artifact.html` (the original single-file quiz) is the source of truth for rules, texts and scoring,
  not for look and CSS (those follow the issue that changes them). A difference from it in rules, texts or scoring is a
  bug unless written down as a decision here.
- Answers never reach the browser before they are revealed: `Puzzle::$solution` and `Round::$secret` are hidden from
  serialisation (tested). Keep it that way for every new field and endpoint.
- Catalogue writes go through `App\Catalogue\EntityWriter`; `puzzle_entities` is derived, never written by hand.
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
docker compose run --rm artisan db:seed --force                             # prototype content (idempotent)
./e2e.sh                                                                    # Playwright browser tests (stack must be up)
```

## Layout

- `src/app/Enums/`: every category column (varchar in MySQL, backed enum cast on the model).
- `src/app/Models/`: catalogue (`Entity` + `Person`, `Club`, `Nation`, `Stadium`, `Competition`, `EntityAlias`,
  `Spell`, `ClubStadium`, `Honour`), content (`Puzzle`, `PuzzleEntity`, `LexiconWord`, `WordSuggestion`), play
  (`RoundSet`, `Round`, `RoundPuzzle`, `Play`, `PlayRound`, `Guess`, `Duel`, `LeaderboardEntry`).
- `src/app/Catalogue/EntityWriter.php`: `create()` and `findOrCreate()` (merges aliases).
- `src/app/Game/`: the game API. `GameService` (start, current, refresh, finish, act under a row lock) stores a solo
  game as a `RoundSet` (kind solo) with one `Play`; `Rounds/` has one handler per game (`prepare`, actions, `view`,
  `score`) and `Rounds` (play order, API keys: `longest_word`, `connections`, `quickfire`, `steps`, `associations`).
  Every answer is written to `guesses`; Longest Word's "count it" writes a pending `word_suggestions` row.
- `src/app/Http/`: `Controllers/Api/` (auth, games, one controller per game, leaderboard, my games),
  `Requests/Game/`, `Resources/GameResource` (the whole game as the player may see it), `Policies/PlayPolicy`.
- `src/app/Puzzles/`: one schema per game, `PuzzleValidator` (runs on `Puzzle` saving), `PuzzleLockedException`.
- `src/app/Support/`: `TextNormalizer` (norm, lexiconWord) and `AnswerMatcher` (lev, near, isName, hasKeys). Their
  expected values in `src/tests/Fixtures/matching.json` come from running the original JavaScript in Node.
- `src/e2e/`: Playwright specs (`auth`, `game`) and `support.ts` (accounts on `@e2e.test`, answers read from
  `prototype.json`, a fixture that fails a test on console errors, unexpected API errors or "Something went wrong").
  `e2e.sh` builds the frontend, runs them in the `e2e` compose service (desktop and mobile Chromium) and then
  `artisan e2e:prune` deletes the test accounts.
- `src/database/seeders/`: `PrototypeContentSeeder` (from `data/prototype.json`), `PlaytestUserSeeder` (a local test
  account for browser checks; not run by `db:seed`).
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

## Frontend spikes (#13)

Measured on the issue branch with motion-v 2.13.0, Vite 8.4.0 (rolldown 1.3.4), gzip -9 in the `npm` container. Test
import: `<LazyMotion :features="domAnimation"><m.div :animate="{ opacity: 1 }" /></LazyMotion>` in the lazy
`pages/Leaderboard.vue`, removed again.

- motion-v weight:
  - Without motion-v: entry `app-Cmh85zWH.js` 60 420 B, `Leaderboard-CQlZbjLf.js` 911 B.
  - Today's `vite.config.ts` (no chunk groups): motion-v is inlined into the lazy page, `Leaderboard-U-yBwGQN.js`
    32 150 B (+31 239 B). Entry `app-Bbcb1gzd.js` 60 482 B; motion-v is not in the entry closure.
  - The planned group as is,
    `{ name: 'motion', test: /node_modules[\\/](motion-v|framer-motion|motion-dom|motion-utils|hey-listen)[\\/]/ }`:
    `motion-C2ZNGgnW.js` 54 270 B and it is in the entry closure (entry `app-Bzh6L-Zi.js` 38 062 B imports
    it; closure 92 332 B). `includeDependenciesRecursively` defaults to `true` (rolldown typings), so the group also
    takes `@vue/runtime-core`, `@vue/reactivity` and `@vue/shared` (seen in the sourcemaps).
  - The same group with `codeSplitting.includeDependenciesRecursively: false`: `motion-YSzUHvRl.js` 31 307 B
    (motion-v, framer-motion, motion-dom, motion-utils, hey-listen only), not in the entry closure; entry
    `app-Cs51EC8o.js` 60 502 B. The rolldown typings recommend `preserveEntrySignatures: false | 'allow-extension'`
    and `output.strictExecutionOrder: true` with it. Only the build was checked, not the page running.
  - `:features="() => import('motion-v').then((x) => x.domAnimation)"` (with that config) gives no separate features
    chunk: `motion-Cz0MTgYB.js` 31 320 B. `domAnimation` comes from the same `motion-v` module.
  - `@vueuse/core` was in no chunk of these builds. Vite's own build report shows other gzip numbers than gzip -9
    (baseline entry: 61.32 kB in the report, 60 420 B with gzip -9).
- View transitions:
  - vue-router 5.5.3: `RouterLink` and `useLink` take `viewTransition?: boolean` (`dist/index-IHOZ_27k.d.ts:1960`,
    `:2052`). Only the link's `navigate(e)` uses it (`dist/RouterLink-TyasWdjU.js:356-360`): it calls `router.push`
    (or `replace`) and, when `"startViewTransition" in document`, `document.startViewTransition(() => p)` with the
    push promise. That covers link clicks and `navigate` from `<RouterLink custom v-slot>`. `router.push` itself
    has no view transition (`dist/vue-router.js`: no `startViewTransition`) and the link does not check reduced
    motion. Programmatic `router.push` and round changes need the `fx/viewTransition.ts` wrapper.
  - Playwright 1.65.1 Chromium 159.0.8154.6 (`chromium` and `mobile` projects): `typeof document.startViewTransition`
    is `'function'`; a transition ran its update and `finished` resolved. With `reducedMotion: 'reduce'` the API is
    still there, so the wrapper checks reduced motion itself.
- Real devices: open: owner to check the dock above the keyboard and the frame rate on a real iPhone and a real
  Android phone.
