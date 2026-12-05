#!/bin/sh
# Kontener-belepo: .env + APP_KEY + SQLite + migracio, majd web + utemezo.
set -e
cd /app

[ -f .env ] || cp .env.example .env
grep -qE '^APP_KEY=base64:.+' .env || php artisan key:generate --force

touch database/database.sqlite
# A Postgres (vagy tavoli DB) elso indulaskor kesobb johet fel - varunk ra
n=0
until php artisan migrate --force --seed; do
  n=$((n+1))
  [ "$n" -ge 30 ] && { echo "A migracio 30 probalkozas utan sem sikerult - leall."; exit 1; }
  echo "Az adatbazis meg nem erheto el, varakozas (probalkozas $n/30)..."
  sleep 5
done

# Kulcs nelkuli demo (KFG_DEMO=1): szintetikus adat, ha meg ures az adatbazis
case "${KFG_DEMO:-}" in
  1|true|yes) php artisan kfg:demo --if-empty ;;
esac

# --no-reload: kulcsfontossagu! A serve alapbol a $_ENV-bol ujraszuri a
# kornyezetet a PHP szerver szamara (a tobbit torli), ami a mountolt .env
# mellett eltunetne a kontener kornyezeti valtozoit (DB_CONNECTION=pgsql!)
# - igy a teljes kornyezet atoroklodik, .env-valtozasra a kontener
#   ujrainditasa eleg.
php artisan serve --no-reload --host=0.0.0.0 --port=8000 &
(while true; do php artisan queue:work --queue=kfg --sleep=3 --tries=3 --max-jobs=500; sleep 2; done) &
exec php artisan schedule:work
