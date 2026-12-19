**English** · [Magyar](README.hu.md)

# Budapest Transit Delays (Laravel)

Budapest Transit Delays collects the real-time data of Budapest public
transport (BKK GTFS-Realtime) every minute and shows which lines run late, when and where, and how much extra waiting that causes for passengers.

This repository is the **Laravel port** of
[budapest-transit-delays-apex](https://github.com/bozsikarmand/budapest-transit-delays-apex)
(Oracle APEX + PL/SQL). It keeps the same collection logic, metrics and pages
on a portable PHP stack. Methodology and the fixes found during the port are in
[METHODOLOGY.md](METHODOLOGY.md).

**Public instance:** https://kesesfigyelo-laravel.armands.dev (no login; data
from BKK OpenData, CC BY 4.0).

## Status

Active, 2026. Development started in October 2026. The APEX version is v1, this
Laravel port is v2, and
[budapest-transit-delays-v3](https://github.com/bozsikarmand/budapest-transit-delays-v3)
is v3. Fixes made here were also backported to the APEX version.

There is also an ASP.NET Core port in C# (Blazor, PostgreSQL):
[budapest-transit-delays-aspnet](https://github.com/bozsikarmand/budapest-transit-delays-aspnet).
It runs locally in Docker and has no public instance yet.

## Features

Nine pages and an AI assistant:

1. **Overview** – KPI cards (average median delay, best and worst line,
   continuous-collection uptime), alerts, network score, daily trend, per-line
   summary, morning digest.
2. **Line detail** – hourly delay, delay build-up stop by stop, headway
   coefficient of variation (CV), multi-day view (today vs yesterday),
   headway and per-stop predictions.
3. **Map** – live vehicles (last 3 minutes) and a per-stop delay layer
   (Leaflet).
4. **Analysis** – top 3 / bottom 3, full ranking, missing trips, accuracy of
   the FUTÁR delay estimate, rain vs delay, disruption cause analysis,
   predictions.
5. **Comparison** – any two lines side by side.
6. **Calendar** – daily score per line, colour-coded, with network average and
   weekends highlighted.
7. **Data quality** – evidence of continuous collection, hourly success rate,
   gaps, status of external APIs.
8. **Three days at once** – every report over the whole collection period, with
   observation counts.
9. **Features** – completion status of the core and extra features.

Also:

- **AI assistant** on Groq (`openai/gpt-oss-120b`). Four data sets (delays,
  headways, missing trips, weather impact) are added to the system prompt.
  Without a key it returns a fixed message; the other pages still work.
- **Alerts**: in-app Web Push (VAPID), ntfy push (off when `NTFY_TOPIC` is
  empty), optional e-mail with the daily digest.
- **PWA** (installable), light and dark theme, **CSV export** for every table.
- **Queue processing** for parsing (`kfg:parse --queue`) to scale to more lines.
- **Bilingual UI**: Hungarian source strings, English translations in
  `lang/en.json`, language switch in the navigation.
- **Accessibility**: target WCAG 2.2 AA. axe-core and keyboard checks run in CI.
  Serious axe issues on the live site went from 1126 to 0
  ([docs/a11y/baseline.md](docs/a11y/baseline.md)). Details:
  [ACCESSIBILITY.md](ACCESSIBILITY.md).

## Monitored lines (12+1)

Seeded in `database/seeders/KfgSeeder.php`; the reasons are in METHODOLOGY.md.

| Line | Mode | Note |
|---|---|---|
| 1, 2, 47, 51 | tram | several sections with different traffic |
| 4, 6 | tram (short-working) | short-working services on the shared track |
| 4-6 | tram | the frequent shared-track line, used for the headway analysis |
| 7, 8E, 105 | bus | 7: busiest bus line; 8E: frequent at peak; 105: local feeder |
| 70, 72, 79 | trolleybus | third mode, lower traffic |

## Architecture

```
 BKK GTFS-RT          Laravel (PHP 8.3+, Artisan scheduler)
 feeds                +---------------------------------------------------+
 (TripUpdates, -----> | kfg:fetch-rt (1 min)   -> kfg_rt_raw (raw)        |
  VehiclePos,         | kfg:parse (1 min)      -> kfg_rt_* (parsed)       |
  Alerts)             | kfg:fetch-static (day) -> kfg_st_* (static GTFS)  |
                      | kfg:build-metrics (h)  -> kfg_agg_* (metrics)     |
 BKK GTFS zip ------> | kfg:probe-apis (15 min)-> kfg_api_status          |
                      | kfg:digest (daily)     -> kfg_daily_digest + push |
                      |                                                   |
                      | Web (Blade + Chart.js + Leaflet), 9 pages + AI    |
                      +---------------------------------------------------+
                       Database: SQLite (default) or PostgreSQL
```

Schedule (`routes/console.php`): `kfg:fetch-rt` and `kfg:parse` every minute,
`kfg:watchdog` every 3 minutes, `kfg:probe-apis` every 15 minutes,
`kfg:build-metrics` hourly, `kfg:fetch-weather` (Open-Meteo) every 6 hours,
`kfg:build-full` at 03:30, `kfg:fetch-static` at 03:40 and `kfg:digest` at
06:45 Budapest time.

Key decisions:

- **Raw and parsed data are kept apart** (`kfg_rt_raw` vs `kfg_rt_*`). If
  parsing fails, everything can be rebuilt from the raw data.
- **Deduplication** at feed level (feed timestamp pre-check and a partial unique
  index) and at parse level (unique keys and `insertOrIgnore`). Loading the
  same data twice is not possible; this is tested.
- **Fault tolerance**: a failed request never stops the collector. Every call is
  logged, so gaps can be shown. `kfg:watchdog` restarts collection if it stalls.
- **Retention**: raw payload 3 hours (raw metadata rows 49 hours), stop time
  updates 26 hours (so the nightly full rebuild sees the whole service day),
  trip updates, vehicle positions and alerts 48 hours. Aggregates are kept
  permanently.
- **Secrets stay out of code and logs**: API keys are stored in the
  `kfg_config` table with `is_secret=1`, and the safe view masks them.

Code layout: Artisan commands in `app/Console/Commands`, services in
`app/Services/Kfg` (fetcher, protobuf decoder, parser, static GTFS loader,
metrics builder, report queries, push), migrations and seeders in `database/`,
Blade views in `resources/views`.

## Requirements

- PHP 8.3+ with ctype, curl, mbstring, sqlite3 (pdo_sqlite) and zip
- Composer
- Node.js 20+ (Vite 7 and Tailwind CSS 4 asset build)
- Or only Docker with Compose
- A BKK OpenData API key for live collection (free registration at
  https://opendata.bkk.hu); not needed for the demo

## Quick start

**Docker (no PHP or Node on the host):**

```bash
git clone https://github.com/bozsikarmand/budapest-transit-delays-laravel.git
cd budapest-transit-delays-laravel
KFG_DEMO=1 docker compose up --build -d     # app on http://localhost:8000
docker compose run --rm test                # PHPUnit suite in a dev image
docker compose down -v                      # stop and delete the data volume
```

Put `APP_PORT=8090` (or another free port) before `up` if port 8000 is taken.
The container runs the web server, the scheduler and the queue worker. Without
`KFG_DEMO=1` it starts with an empty database and needs `BKK_API_KEY`.

**Local, demo data:**

```bash
./scripts/setup.sh --demo        # composer + npm build + .env + migrate + demo data
php artisan serve --port 8000    # http://localhost:8000
```

**Local, live collection:**

```bash
./scripts/setup.sh               # composer install + npm build + .env + key + migrate + seed
# set BKK_API_KEY=... in .env
php artisan kfg:fetch-static     # static timetable, once (about 1–2 minutes)
./scripts/start.sh               # web server (:8000) + scheduler + queue worker
```

`start.sh` starts three processes; Ctrl-C stops all of them. `setup.sh --prod`
installs without dev dependencies.

**Demo mode.** `php artisan kfg:demo` loads synthetic, deterministic data (fixed
random seed) for the 13 lines: 7 days by default, ending today. It is generated
in code (`database/seeders/DemoSeeder.php`) and contains no real BKK responses.
The generator writes the primary aggregates; the derived tables (daily scores,
alerts, digest, predictions) are built by the same `MetricsBuilder` code as in
production. Demo mode sets `DEMO_MODE=1` in `kfg_config`, so scheduled jobs are
skipped and no notifications are sent. The dates follow the current day; run
the command again on a later day. `php artisan kfg:demo --clear` removes the
demo data. The command refuses to overwrite collected data unless `--force` is
given.

**Sample data.** `php artisan kfg:export-samples` exports the aggregate tables
of a running system as CSV into `samples/` (see
[samples/README.md](samples/README.md)).

## Tests

```bash
php artisan test        # or ./scripts/test.sh
```

96 PHPUnit tests on in-memory SQLite with faked HTTP: protobuf decoding, delay
calculation, deduplication, aggregation, all pages, CSV export, AI fallback,
Web Push cryptography (VAPID and RFC 8291 decryption), predictions, disruption
cause analysis, digest e-mail, queue, locale, demo seeder.

GitHub Actions (`.github/workflows/ci.yml`) runs two jobs on every push and pull
request: PHPUnit after a Vite build, and an axe-core/Playwright audit of every
page in light and dark theme plus keyboard and focus checks against the Docker
image.

## Configuration

See `.env.example`. Variable names only:

- Required for collection: `BKK_API_KEY`
- AI assistant: `GROQ_API_KEY`
- ntfy push: `NTFY_TOPIC`, `NTFY_BASE_URL`
- Digest e-mail: `DIGEST_MAIL_TO` and the Laravel `MAIL_*` settings
- Web Push: `VAPID_SUBJECT`; the key pair is generated into `kfg_config` with
  `php artisan kfg:push-keys`
- PostgreSQL (Compose): `PG_DATABASE`, `PG_USERNAME`, `PG_PASSWORD`
- Docker: `KFG_DEMO`, `APP_PORT`
- `KFG_GYUJTES_ENABLED=false` switches off all scheduled collection and
  aggregation; the app keeps serving the stored data.

`php artisan kfg:set-key` (or `--groq`) stores a key as a secret in
`kfg_config`. The app starts without any key; only collection, AI, push or
e-mail is then missing.

## Deployment

- `docker-compose.yml`: one container with SQLite on a named volume.
- `docker-compose.pg.yml`: app plus PostgreSQL. On PostgreSQL the static GTFS
  load replaces the timetable in a single transaction.
- `scripts/cloud-init-oci.yml` and `scripts/cloud-init-hetzner.yml`: VM
  bootstrap.
- [docs/hosting-oci.md](docs/hosting-oci.md): step-by-step 24/7 hosting on an
  OCI Always Free VM with PostgreSQL.

## Documentation

Each document has a Hungarian version next to it (`*.hu.md`).

- [METHODOLOGY.md](METHODOLOGY.md) – metric definitions, decisions, known
  limits, and the refinements found during the port.
- [docs/database-schema.md](docs/database-schema.md) – database schema.
- [docs/installation.md](docs/installation.md) – installation from scratch
  (local, container, PostgreSQL).
- [docs/hosting-oci.md](docs/hosting-oci.md) – hosting on OCI.
- [ACCESSIBILITY.md](ACCESSIBILITY.md) – accessibility statement;
  [docs/a11y/baseline.md](docs/a11y/baseline.md) – audit baseline and fixes.

Internal working notes, Hungarian only:

- [docs/plan-one-page.hu.md](docs/plan-one-page.hu.md) – one-page project plan.
- [docs/roadmap.hu.md](docs/roadmap.hu.md) – what was left out on purpose, and
  next steps.

## Licence

All rights reserved (see [LICENSE](LICENSE)): the code is public for reference
and review, not for reuse. Data source: BKK OpenData (CC BY 4.0).

## Author

Armand Viktor Bozsik
