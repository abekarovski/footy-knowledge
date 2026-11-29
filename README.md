# Footy Knowledge

A football quiz in five games (Longest Word, Connections, Quickfire, Step by Step, Associations): solo with accounts
and leaderboards, plus 1v1 duels. Laravel 13 API with a Vue 3 single-page app, MySQL 9.5, all in Docker behind the
shared Traefik at https://local-footy-knowledge.com.

Status: accounts, the data layer (catalogue, puzzles, lexicon, plays, duels, leaderboards), solo play (all five
games, leaderboard, my games), the content pack with its sync and "Report a problem" work. Duels, the daily set and
the leaderboard_entries boards are not built yet.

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
   seeds (`db:seed` syncs the content pack and loads the catalogue snapshot, idempotent),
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
  `src/` (git-ignored), which `deploy/deploy.sh`, `docker compose up -d` and `docker compose restart` don't touch.
  Only `off` (`artisan up`) removes it.
- Local maintenance must be off before `./e2e.sh`: with it on every page answers 503, and `maintenance.spec.ts`
  stops when `src/storage/framework/down` already exists.

## Data layer

Four layers of tables (migrations in `src/database/migrations/`):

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
  `content` (what a player sees), `solution` and `context_id` (the competition, edition, club or national team the
  puzzle is about), both never serialised; `puzzle_entities` is derived from the solution and the context on every
  save (the context with role `context`). `lexicon_words` is the Longest Word word list; `word_suggestions` are
  player-suggested words for review.
- **Scopes**: `scopes` (`slug`, `name`, `kind` competition, nation, club or era, the anchor `entity_id`, whose kind
  the database checks against `kind`, and an era's `from_year`/`to_year`), from the pack's `scopes.json`.
  `scope_entities` (the entities inside a scope) and `puzzle_scopes` (the puzzles that belong to it) are derived by
  `App\Scopes\ScopeResolver`, never written by hand.
- **Play**: `round_sets` (solo, duel, daily; nullable `scope_id`, the scope its puzzles came from) with `rounds` and
  `round_puzzles`; `plays`, `play_rounds`, `guesses`; `duels`; `leaderboard_entries`.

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
- A puzzle (of any status) belongs to a scope when it links at least one person, club, national team, competition
  or edition (any role, `context` included) and every one of them is in the scope. Nation and stadium links never
  decide. A game with a `scope_id` picks only published puzzles of that scope; no player can choose a scope yet.

## Content

The live quiz content (catalogue entities, Quickfire questions, Connections sets, Step by Step and Associations
puzzles, Longest Word words, scope definitions) is the content pack in `src/database/content/`: `entities.json`,
`quickfire.json`, `connections.json`, `step_by_step.json`, `associations.json`, `words.json`, `scopes.json`. A puzzle
may name a `context` (the QID of the competition or club it is about). Its `README.md` has the file format, the
source rules and the reviewer checklist. Content changes go only through the pack and a reviewed pull request; never
edit puzzles or words in the database by hand.

```bash
docker compose run --rm artisan content:sync --dry-run                # validate, print what would change, write nothing
docker compose run --rm artisan content:sync --dry-run --check-qids   # also compare every entity with Wikidata
docker compose run --rm artisan content:sync                          # write the changes
docker compose run --rm artisan content:sync --path=<dir>             # sync another pack directory
```

`--path` is a path inside the container, where `src/` is `/var/www/html`.

`content:sync` validates the whole pack first: a pack with errors is refused with every error listed and nothing is
written; warnings (a `facts_as_of` older than `content.stale_after_days`, 90; a Wikidata mismatch) are printed and
the sync goes on. Then, in one transaction, it brings the database in line with the pack and prints one line per
section (`entities`, `quickfire`, `connections`, `step_by_step`, `associations`, `words`, `scopes`), e.g.
`quickfire: 2 created, 1 retired, 7 unchanged`, followed by the `scope_entities` and `puzzle_scopes` lines of the
scope resolution (not on a dry run):

- entities are matched by `wikidata_qid` (`EntityWriter::syncByQid()`): created, or name and aliases updated;
- a new puzzle key is created and published; a changed `facts_as_of` or `context`, or a changed content or answer
  of a puzzle no round has used, updates the row in place; a changed content or answer of a played puzzle creates a
  new published row with `supersedes_id` and retires the old one; a key that left the pack is retired, never
  deleted;
- scopes are matched by `slug`: created or updated, never deleted (a round set may reference one);
- a new word is created (`source` `seed`), a disabled one that is back in the pack is enabled, a word that left the
  pack is disabled and its row kept.

A second run with the same pack reports only `unchanged` and writes nothing. `--check-qids` sends requests to
Wikidata with the User-Agent `FootyKnowledge/1.0 (<contact>)` Wikimedia asks for: the contact is
`CONTENT_CONTACT_EMAIL` from the git-ignored `docker/env/artisan.env` when set, else the repository URL
`https://github.com/abekarovski/footy-knowledge`. Never put an address in the repository: `artisan.env.example` keeps
it empty.

Deploy: `artisan migrate --force` followed by `artisan db:seed --force`. `db:seed` runs `ContentPackSeeder` (the
same sync), then `CatalogueSeeder` (`catalogue:sync`, below), then `ScopeSeeder` (the scope resolution, below); a
pack or snapshot with errors stops the seed, and a pack error stops it before the catalogue writes anything.

### Scopes

A scope ("World Cup", "Spain", "Premier League since 1992") is a rule over the catalogue, defined in `scopes.json`.
Which entities and puzzles are in it is derived (Data layer, above), never tagged by hand. `db:seed` seeds
`premier-league`, `world-cup`, `spain-nt` and `pl-since-1992`.

```bash
docker compose run --rm artisan scopes:resolve     # derive scope_entities and puzzle_scopes, write only what differs
docker compose run --rm artisan scopes:coverage    # published puzzles per scope and game, and the gaps
```

- The resolution runs after every `content:sync` and `catalogue:sync` that is not a dry run and in `db:seed`;
  `scopes:resolve` is for a manual run. A puzzle whose links change (new, new solution, new context) gets its own
  `puzzle_scopes` rows updated on save. A second run writes nothing.
- `scopes:coverage` prints one line per scope and game (`world-cup quickfire: 3 published, minimum 10`) for every
  game but Longest Word, then `Below the minimum:` with every scope and game that has fewer published puzzles than
  one round needs (Quickfire 10, Connections, Step by Step and Associations 1). It is a report and always exits 0.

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
docker compose run --rm artisan catalogue:sync              # write the changes (db:seed runs this too)
docker compose run --rm artisan catalogue:fetch             # local only: rewrite the snapshot from Wikidata
```

- `catalogue:sync` validates the whole snapshot and the pack first (every error listed, nothing written), then
  matches entities by `wikidata_qid` in one transaction and prints one line per section (`nations`, `stadiums`,
  `clubs`, `people`, `spells`, `club_stadiums`), then the scope resolution's lines (not on a dry run). Pack entities
  keep the name and aliases of `src/database/content/entities.json`; the snapshot fills their child columns, spells
  and club stadiums. A second run reports only `unchanged` and writes nothing. `--path=<dir>` loads another
  snapshot directory.
- `catalogue:fetch` refuses to run outside `APP_ENV` `local` (and `testing`). It writes the four files only when the
  whole fetch succeeded and prints what it left out: teams whose P31 class `App\Catalogue\Fetch\TeamClassifier`
  does not know, positions `App\Catalogue\Fetch\PositionResolver` cannot map, dropped FIFA codes. Review that
  report and the git diff of the four files, then commit them. `--min-sitelinks=<n>` (default 30) changes the
  threshold, `--path=<dir>` the output directory (a path inside the container, where `src/` is `/var/www/html`).
  Its Wikidata requests use the same User-Agent and cache as `--check-qids`; a full run takes 7 to 12 minutes and
  about 1.1 GB of memory, the cache grows to about 2.9 GB.
