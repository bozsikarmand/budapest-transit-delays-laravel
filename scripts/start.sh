#!/usr/bin/env bash
# Webszerver + utemezo egyutt (Ctrl-C mindkettot leallitja).
set -euo pipefail
cd "$(dirname "$0")/.."

trap 'kill 0' EXIT
php artisan serve --port "${PORT:-8000}" &
php artisan schedule:work &
wait
