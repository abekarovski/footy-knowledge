# Footy Knowledge

A football quiz in five games (Longest Word, Connections, Quickfire, Step by Step, Associations): solo with accounts
and leaderboards, plus 1v1 duels. Laravel 13 API with a Vue 3 single-page app, MySQL 9.5, all in Docker behind the
shared Traefik at https://local-footy-knowledge.com.

Status: accounts, the data layer (catalogue, puzzles, lexicon, plays, duels, leaderboards) and solo play (all five
games, leaderboard, my games) work. Duels, the daily set and the leaderboard_entries boards are not built yet.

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
run again: env files, keys and data are never overwritten. A local run:

1. copies the `*.example` env and label files that are missing,
2. generates `docker-compose.yml` from `docker/compose/docker-compose.<env>.yml`,
3. creates `../logs/footy-knowledge/{php,nginx,mysql}`,
4. adds the hosts entry and the shell aliases,
5. starts Traefik (`~/Projects/traefik/init.sh`) when it is not running, creates the `footy-knowledge` network and
   connects Traefik to it,
6. picks free host ports (`NGINX_HTTP_PORT` from 8090, `MYSQL_PORT` from 3309) into `.env`,
7. builds the images, runs `composer install`, `npm ci`, `npm run build`, generates the app keys when empty, migrates,
   seeds the prototype content (idempotent),
8. starts the stack and checks `http://localhost:$NGINX_HTTP_PORT/up` and `https://local-footy-knowledge.com/up`.

Traefik serves its default certificate, so the browser shows a certificate warning for local-footy-knowledge.com: accept it
once. Log in only works on https://local-footy-knowledge.com (the session cookie is secure and bound to that domain);
`http://localhost:8090` is for health checks.

## Services

| Service | What it is |
|---|---|
| `nginx` | Serves `src/public` and passes PHP to `php`; carries the Traefik labels. Host port `NGINX_HTTP_PORT`. |
| `php` | PHP 8.5 FPM (bcmath, intl, mbstring, opcache, pcntl, pdo_mysql, zip; Xdebug installed, off by default). |
| `mysql` | MySQL 9.5, data in the `footy-knowledge-db` volume. Host port `MYSQL_PORT`. |
| `mysql-testing` | MySQL for the test suite, data in tmpfs. |
| `composer`, `artisan`, `npm` | One-off tool containers (`docker compose run --rm <service> ...`). |
| `e2e` | Playwright (Chromium) for the browser tests; profile `e2e`, started by `./e2e.sh`. |

## Aliases

Installed by `init.sh` (open a new terminal or `source ~/.bash_aliases`):

| Alias | Runs |
|---|---|
| `d-footy` | `cd` into the checkout |
| `start-footy` / `stop-footy` | `docker compose up -d` (and reconnect Traefik) / `docker compose down` |
| `artisan-footy ...` | `php artisan ...` |
| `composer-footy ...` | `composer ...` |
| `npm-footy ...` | `npm ...` (e.g. `npm-footy run build`, `npm-footy run build -- --watch`) |
| `test-footy` | the Pest suite against `mysql-testing` |
| `pint-footy` | Pint (add `--test` to only check) |
| `stan-footy` | Larastan (level 6, `app` and `database`) |

## Frontend

Vue 3 + TypeScript + vue-router + pinia + axios in `src/resources/js`, built by Vite into `src/public/build` (not
committed). After a change run `npm-footy run build`, or keep `npm-footy run build -- --watch` running.
`npm-footy run typecheck` runs `vue-tsc`. Plain CSS on design tokens (`src/resources/css/tokens.css`, `base.css`),
dark only, no UI framework; motion-v (animation), @vueuse/core, canvas-confetti and lucide-vue-next (icons). The file
layout and the frontend rules are in `CLAUDE.md`.

Screens:

- Home (`/`): "Continue match" with rounds done and score, or "Kick off"; New game; the last five results, the top
  three of the leaderboard and the player's stats (played, best, average).
- The match (`/play`): score bug, round rail (one pip per game plus Full Time), the board on the stage, status line,
  main action and answer input in the dock; from 1024 px the round list and a side panel with the rule, tried guesses
  and the top five. A round intro the first time a round opens, a result plate at its end, Full Time with the total,
  one bar per round and confetti on a personal best.
- Leaderboard (`/leaderboard`, podium for the top three, the player's rows marked), My games (`/history`, one card
  per game, 10 per page), Log in and Register.
- Navigation: a bottom bar on phones (hidden during the match), a left rail from 1024 px; Account holds Log out and
  the Sound switch (off by default).
- `/dev/kit` (local environment only): every interface part in every state.

## Tests

- `test-footy`: Pest against `mysql-testing` (API, data layer, matching).
- `./e2e.sh [playwright args]`: browser tests in `src/e2e` against the running app at
  https://local-footy-knowledge.com, in the Playwright projects `chromium` (desktop) and `mobile` (Pixel 7), both with
  reduced motion, and `motion` (Pixel 7, motion on). Each test registers its own `@e2e.test` account; the script
  deletes them afterwards (`artisan e2e:prune`). Report: `src/storage/e2e/report/index.html`.
- `./e2e.sh --update-snapshots --grep @visual`: regenerates the screenshot baselines
  (`src/e2e/visual.spec.ts-snapshots/`, chromium).

## Data layer

Three layers of tables (migrations in `src/database/migrations/`):

- **Catalogue**: `entities` (person, club, nation, stadium, competition) with one child table per kind (`people`,
  `clubs`, `nations`, `stadiums`, `competitions`). A child row can only point at an entity of its kind: its `kind`
  column is a stored generated constant inside a composite foreign key to `entities (id, kind)`. `entity_aliases`
  holds every accepted spelling of an entity (one alias of type `name` per entity), shared by all games. Facts:
  `spells`, `club_stadiums`, `honours`. Nothing in the catalogue cascades on delete.
- **Content**: `puzzles` (one row per Connections set, Quickfire question, Step by Step or Associations puzzle) with
  `content` (what a player sees) and `solution` (never serialised); `puzzle_entities` is derived from the solution on
  every save. `lexicon_words` is the Longest Word word list; `word_suggestions` are player-suggested words for review.
- **Play**: `round_sets` (solo, duel, daily) with `rounds` and `round_puzzles`; `plays`, `play_rounds`, `guesses`;
  `duels`; `leaderboard_entries`.

Rules enforced in code:

- `App\Catalogue\EntityWriter` is the only way to write entities: the entity, its child row and its name alias go in
  one transaction.
- `App\Puzzles\*Schema` validate `content` and `solution` per game on every save (`ValidationException`).
- A puzzle used by a round is frozen: changing its `content` or `solution` throws `PuzzleLockedException`; save the
  edit as a new puzzle with `supersedes_id` and retire the old one.
- `App\Support\TextNormalizer::norm()` is the prototype's `norm()`; `lexiconWord()` gives the 2 to 12 letter A-Z
  form Longest Word uses.

## Content

`src/database/seeders/data/prototype.json` is the prototype's `DATA` object verbatim, extracted by evaluating it from
`docs/reference/artifact.html`:

```bash
docker compose run --rm -T --no-deps --entrypoint node npm -e "$(cat docs/reference/extract-data.cjs)" \
    < docs/reference/artifact.html > src/database/seeders/data/prototype.json
```

`PrototypeContentSeeder` (run by `db:seed`) imports it: 49 entities with 70 aliases,
16 published puzzles and 101 Longest Word words. It is idempotent: a second run changes no row.
