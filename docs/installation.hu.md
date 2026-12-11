[English](installation.md) · **Magyar**

# Helyi telepítés nulláról (Laravel-verzió)

A sorrendet tiszta környezeten is végigfuttattam (migráció + seed + 50/50
teszt zöld). Két út: natív PHP, vagy konténer (Docker/Podman).

## 1. Natív PHP

Követelmény: **PHP 8.3+** (`ctype`, `curl`, `mbstring`, `pdo_sqlite`, `zip`
bővítményekkel) és **Composer**.

```bash
git clone <repo-url> kesesfigyelo-laravel && cd kesesfigyelo-laravel
./scripts/setup.sh
```

A script: `composer install` → `.env` (az `.env.example`-ból) → `APP_KEY` →
SQLite fájl → `migrate --seed` (a konfiguráció és a 13 választott vonal).

### BKK API-kulcs

Regisztráció: https://opendata.bkk.hu → FUTÁR API-kulcs. Beállítás bármelyik
módon:

```bash
php artisan kfg:set-key          # interaktiv, a kulcs a kfg_config tablaba kerul (is_secret=1)
# vagy .env: BKK_API_KEY=...
```

(A Groq kulcs az AI-asszisztenshez, opcionális: `php artisan kfg:set-key --groq`.)

### Statikus menetrend (egyszer, induláskor)

```bash
php artisan kfg:fetch-static     # ~410 MB zip, a valasztott vonalakra szurve
```

### Indítás

```bash
./scripts/start.sh               # webszerver (:8000) + utemezo + queue worker
```

– a gyűjtő percenként fut; az ütemező (`schedule:work`) a Laravel hivatalos
helyi ütemezője. A `queue:work --queue=kfg` worker a `kfg:parse --queue`
által a sorba dobott feldolgozást viszi (skálázás 50+ vonalhoz; alapból a
parse sorban fut, a worker ilyenkor tétlen). Szerveren klasszikus cron is jó:

```cron
* * * * * cd /az/app && php artisan schedule:run >> /dev/null 2>&1
```

## 2. Konténer (Docker/Podman)

```bash
docker compose up --build
```

– az image tartalmazza a PHP-t, a webszervert és az ütemezőt; az SQLite az
`kfg-data` köteten él túl. Az API-kulcsok a `docker-compose.yml`
`environment` részén (vagy `.env`-en) adhatók meg.

## 3. PostgreSQL (opcionális)

`.env`:

```dotenv
DB_CONNECTION=pgsql
DB_HOST=... DB_PORT=5432
DB_DATABASE=kesesfigyelo
DB_USERNAME=... DB_PASSWORD=...
```

majd `php artisan migrate --seed`. A migrációk hordozhatók (a részleges unique
index és a percentilis-aggregáció pgsql-en is működik).

## 4. Az ütemezés áttekintése

| Parancs | Gyakoriság | Mit csinál |
|---|---|---|
| `kfg:fetch-rt` | percenként | TU + VP letöltés (Alerts minden 5. percben) |
| `kfg:parse` | percenként | nyers → feldolgozott (idempotens) |
| `kfg:watchdog` | 3 percenként | ha 3 perce nincs sikeres fetch, újraindít |
| `kfg:fetch-static` | naponta 03:40 (BP) | statikus GTFS zip frissítés |
| `kfg:build-metrics` | óránként :07 | aggregátumok + retenció |
| `kfg:fetch-weather` | 6 óránként | open-meteo (visszamenőleg 3 nap) |
| `kfg:probe-apis` | 15 percenként | Groq / ntfy / open-meteo próbák |
| `kfg:digest` | naponta 06:45 (BP) | napi összefoglaló + push |

Ellenőrzés: `php artisan schedule:list`.

## 5. Tesztek és mintaexport

```bash
./scripts/test.sh                # 50 teszt (dekoder, parser, dedup, aggregacio, oldalak)
php artisan kfg:export-samples   # a samples/ csomag ujrageneralasa
```
