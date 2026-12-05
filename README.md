# Késésfigyelő (Laravel)

**A rendszer percenként gyűjti a budapesti közösségi közlekedés (BKK) valós
idejű adatait, és megmutatja: melyik vonalon, mikor és hol romlik el a
menetrend – és mennyi plusz várakozást jelent ez az utasnak.**

Ez a **Laravel-portja** a [kesesfigyelo-apex](https://github.com/bozsikarmand/kesesfigyelo-apex)
(Oracle APEX + PL/SQL) rendszernek: ugyanaz a gyűjtő-logika, ugyanazok a mutatók
és ugyanazok a képernyők, hordozható PHP-stacken. A módszertan és a port során
hozott javítások: **MODSZERTAN.md**.

**Éles, nyilvános példány:** https://kesesfigyelo-laravel.armands.dev
(Cloudflare Tunnelön át, bejelentkezés nélkül; az adatok a BKK OpenData
(CC BY 4.0) nyilvános adatai.)

## Hogyan működik (architektúra)

```
 BKK GTFS-RT          Laravel (PHP 8.3+, Artisan utemezo)
 feedek               +---------------------------------------------------+
 (TripUpdates, -----> | kfg:fetch-rt (perc)   -> kfg_rt_raw (NYERS)       |
  VehiclePos,         | kfg:parse (perc)      -> kfg_rt_* (feldolgozott)  |
  Alerts)             | kfg:fetch-static (nap)-> kfg_st_* (statikus GTFS) |
                      | kfg:build-metrics(ora)-> kfg_agg_* (mutatok)      |
 BKK GTFS zip ------> | kfg:probe-apis (15p)  -> kfg_api_status           |
                      | kfg:digest (naponta)  -> kfg_daily_digest + ntfy  |
                      |                                                   |
                      | Web (Blade + Chart.js + Leaflet):                 |
                      | attekinto - vonal - terkep - elemzes -            |
                      | osszehasonlitas - naptar - adatminoseg -          |
                      | 3 nap egyben - funkciok + AI-asszisztens (Groq)   |
                      +---------------------------------------------------+
                       Adatbazis: SQLite (alapert.) vagy PostgreSQL
```

A legfontosabb döntések:

- **Nyers és feldolgozott adat szigorúan külön** (`kfg_rt_raw` vs `kfg_rt_*`):
  ha a feldolgozás hibázik, a nyers adatból minden újraépíthető.
- **Deduplikáció** feed-szinten (feed_timestamp-előellenőrzés + részleges
  unique index) és parse-szinten (unique kulcsok + `insertOrIgnore`) –
  ugyanazt az adatot kétszer betölteni nem lehet (tesztelve).
- **Hibatűrés**: egy kiesett lekérdezés sosem állítja le a gyűjtőt; minden
  hívás naplózva, a lyukak kimutathatók. A 3 percenkénti őrfolyamat
  (`kfg:watchdog`) magától újraindítja a gyűjtést, ha kell.
- **Retenció**: nyers payload 3 óra, STU 4 óra, TU/VP 48 óra; az aggregátumok
  véglegesen megmaradnak.
- **A titok sosem kerül a kódba/naplóba**: az API-kulcsok a `kfg_config`
  táblában `is_secret=1` jelöléssel; a biztonságos nézet maszkolja őket.

## Gyorsindítás (egy parancs helyben)

Követelmény: PHP 8.3+ (ctype, curl, mbstring, sqlite3, zip) és Composer.

```bash
git clone <repo> && cd kesesfigyelo-laravel
./scripts/setup.sh          # composer install + .env + key + migrate + seed
# szerkeszd a .env-t: BKK_API_KEY=...  (https://opendata.bkk.hu)
php artisan kfg:fetch-static   # statikus menetrend (egyszer, ~1-2 perc)
./scripts/start.sh           # webszerver (:8000) + utemezo + queue worker
```

A `start.sh` három folyamatot indít (Ctrl-C mindhármat leállítja): a weboldal a
http://localhost:8000 címen érhető el, a gyűjtő percenként fut, a worker pedig
a `kfg` queue-t dolgozza fel (a soros parse alapértelmezett, a `--queue`
modál használja).

Konténerben (PHP nélkül is):

```bash
docker compose up --build    # app (:8000) + scheduler + worker egyben
```

## Amit az app tud (9 oldal + AI)

1. **Áttekintő** – KPI-kártyák (átlagos medián késés, legjobb/legrosszabb
   vonal, folyamatos rögzítés ezredmásodperc-pontosan), riasztások, hálózati
   pontszám, napi alakulás, vonalankénti összesítés, reggeli összefoglaló.
2. **Vonal részletesen** – óránkénti késés, megállónkénti halmozódás,
   headway-CV, többnapos nézet (ma vs tegnap), **követési- és
   megállónkénti előrejelzés** (CV-trend + FUTÁR-hibából intervallum).
3. **Térkép** – élő járművek (utolsó 3 perc) + megállónkénti késésréteg.
4. **Elemzés** – Top3/Bottom3, teljes rangsor, hiányzó járatok, FUTÁR-becslés
   pontossága (saját kérdés), eső vs késés, **zavarok ok-elemzése**
   (zavaros óra vs. óra-átlag), előrejelzés.
5. **Összehasonlítás** – két tetszőleges vonal egymás mellett.
6. **Naptár** – vonalankénti napi pontszám, színkódolva, hálózati átlaggal,
   hétvége-kiemeléssel.
7. **Adatminőség** – a folyamatossági bizonyíték, óránkénti sikeresség, lyukak,
   külső API-k állapotkijelzője.
8. **3 nap egyben** – minden riport a teljes gyűjtési időszakra,
   megfigyelésszámokkal.
9. **Funkciók** – az alapfunkciók és extrák készültsége egy helyen.

Plusz: **AI-asszisztens** (Groq, 4 adateszközzel), **riasztások push-sal**
(in-app **Web Push / VAPID** egy kattintással az appból + ntfy fallback +
opcionális **e-mail** a napi digestből), **PWA** (telepíthető),
**világos/sötét téma**, **CSV-export** minden táblázathoz,
**queue-feldolgozás** a parse skálázásához (`kfg:parse --queue`),
**kétnyelvű UI** (magyar elsődleggel angolul is, nyelvváltó a navigációban –
az angol fordítások a `lang/en.json`-ban).

## Választott vonalak (12+1)

| short | típus | megjegyzés |
|---|---|---|
| 1, 2, 47 | villamos | több szakaszon, eltérő forgalommal |
| 4, 6 | villamos (betét) | a közös pálya betétjáratai |
| 4-6 | villamos | a közös pályás sűrű vonal (csúcsidőben 2–3 percenként): a követési-idő vizsgálathoz |
| 7, 8E, 105 | busz | 7: legforgalmasabb; 8E: csúcsidőben sűrű; 105: helyi gyűjtő |
| 70, 72, 79 | trolibusz | harmadik jellegű mód, kisebb forgalommal |

## Tesztek

```bash
php artisan test    # 74 teszt: protobuf-dekodolas, keses-szamitas,
                    # duplikatum-szures, aggregacio, oldalak, CSV, AI-fallback,
                    # Web Push kriptografia (VAPID + RFC 8291 visszafejtes),
                    # elorejelzesek, zavar-ok-elemzes, digest-e-mail, queue
```

## Környezeti változók

Lásd `.env.example`. Kötelező a gyűjtőhöz: `BKK_API_KEY`. Opcionális:
`GROQ_API_KEY` (AI-asszisztens), `NTFY_TOPIC` (push), `DIGEST_MAIL_TO`
+ `MAIL_*` (digest-e-mail), `VAPID_SUBJECT` (Web Push – a kulcspárt a
`php artisan kfg:push-keys` generálja a `kfg_config`-ba). Az app minden kulcs
nélkül is elindul – csak a gyűjtő/AI/push/e-mail funkció marad ki.

## Dokumentáció

- `MODSZERTAN.md` – a mutatók definíciója, a döntések, az ismert korlátok,
  és a port során felfedett finomítások (amelyek az APEX-verzióba is\n  visszakerültek – a két implementáció szinkronban van).
- `docs/adatbazis-sema.md` – a séma dokumentációja (táblázat).
- `docs/TELEPITES.md` – telepítés nulláról (helyi + konténer + PostgreSQL).
- `docs/HOSTOLAS-OCI.md` – ingyenes 24/7 hosztolás OCI Always Free VM-en,
  PostgreSQL-lel (docker-compose.pg.yml).
- `docs/TERV-egyoldalas.md` – egyoldalas projektterv.
- `docs/FEJLESZTESI-IRANYOK.md` – ami szándékosan kimaradt, és hogyan tovább.

---

*Adatforrás: BKK OpenData (CC BY 4.0) · Az APEX-eredeti:
[kesesfigyelo-apex](https://github.com/bozsikarmand/kesesfigyelo-apex)*
