#!/bin/sh

set -eu

CDPATH= cd "$(dirname "$0")/.."

for env_file in .env .env.prod.local .env.books.local; do
    if [ ! -f "$env_file" ]; then
        printf 'Missing %s. Configure the production environment before deploying.\n' "$env_file" >&2
        exit 1
    fi
done

newsroom_compose() {
    docker compose --env-file .env.prod.local -f compose.yaml -f compose.prod.yaml "$@"
}

books_compose() {
    docker compose --env-file .env.books.local -f compose.books.yaml -f compose.books.caddy.yaml "$@"
}

printf 'Validating both production Compose projects.\n'
newsroom_compose config --quiet
books_compose config --quiet

printf 'Building the Newsroom and Books images.\n'
newsroom_compose build "$@"
books_compose build "$@"

# Create the Newsroom network on a fresh install without starting the stack.
newsroom_compose create --no-build --no-recreate database

printf 'Starting the Books API.\n'
books_compose up -d --no-build --wait --wait-timeout 90

printf 'Checking Books readiness from the Newsroom Docker network.\n'
if ! books_status=$(newsroom_compose run --rm --no-deps -T --entrypoint curl php \
    --fail --silent --show-error --noproxy '*' --output /dev/null \
    --write-out '%{http_code}' --max-time 6 \
    --retry 5 --retry-connrefused --retry-delay 2 --retry-max-time 30 \
    http://books-api:8080/readyz) || [ "$books_status" != 200 ]; then
    printf 'Books readiness failed (HTTP %s). Deployment stopped before starting or recreating Newsroom services.\n' "${books_status:-unknown}" >&2
    exit 1
fi

printf 'Books is ready. Starting the full Newsroom stack.\n'
if ! newsroom_compose up -d --no-build --wait --wait-timeout 600 --scale "worker=${NEWSROOM_WORKER_REPLICAS:-2}"; then
    newsroom_compose ps --all >&2
    exit 1
fi

newsroom_compose ps
books_compose ps
