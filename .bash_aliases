# Aliases for footy-knowledge. `bash init.sh` makes ~/.bash_aliases source this file; the checkout is found from this
# file's own location, so nothing needs changing when the repo lives elsewhere.
FOOTY_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
alias d-footy='cd "$FOOTY_DIR"'

# start-footy also reconnects Traefik to the network (a recreated Traefik container loses it).
alias start-footy='d-footy && docker compose up -d && { docker network connect footy-knowledge traefik-reverse-proxy-1 2>/dev/null || true; }'
alias stop-footy='d-footy && docker compose down'

alias artisan-footy='d-footy && docker compose run --rm artisan'
alias composer-footy='d-footy && docker compose run --rm composer'
alias npm-footy='d-footy && docker compose run --rm npm'
alias test-footy='d-footy && docker compose run --rm artisan test --parallel'
alias pint-footy='d-footy && docker compose run --rm --no-deps --entrypoint ./vendor/bin/pint artisan'
alias stan-footy='d-footy && docker compose run --rm --no-deps --entrypoint ./vendor/bin/phpstan artisan analyse --memory-limit=1G'
