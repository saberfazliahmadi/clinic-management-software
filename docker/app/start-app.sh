#!/bin/sh
# Starts the application of the demo: settings, tables, the invented clinic and then the web server
set -eu

APP_KEY="$(cat "$APP_KEY_FILE")"
DB_PASSWORD="$(cat "$DB_PASSWORD_FILE")"
AI_SERVICE_SECRET="$(cat "$AI_SERVICE_SECRET_FILE")"
export APP_KEY DB_PASSWORD AI_SERVICE_SECRET

php artisan config:cache
php artisan migrate --force
# 3 means that the database is not empty: this is a later start, and the clinic stays as it is
php artisan demo:install || [ $? -eq 3 ]

exec apache2-foreground
