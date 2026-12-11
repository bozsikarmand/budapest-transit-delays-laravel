**English** · [Magyar](installation.hu.md)

# Local installation from scratch (Laravel edition)

I ran through this order on a clean environment as well (migration + seed +
50/50 tests green). Two routes: native PHP, or a container (Docker/Podman).

## 1. Native PHP

Requirements: **PHP 8.3+** (with the `ctype`, `curl`, `mbstring`,
`pdo_sqlite`, `zip` extensions) and **Composer**.

```bash
git clone <repo-url> kesesfigyelo-laravel && cd kesesfigyelo-laravel
./scripts/setup.sh
```

The script: `composer install` → `.env` (from `.env.example`) → `APP_KEY` →
SQLite file → `migrate --seed` (the configuration and the 13 selected routes).

### BKK API key

Registration: https://opendata.bkk.hu → FUTÁR API key. Set it either way:

```bash
php artisan kfg:set-key          # interaktiv, a kulcs a kfg_config tablaba kerul (is_secret=1)
# vagy .env: BKK_API_KEY=...
```

(The Groq key for the AI assistant is optional: `php artisan kfg:set-key --groq`.)

### Static timetable (once, at start-up)

```bash
php artisan kfg:fetch-static     # ~410 MB zip, a valasztott vonalakra szurve
```

### Starting

```bash
./scripts/start.sh               # webszerver (:8000) + utemezo + queue worker
```

– the collector runs every minute; the scheduler (`schedule:work`) is
Laravel's official local scheduler. The `queue:work --queue=kfg` worker
handles the processing queued by `kfg:parse --queue` (scaling to 50+ routes;
by default parsing runs in sequence and the worker is idle). On a server a
classic cron also works:

```cron
* * * * * cd /az/app && php artisan schedule:run >> /dev/null 2>&1
```

## 2. Container (Docker/Podman)

```bash
docker compose up --build
```

– the image contains PHP, the web server and the scheduler; the SQLite
database survives on the `kfg-data` volume. The API keys can be given in the
`environment` section of `docker-compose.yml` (or in `.env`).

## 3. PostgreSQL (optional)

`.env`:

```dotenv
DB_CONNECTION=pgsql
DB_HOST=... DB_PORT=5432
DB_DATABASE=kesesfigyelo
DB_USERNAME=... DB_PASSWORD=...
```

then `php artisan migrate --seed`. The migrations are portable (the partial
unique index and the percentile aggregation also work on pgsql).

## 4. Schedule overview

| Command | Frequency | What it does |
|---|---|---|
| `kfg:fetch-rt` | every minute | TU + VP download (Alerts every 5th minute) |
| `kfg:parse` | every minute | raw → parsed (idempotent) |
| `kfg:watchdog` | every 3 minutes | restarts if there has been no successful fetch for 3 minutes |
| `kfg:fetch-static` | daily 03:40 (BP) | static GTFS zip refresh |
| `kfg:build-metrics` | hourly at :07 | aggregates + retention |
| `kfg:fetch-weather` | every 6 hours | open-meteo (3 days back) |
| `kfg:probe-apis` | every 15 minutes | Groq / ntfy / open-meteo probes |
| `kfg:digest` | daily 06:45 (BP) | daily summary + push |

Check: `php artisan schedule:list`.

## 5. Tests and sample export

```bash
./scripts/test.sh                # 50 teszt (dekoder, parser, dedup, aggregacio, oldalak)
php artisan kfg:export-samples   # a samples/ csomag ujrageneralasa
```
