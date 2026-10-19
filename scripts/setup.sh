#!/usr/bin/env bash
# Kesesfigyelo (Laravel) - elso telepites. Futtathato tiszta geprol is.
set -euo pipefail
cd "$(dirname "$0")/.."

composer install --no-dev --optimize-autoloader

[ -f .env ] || cp .env.example .env
php artisan key:generate --force

# SQLite alapertelmezett adatbazis-fajl
mkdir -p database
[ -f database/database.sqlite ] || touch database/database.sqlite

php artisan migrate --force --seed

cat <<'VEGE'

Kész! Következő lépések:
  1. BKK API-kulcs: szerkeszd a .env-t (BKK_API_KEY=...) VAGY futtasd:
       php artisan kfg:set-key
     (Kulcs: https://opendata.bkk.hu regisztracio utan.)
  2. Statikus menetrend betöltése (egyszer, ~1-2 perc):
       php artisan kfg:fetch-static
  3. Indítás:
       ./scripts/start.sh
VEGE
