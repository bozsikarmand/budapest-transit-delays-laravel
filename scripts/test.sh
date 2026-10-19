#!/usr/bin/env bash
# A teljes tesztcsomag futtatasa.
set -euo pipefail
cd "$(dirname "$0")/.."
php artisan test
