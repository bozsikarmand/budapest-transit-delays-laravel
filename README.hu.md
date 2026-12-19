[English](README.md) · **Magyar**

# Késésfigyelő (Laravel)

A Késésfigyelő percenként gyűjti a budapesti közösségi közlekedés (BKK
GTFS-Realtime) valós idejű adatait, és megmutatja, mely vonalakon, mikor és hol késnek a járatok, és ez mennyi többletvárakozást okoz az utasoknak.

Ez a repó a
[budapest-transit-delays-apex](https://github.com/bozsikarmand/budapest-transit-delays-apex)
(Oracle APEX + PL/SQL) rendszer **Laravel-portja**: ugyanaz a gyűjtő-logika,
ugyanazok a mutatók és képernyők, hordozható PHP-környezetben. A módszertan és a
port során hozott javítások: [METHODOLOGY.hu.md](METHODOLOGY.hu.md).

**Nyilvános példány:** https://kesesfigyelo-laravel.armands.dev (bejelentkezés
nélkül; az adatok a BKK OpenData (CC BY 4.0) nyilvános adatai).

## Állapot

Aktív, 2026. A fejlesztés 2026 októberében indult. Az APEX-változat a v1, ez a
Laravel-port a v2, a
[budapest-transit-delays-v3](https://github.com/bozsikarmand/budapest-transit-delays-v3)
a v3. Az itt talált javítások az APEX-változatba is visszakerültek.

Készült egy ASP.NET Core-port is C#-ban (Blazor, PostgreSQL):
[budapest-transit-delays-aspnet](https://github.com/bozsikarmand/budapest-transit-delays-aspnet).
Egyelőre helyben, Dockerben fut, nyilvános példánya nincs.

## Funkciók

Kilenc oldal és egy AI-asszisztens:

1. **Áttekintő** – KPI-kártyák (átlagos medián késés, legjobb és legrosszabb
   vonal, a folyamatos rögzítés ideje), riasztások, hálózati pontszám, napi
   alakulás, vonalankénti összesítés, reggeli összefoglaló.
2. **Vonal részletesen** – óránkénti késés, megállónkénti késéshalmozódás,
   követési idő szórási együtthatója (CV), többnapos nézet (ma vs tegnap),
   követési és megállónkénti előrejelzés.
3. **Térkép** – élő járművek (utolsó 3 perc) és megállónkénti késésréteg
   (Leaflet).
4. **Elemzés** – Top3/Bottom3, teljes rangsor, hiányzó járatok, a FUTÁR
   késésbecslésének pontossága, eső vs késés, zavarok ok-elemzése,
   előrejelzés.
5. **Összehasonlítás** – két tetszőleges vonal egymás mellett.
6. **Naptár** – vonalankénti napi pontszám színkódolva, hálózati átlaggal és
   hétvége-kiemeléssel.
7. **Adatminőség** – a folyamatos gyűjtés bizonyítéka, óránkénti sikeresség,
   lyukak, a külső API-k állapota.
8. **3 nap egyben** – minden riport a teljes gyűjtési időszakra,
   megfigyelésszámokkal.
9. **Funkciók** – az alapfunkciók és extrák készültsége egy helyen.

Továbbá:

- **AI-asszisztens** Groqon (`openai/gpt-oss-120b`). Négy adatkészlet (késés,
  követési idő, hiányzó járatok, időjárás hatása) kerül a rendszerpromptba.
  Kulcs nélkül rögzített üzenettel válaszol; a többi oldal ettől működik.
- **Riasztások**: alkalmazáson belüli Web Push (VAPID), ntfy-push (üres
  `NTFY_TOPIC` esetén kikapcsolva), opcionális e-mail a napi összefoglalóval.
- **PWA** (telepíthető), világos és sötét téma, **CSV-export** minden
  táblázathoz.
- **Queue-feldolgozás** a parse-hoz (`kfg:parse --queue`), több vonalra
  skálázáshoz.
- **Kétnyelvű felület**: a forrásszövegek magyarok, az angol fordítás a
  `lang/en.json`-ban, nyelvváltó a navigációban.
- **Akadálymentesség**: a cél WCAG 2.2 AA. Az axe-core- és billentyűzetes
  ellenőrzés a CI-ban fut. Az élő oldalon a súlyos axe-hibák száma 1126-ról
  0-ra csökkent ([docs/a11y/baseline.hu.md](docs/a11y/baseline.hu.md)). Részletek:
  [ACCESSIBILITY.hu.md](ACCESSIBILITY.hu.md).

## Figyelt vonalak (12+1)

A `database/seeders/KfgSeeder.php` tölti be; az indoklás a METHODOLOGY.hu.md-ben.

| Vonal | Mód | Megjegyzés |
|---|---|---|
| 1, 2, 47, 51 | villamos | több szakaszon, eltérő forgalommal |
| 4, 6 | villamos (betét) | a közös pálya betétjáratai |
| 4-6 | villamos | a közös pályás sűrű vonal, a követési idő vizsgálatához |
| 7, 8E, 105 | busz | 7: a legforgalmasabb buszvonal; 8E: csúcsidőben sűrű; 105: helyi gyűjtő |
| 70, 72, 79 | trolibusz | harmadik közlekedési mód, kisebb forgalommal |

## Architektúra

```
 BKK GTFS-RT          Laravel (PHP 8.3+, Artisan utemezo)
 feedek               +---------------------------------------------------+
 (TripUpdates, -----> | kfg:fetch-rt (perc)    -> kfg_rt_raw (nyers)      |
  VehiclePos,         | kfg:parse (perc)       -> kfg_rt_* (feldolgozott) |
  Alerts)             | kfg:fetch-static (nap) -> kfg_st_* (statikus GTFS)|
                      | kfg:build-metrics (ora)-> kfg_agg_* (mutatok)     |
 BKK GTFS zip ------> | kfg:probe-apis (15 p)  -> kfg_api_status          |
                      | kfg:digest (naponta)   -> kfg_daily_digest + push |
                      |                                                   |
                      | Web (Blade + Chart.js + Leaflet), 9 oldal + AI    |
                      +---------------------------------------------------+
                       Adatbazis: SQLite (alapert.) vagy PostgreSQL
```

Ütemezés (`routes/console.php`): `kfg:fetch-rt` és `kfg:parse` percenként,
`kfg:watchdog` 3 percenként, `kfg:probe-apis` 15 percenként,
`kfg:build-metrics` óránként, `kfg:fetch-weather` (Open-Meteo) 6 óránként,
`kfg:build-full` 03:30-kor, `kfg:fetch-static` 03:40-kor, `kfg:digest`
06:45-kor (budapesti idő).

A legfontosabb döntések:

- **A nyers és a feldolgozott adat külön marad** (`kfg_rt_raw` vs `kfg_rt_*`).
  Ha a feldolgozás hibázik, a nyers adatból minden újraépíthető.
- **Deduplikáció** feed-szinten (feed-időbélyeg előellenőrzés és részleges
  unique index) és parse-szinten (unique kulcsok és `insertOrIgnore`).
  Ugyanazt az adatot kétszer betölteni nem lehet; ez tesztelve van.
- **Hibatűrés**: egy kiesett lekérdezés nem állítja le a gyűjtőt. Minden hívás
  naplózva van, így a lyukak kimutathatók. A `kfg:watchdog` újraindítja a
  gyűjtést, ha leáll.
- **Retenció**: nyers payload 3 óra (a nyers metaadat-sorok 49 óra), stop time
  update 26 óra (így az éjszakai teljes újraépítés a teljes szolgáltatási napot
  látja), trip update, járműpozíció és zavar 48 óra. Az aggregátumok véglegesen
  megmaradnak.
- **A titok nem kerül kódba és naplóba**: az API-kulcsok a `kfg_config`
  táblában `is_secret=1` jelöléssel tárolódnak, a biztonságos nézet maszkolja
  őket.

Kódszerkezet: Artisan-parancsok az `app/Console/Commands`-ban, szolgáltatások
az `app/Services/Kfg`-ben (letöltő, protobuf-dekóder, parser, statikus
GTFS-betöltő, mutatószámító, riport-lekérdezések, push), migrációk és seederek a
`database/`-ban, Blade-nézetek a `resources/views`-ban.

## Követelmények

- PHP 8.3+ (ctype, curl, mbstring, sqlite3 (pdo_sqlite), zip)
- Composer
- Node.js 20+ (Vite 7 és Tailwind CSS 4 asset-build)
- Vagy csak Docker Compose-zal
- BKK OpenData API-kulcs az élő gyűjtéshez (ingyenes regisztráció:
  https://opendata.bkk.hu); a demóhoz nem kell

## Gyorsindítás

**Docker (a gépen nem kell PHP és Node):**

```bash
git clone https://github.com/bozsikarmand/budapest-transit-delays-laravel.git
cd budapest-transit-delays-laravel
KFG_DEMO=1 docker compose up --build -d     # app: http://localhost:8000
docker compose run --rm test                # PHPUnit a dev-képben
docker compose down -v                      # leállítás és az adatkötet törlése
```

Ha a 8000-es port foglalt, az `up` elé írd: `APP_PORT=8090` (vagy más szabad
port). A konténer a webszervert, az ütemezőt és a queue workert futtatja.
`KFG_DEMO=1` nélkül üres adatbázissal indul, és kell hozzá a `BKK_API_KEY`.

**Helyben, demóadattal:**

```bash
./scripts/setup.sh --demo        # composer + npm build + .env + migrate + demóadat
php artisan serve --port 8000    # http://localhost:8000
```

**Helyben, élő gyűjtéssel:**

```bash
./scripts/setup.sh               # composer install + npm build + .env + key + migrate + seed
# a .env-ben: BKK_API_KEY=...
php artisan kfg:fetch-static     # statikus menetrend, egyszer (kb. 1–2 perc)
./scripts/start.sh               # webszerver (:8000) + ütemező + queue worker
```

A `start.sh` három folyamatot indít; a Ctrl-C mindhármat leállítja. A
`setup.sh --prod` dev-függőségek nélkül telepít.

**Demó-mód.** A `php artisan kfg:demo` kitalált, determinisztikus adatot (fix
seed) tölt be a 13 vonalra: alapból 7 napot, a mai nappal bezárólag. Kódból
generálódik (`database/seeders/DemoSeeder.php`), valódi BKK-választ nem
tartalmaz. A generátor az elsődleges aggregátumokat írja; a származtatott
táblákat (napi pontszám, riasztás, összefoglaló, előrejelzés) ugyanaz a
`MetricsBuilder`-kód építi, mint élesben. A demó-mód `DEMO_MODE=1`-et állít a
`kfg_config`-ban, így az ütemezett feladatok kimaradnak, és nem megy ki
értesítés. A dátumok az aktuális naphoz igazodnak; egy későbbi napon futtasd
újra. A `php artisan kfg:demo --clear` törli a demóadatot. A parancs valódi
gyűjtött adatot csak `--force` kapcsolóval ír felül.

**Mintaadat.** A `php artisan kfg:export-samples` egy futó rendszer
aggregátumtábláit CSV-be exportálja a `samples/` mappába (lásd
[samples/README.md](samples/README.md)).

## Tesztek

```bash
php artisan test        # vagy ./scripts/test.sh
```

96 PHPUnit-teszt memóriabeli SQLite-on, hamisított HTTP-vel:
protobuf-dekódolás, késésszámítás, duplikátumszűrés, aggregáció, minden oldal,
CSV-export, AI-fallback, Web Push kriptográfia (VAPID és RFC 8291
visszafejtés), előrejelzések, zavar-ok-elemzés, digest-e-mail, queue,
nyelvváltás, demó-seeder.

A GitHub Actions (`.github/workflows/ci.yml`) minden pushra és pull requestre
két jobot futtat: PHPUnit egy Vite-build után, valamint axe-core/Playwright
auditot minden oldalra világos és sötét témában, billentyűzetes és
fókuszellenőrzéssel a Docker-képen.

## Konfiguráció

Lásd `.env.example`. Csak a változónevek:

- A gyűjtőhöz kötelező: `BKK_API_KEY`
- AI-asszisztens: `GROQ_API_KEY`
- ntfy-push: `NTFY_TOPIC`, `NTFY_BASE_URL`
- Digest-e-mail: `DIGEST_MAIL_TO` és a Laravel `MAIL_*` beállításai
- Web Push: `VAPID_SUBJECT`; a kulcspárt a `php artisan kfg:push-keys`
  generálja a `kfg_config`-ba
- PostgreSQL (Compose): `PG_DATABASE`, `PG_USERNAME`, `PG_PASSWORD`
- Docker: `KFG_DEMO`, `APP_PORT`
- `KFG_GYUJTES_ENABLED=false` kikapcsol minden ütemezett gyűjtést és
  aggregálást; az app a tárolt adatokkal tovább működik.

A `php artisan kfg:set-key` (vagy `--groq`) titokként tárolja a kulcsot a
`kfg_config`-ban. Az app kulcs nélkül is elindul; ilyenkor csak a gyűjtés, az
AI, a push vagy az e-mail marad ki.

## Telepítés szerverre

- `docker-compose.yml`: egy konténer, SQLite egy nevesített köteten.
- `docker-compose.pg.yml`: app és PostgreSQL. PostgreSQL-en a statikus
  GTFS-betöltés egyetlen tranzakcióban cseréli a menetrendet.
- `scripts/cloud-init-oci.yml` és `scripts/cloud-init-hetzner.yml`:
  VM-előkészítés.
- [docs/hosting-oci.hu.md](docs/hosting-oci.hu.md): lépésenkénti 24/7-es hosztolás
  OCI Always Free VM-en, PostgreSQL-lel.

## Dokumentáció

Minden dokumentumnak van angol változata is (a `.hu` nélküli fájlnév).

- [METHODOLOGY.hu.md](METHODOLOGY.hu.md) – a mutatók definíciója, a döntések,
  az ismert korlátok és a port során talált finomítások.
- [docs/database-schema.hu.md](docs/database-schema.hu.md) – az adatbázisséma.
- [docs/installation.hu.md](docs/installation.hu.md) – telepítés nulláról
  (helyi, konténer, PostgreSQL).
- [docs/hosting-oci.hu.md](docs/hosting-oci.hu.md) – hosztolás OCI-n.
- [ACCESSIBILITY.hu.md](ACCESSIBILITY.hu.md) – akadálymentességi nyilatkozat;
  [docs/a11y/baseline.hu.md](docs/a11y/baseline.hu.md) – az audit kiinduló
  állapota és a javítások.

Belső munkajegyzetek, csak magyarul:

- [docs/plan-one-page.hu.md](docs/plan-one-page.hu.md) – egyoldalas projektterv.
- [docs/roadmap.hu.md](docs/roadmap.hu.md) – ami szándékosan kimaradt, és
  hogyan tovább.

## Licenc

Minden jog fenntartva (lásd [LICENSE](LICENSE)): a kód megtekintésre és
értékelésre nyilvános, újrafelhasználásra nem. Adatforrás: BKK OpenData (CC BY 4.0).

## Szerző

Bozsik Armand Viktor
