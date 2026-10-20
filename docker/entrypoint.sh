#!/bin/sh
# Kontener-belepo: .env + APP_KEY + SQLite + migracio, majd web + utemezo.
set -e
cd /app

[ -f .env ] || cp .env.example .env
grep -qE '^APP_KEY=base64:.+' .env || php artisan key:generate --force

touch database/database.sqlite
php artisan migrate --force --seed

php artisan serve --host=0.0.0.0 --port=8000 &
(while true; do php artisan queue:work --queue=kfg --sleep=3 --tries=3 --max-jobs=500; sleep 2; done) &
exec php artisan schedule:work
