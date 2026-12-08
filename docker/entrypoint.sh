#!/bin/sh
# Container entrypoint for the app and test images (design.md ADR-22, ADR-23).
# Runs as the non-root "app" user on every start and is idempotent:
#   1. create the storage directories (the data volume may be new or from an older image);
#   2. create the application key file once, atomically, and never overwrite it;
#   3. only when the command is php-fpm (the server): create the SQLite file, migrate, clear
#      compiled views. Tests and one-off tools ("docker compose run ... php artisan ...") never
#      migrate anything.
# Never add key:generate, config:cache or storage:link here.
set -eu

# Files written at runtime (sessions, uploads, the database, the key) are private to "app".
umask 027

S=/var/www/html/storage
mkdir -p "$S/app/private" "$S/database" "$S/framework/cache/data" "$S/framework/sessions" \
         "$S/framework/testing" "$S/framework/views" "$S/logs"

# Application key: 32 random bytes, written to a temporary file (mktemp creates it 0600) and then
# hard-linked into place. ln fails if the key file already exists, so a second container starting
# at the same moment can never replace a key that is already in use.
if [ -n "${APP_KEY_FILE:-}" ]; then
  if [ ! -e "$APP_KEY_FILE" ]; then
    tmp="$(mktemp "$APP_KEY_FILE.XXXXXX")"
    php -r 'echo "base64:".base64_encode(random_bytes(32)), PHP_EOL;' > "$tmp"
    ln "$tmp" "$APP_KEY_FILE" 2>/dev/null || true
    rm -f "$tmp"
  fi
  if [ ! -s "$APP_KEY_FILE" ]; then
    echo "app-entrypoint: $APP_KEY_FILE exists but is empty; refusing to replace it." >&2
    echo "app-entrypoint: restore the key, or reset all data with 'docker compose down -v'." >&2
    exit 1
  fi
fi

if [ "${1:-}" = "php-fpm" ]; then
  if [ "${DB_CONNECTION:-}" = "sqlite" ] && [ -n "${DB_DATABASE:-}" ] && [ ! -e "$DB_DATABASE" ]; then
    : > "$DB_DATABASE"
  fi
  php artisan migrate --force --no-interaction
  php artisan view:clear --no-interaction
fi

exec "$@"
