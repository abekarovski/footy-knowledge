# Footy Knowledge

A single-player football quiz in five games (Longest Word, Connections, Quickfire, Step by Step, Associations) with a
running score out of 194, accounts, saved games and a leaderboard. Laravel 13 API with a Vue 3 single-page app, MySQL
9.5, all in Docker behind the shared Traefik at https://local-footy-knowledge.com.

`footy-knowledge.com` is the public domain. Locally the app runs on `local-footy-knowledge.com`, so the public site
stays reachable from a development machine.

The original single-file version is kept in `docs/reference/artifact.html`; it is the reference for rules, texts and
look.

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
   seeds the game content when the `words` table is empty,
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
`npm-footy run typecheck` runs `vue-tsc`.

## Game content

The words, Connections sets, quiz questions, Step by Step and Associations puzzles are JSON files in
`src/database/seeders/data/`. `artisan-footy db:seed --force` loads them; it is idempotent (rows are matched on the
word, title, question, answer or connection and updated in place). Every new game picks one set or puzzle per game at
random.

## How a game works

The server holds all answers and checks every move; the browser only ever gets what the player may see. Each move is a
`POST /api/games/{game}/<round>/<action>` that returns the whole game, which the app shows as is. Rules and scores are
in `src/app/Game/Rounds/*Round.php`, scoring constants in `src/config/game.php`, answer matching (typos, Cyrillic,
accents) in `src/app/Game/Support/`.
