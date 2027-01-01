#!/bin/sh
set -e

if [ ! -f /app/.env ]; then
    echo "APP_KEY=" > /app/.env
fi

if ! grep -q "^APP_KEY=base64:" /app/.env; then
    php artisan key:generate --force
fi

mkdir -p /app/database
if [ "${DB_CONNECTION:-sqlite}" = "sqlite" ] && [ ! -f /app/database/database.sqlite ]; then
    touch /app/database/database.sqlite
fi

if [ "$#" -gt 0 ]; then
    exec "$@"
fi

php artisan migrate --force
exec php -S 0.0.0.0:8090 -t public
