#!/usr/bin/env bash
# Webszerver + utemezo + queue worker egyutt (Ctrl-C mindharomat leallitja).
# A worker a kfg queue-t dolgozza fel: a kfg:parse alapertelmezetten sorban
# fut, a --queue modossal ide dobja a sorokat (skalazas 50+ vonalhoz).
set -euo pipefail
cd "$(dirname "$0")/.."

trap 'kill 0' EXIT
# --no-reload: lasd docker/entrypoint.sh - a kontener-kornyezet (DB_*) igy
# oroklodik a PHP szerver processzre
php artisan serve --no-reload --port "${PORT:-8000}" &
php artisan schedule:work &
# A worker 500 job utan ujraindul (memoria-vedelem), a ciklus ujraebreszti
while true; do php artisan queue:work --queue=kfg --sleep=3 --tries=3 --max-jobs=500; sleep 2; done &
wait
