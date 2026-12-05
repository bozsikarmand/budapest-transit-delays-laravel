#!/usr/bin/env bash
# Kesesfigyelo (Laravel) - elso telepites. Futtathato tiszta geprol is.
#
#   ./scripts/setup.sh           fejlesztoi telepites (dev-fuggosegekkel: a tesztek futnak)
#   ./scripts/setup.sh --demo    ugyanez + szintetikus demo-adat (API-kulcs nelkul)
#   ./scripts/setup.sh --prod    eles telepites (composer --no-dev; tesztek nelkul)
#
# Kovetelmeny: PHP 8.3+ (ctype, curl, mbstring, pdo_sqlite, zip), Composer,
# Node.js 20+ es npm (a Tailwind/Vite asset-buildhez).
set -euo pipefail
cd "$(dirname "$0")/.."

DEMO=0
PROD=0
for arg in "$@"; do
  case "$arg" in
    --demo) DEMO=1 ;;
    --prod) PROD=1 ;;
    *) echo "Ismeretlen kapcsolo: $arg (hasznalhato: --demo, --prod)" >&2; exit 2 ;;
  esac
done

for cmd in php composer npm; do
  command -v "$cmd" >/dev/null 2>&1 || { echo "Hianyzik: $cmd (lasd a README kovetelmenyeit)" >&2; exit 1; }
done

if [ "$PROD" = 1 ]; then
  composer install --no-dev --optimize-autoloader --no-interaction
else
  composer install --no-interaction
fi

# Frontend: a nezetek @vite-ot hasznalnak, a public/build nincs a repoban
npm ci --no-audit --no-fund
npm run build

[ -f .env ] || cp .env.example .env
grep -qE '^APP_KEY=base64:.+' .env || php artisan key:generate --force

# SQLite alapertelmezett adatbazis-fajl
mkdir -p database
[ -f database/database.sqlite ] || touch database/database.sqlite

php artisan migrate --force --seed

if [ "$DEMO" = 1 ]; then
  php artisan kfg:demo
  cat <<'VEGE'

Kész (demó-mód)! Indítás:
  php artisan serve --port 8000      (http://localhost:8000)
Tesztek:
  php artisan test
Valódi gyűjtésre váltás: php artisan kfg:demo --clear, majd php artisan kfg:set-key
és php artisan kfg:fetch-static (BKK API-kulcs: https://opendata.bkk.hu).
VEGE
  exit 0
fi

cat <<'VEGE'

Kész! Következő lépések:
  1. BKK API-kulcs: szerkeszd a .env-t (BKK_API_KEY=...) VAGY futtasd:
       php artisan kfg:set-key
     (Kulcs: https://opendata.bkk.hu regisztracio utan.)
     Kulcs nélkül, szintetikus adattal: php artisan kfg:demo
  2. Statikus menetrend betöltése (egyszer, ~1-2 perc):
       php artisan kfg:fetch-static
  3. Indítás:
       ./scripts/start.sh
VEGE
