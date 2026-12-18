[English](METHODOLOGY.md) · **Magyar**

# Módszertan – Késésfigyelő (Laravel-változat)

Ez a dokumentum az APEX/Oracle-verzió MODSZERTAN.md-jének portja: ugyanazok a
mutatók, ugyanazok a döntések – az eltéréseket (a port során javított pontokat)
a 6. szakasz gyűjti össze.

## 1. Adatforrás és annak természete

- **Statikus GTFS** (`kfg_st_*`): menetrend, a BKK nyilvános, kulcs nélkül
  letölthető ZIP-je naponta frissül (a rendszer naponta 03:40-kor újratölti,
  `kfg:fetch-static`, budapesti idő).
- **GTFS-Realtime** (`kfg_rt_*`):
  - `TripUpdates`: járat- és megállószintű **késésbecslés** (`delay` mező,
    másodperc), abszolút becsült időponttal (`time`), bizonytalansággal.
  - `VehiclePositions`: járműpozíció, aktuális megálló, jármű-állapot
    (`INCOMING_AT / STOPPED_AT / IN_TRANSIT_TO`), fedélzeti timestamp.
  - `Alerts`: forgalmi zavarok.

### 1.1 A feed becslést vagy tényleges időt ad?

Három, az adatban rejtve lévő tulajdonság, amit a nyers feedből kellett észrevenni:

1. **A BKK TripUpdatese a `delay` mezőt nem (vagy szinte nem) tölti ki** – a
   StopTimeEventben csak az abszolút becsült időpont (`time`, epoch mp) áll.
2. **A menetrendi referencia a realcity kiterjesztésben érkezik**
   (`gtfs-realtime-realcity.proto`, mező 1006): `scheduled_arrival` /
   `scheduled_departure`. Így a késés közvetlenül a feedből számítható:
   `késés = becsült indulás − menetrendi indulás` (mindkettő epoch mp).
3. **Az RT `trip_id` FUTÁR-belső azonosító, de gyakran megegyezik a statikus
   GTFS `trip_id`-vel** (~64% az élő adatban). Ezért a `kfg_trip_map`
   **közvetlen azonosító-egyezéssel** párosít, és a statikus `stop_times`-ból
   pótolja a menetrendi indulást ott, ahol a realcity-kiterjesztés nem küldi
   (pl. a 4-6 esetében egyáltalán nem).

**Statikus idők és az elfogadott sáv:** a statikus indulási idő a GTFS
szolgáltatási nap kezdetétől számít, ami budapesti idő szerint dél mínusz 12 óra.
Az óraátállítás két napján ez egy órával eltér az éjféltől. A −5 perc és +3 óra
közötti sávon kívüli késés hibás adat, és egyik késésmutatóba sem számít bele.

A `VehiclePositions` timestampje a **fedélzeti GPS-állapot** ideje: ez közelebb
áll a tényleges eseményhez.

**Döntés – „mikor indult el valóban egy jármű egy megállóból?":** két
megfigyelési csatornát külön kezelünk:
- *Becslés-alapú* indulási késés: a TripUpdates `departure.time` (percenkénti
  mintából).
- *Esemény-alapú* indulás: a VehiclePositions sorok időrendi feldolgozásával –
  ha egy jármű `STOPPED_AT` állapotból átmegy `IN_TRANSIT_TO` állapotba, az első
  ilyen minta fedélzeti timestampje az indulás ideje. A 60 mp-es mintavételezés
  miatt kb. ±1 perces felbontású.

### 1.2 Eltűnő és meg nem jelentő járatok

- Ha egy járat az adatból eltűnik, majd visszatér: a megállószintű
  `schedule_relationship` figyelésével (a `NO_DATA`/`SKIPPED` értékek ki vannak
  zárva a késésmutatókból).
- Ha egy járat egyáltalán nem jelenik meg: a tervezett (statikus) és a
  megfigyelt járatok **darabszám-összevetésével**, naponként és vonalanként
  (`kfg_agg_missing`) – mivel az RT trip_id nem kapcsolható a statikushoz,
  szintű összevetés helyett darabszám-összevetés.

## 2. A megbízhatósági mutatóim

Minden mutató mögött ott a **megfigyelésszám** (`obs_count`).

### 2.1 Vonali pontosság, óránként (`kfg_agg_route_hour`)

- `median_dep_delay`: az órában mért indulási késések **mediánja** (mp) –
  a medián ellenáll a kiugró értékeknek.
- `p90_dep_delay`: 90. percentilis – a „rossz nap" mutatója.
- `pct_dep_gt5`: az 5 percnél (300 mp) nagyobb késésű megfigyelések aránya (%).
- `avg_dep_delay`: átlag (érzékeny a torlódások hosszára, ezért csak kiegészítő).

**Reliability pontszám (0–100, v0):**
`100 − min(átlag_késés,600)/600·50 − (>5perc_arány)/100·50`
– azaz max. 50 pont levonható az átlagos késésért (10 perc fölött teljes),
és max. 50 a gyakori nagy késésekért.

### 2.2 Sűrű vonal – követési idő (4–6)

Menetrendi késés helyett az **utas szempontból releváns mutató a várakozás**:
szabályos H perces követésnél az átlagos várakozás H/2; szabálytalan követésnél
(CV = szórás/átlag):

  E[várakozás] ≈ (H/2)·(1 + CV²),  **plusz várakozás ≈ (H/2)·CV²**

A járműpozíciók alapján azonos megálló-érkezési események (első STOPPED_AT minta)
páronkénti időkülönbségéből számolunk headway-sorozatot irányonként; csak az
1–30 perces követések értékelhetők (a többi kimaradás, nem követés).

### 2.3 Késéshalmozódás a vonal mentén

Megállószinten (`kfg_agg_stop_day`) az indulási késés átlaga/mediánja: ahol a
késés **keletkezik**, ott a szakasz-késés ugrása növekszik.

### 2.4 Hiányzó járatok (`kfg_agg_missing`)

A tervezett járatok a statikus menetrendből: a szolgáltatási napon üzemelő
(`calendar_dates` exception_type=1) járatok első megállójának indulási órája.
A megfigyelt: az adott órában látott különböző RT trip_id-k száma. A különbség
lehet valódi kiesés vagy azonosítási határ – ezért a táblázat mellett mindig ott
a megfigyelésszám. A többletjárat nem „negatív hiány".

### 2.5 A saját kérdésem – mennyire pontos a FUTÁR késésbecslése?

**Kérdés:** a feed `departure_time` mezője előrejelzés. Elég-e hinni neki?

**Módszer:** ugyanazon FUTÁR `trip_id` alapján összepárosítjuk a becsült
indulást a tényleges megálló-érkezéssel (a jármű első `STOPPED_AT` perce). Csak
**őszinte előrejelzést** nézünk: az esemény előtt legalább 5 perccel készült
legfrissebb becslést. A |hiba| > 30 perc párosításokat eldobjuk (hibás
egyeztetés). Eredmény: `kfg_agg_forecast`.

## 3. „Utasnyelv"

- Ritkább vonal (H > 5 perc): a menetrendi induláshoz mért késés ≈ közvetlen
  plusz várakozás.
- Sűrű vonal: a követési szabálytalanság + a konkrét járatkiesés számít (2.2).
- Minden vonalra: „átlagosan ennyi perc plusz várakozás óránként" az
  `avg_dep_delay`-ből és a headway-CV-ből, az oldalon szövegesen is.

## 4. A gyűjtési döntéseim (Laravel-verzió)

- **Miért Laravel + SQLite/PostgreSQL?** Az eredeti verzió Oracle APEX + PL/SQL
  volt (az egész rendszer az adatbázison belül futott). A port a klasszikus
  webalkalmazás-irányt követi: a gyűjtő az alkalmazás része (Artisan-ütemező),
  az adattárolás relációs (alapból SQLite – nulla konfigurációs, egy
  paranccsal indítható; PostgreSQL-hez csak a `.env`-t kell átírni).
- **A vonalak kiválasztása (12+1):** 1, 2, 47 villamos · 4–6 közös pálya a
  sűrű vonalhoz (csúcsidőben 2–3 percenként) · 7, 8E, 105 busz · 70, 72, 79
  trolibusz. Szándékosan kevertem: pályás és buszos, csúcsidőben sűrű és ritka.
  A „4" és „6" betétjáratok külön sorok maradnak.
- **Gyakoriság**: 60 mp (TU+VP), Alerts 5 percenként. Indoklás: a FUTÁR feedje
  kb. 10–20 mp-en frissül; 60 mp a BKK irányelveivel (ne terheld) összhangban
  van; az esemény-detektáláshoz ±1 perc pontosságot ad.
- **Hol fut**: bárhol, ahol PHP fut (saját gép, VPS, konténer). Az ütemező a
  `schedule:work`/`schedule:run`; a felügyelet nélküli futás folyamatosságát az Adatminőség oldal folyamatossági számlálója mutatja.
- **Újrafuttathatóság**: nyers payload + `parse_status` állapotgép + unique
  kulcsok; a parse tetszőlegesen újraindítható (`kfg:parse --reparse=<id>`).
- **Retenció**: nyers payload 3 óra, STU 4 óra, TU/VP 48 óra, alertek 48 óra;
  az aggregátumok véglegesen megmaradnak.
- **Folyamatossági bizonyíték**: az UptimeService a jelenlegi, megszakítás
  nélküli rögzítés kezdetét és hosszát adja ezredmásodperc-pontossággal.
  Megszakításnak a TRIP_UPDATES és VEHICLE_POSITIONS feedek sikeres (HTTP 200)
  lekérdezései közti 5 percnél hosszabb szünet minősül.

## 5.1 Előrejelzések és ok-elemzés (a bővítések módszertana)

Az 1.0-s kiadás óta készült bővítések (mind visszamérhető, mindegyik mögött
megfigyelésszám áll):

- **Headway-előrejelzés** (`kfg_pred_headway`): az utolsó 2 óra 15 perces
  követési szabálytalanságát (CV) legkisebb négyzetekkel illesztett egyenesbe
  fogjuk, és a trendet extrapoláljuk a következő két 15 perces ablakra.
  Minimum 3 ablak kell; a várható plusz várakozás a szokásos
  (H/2)·CV² képlettel adódik. Korlát: rövid trend, külső zavarokat
  (baleset, lezárás) nem lát előre.
- **Megállószintű előrejelzés** (`kfg_pred_stop`): az utolsó két óra
  megállónkénti késésének obs-súlyozott átlaga adja a pontbecslést; az
  intervallum félértéke a FUTÁR-becslés aznapi medián abszolút hibája
  (minimum 30 mp). Korlát: napokon belüli trend, nem időjárásfüggő.
- **Zavarok ok-elemzése** (`kfg_alert_impact`): egy kiválasztott vonalainkat
  érintő BKK zavar órájában mért >5 perc arányt vetjük össze ugyanazon óra
  korábbi napokbeli átlagával. Pozitív eltérés = a zavar valószínűleg okozta
  a romlást; null eltérés nem bizonyít ok-okozatot (a zavar lehet a késés
  következménye is).

## 5. Az ismert korlátaim (őszintén)
- **Menetrend szerinti időpont két forrásból**: a késés forrása soronként
  `realcity_ext` vagy `static_gtfs`; amíg a statikus betöltés folyamatban van,
  egyes vonalaknál (pl. 4-6) a medián átmenetileg NULL lehet megfigyelésszám
  mellett is – ez indulási állapot, nem hiba.
- **Az „8E 0 perc" jelenség**: a FUTÁR a hétvégén is küldhet dinamikusan
  hozzáadott járatokat olyan route_id-kra, amelyek menetrend szerint nem
  közlekednek – ezekhez nincs menetrend szerinti időpont, a késésük 0/NULL, az
  obs-számuk viszont magas. A jelenség a BKK feed sajátossága.
- A `TripUpdates.delay` **becslés**: a vonal elején (nagy `uncertainty`)
  kevésbé megbízható; ezért medián + P90, nem max.
- 60 mp-es mintavételezés: az esemény-időpontok ±1 perc; a headway-CV ennek
  megfelelően enyhén torzított.
- Az eltűnő járművek oka (GPS-hiba vs. tényleges kiesés) a feedből nem dönthető
  el: a `schedule_relationship` és az ismétlődés vizsgálatával becsüljük.
- A statikus GTFS betöltése (~5M stop_times-sor) percekig tarthat – ezért fut
  éjjel 3:40-kor, szűrten (csak a választott vonalak járatainak sorai).
- Minden tárolt idő UTC; a megjelenítés Europe/Budapest.
- **Éjfél utáni járatok**: a GTFS 24 óra feletti idői (pl. „25:30" = másnap
  01:30) a hiányzó-járat elemzésben a 24+ órába kerülnek (az eredeti
  APEX-verzió viselkedése); a napok közti pontos szétválasztásuk ismert
  korlát.

## 6. A port során felfedett finomítások (a két verzió szinkronban)

A portolás közben néhány finom hiba bukkant ki az Oracle-verzióban; a
felfedezéseket vissza is hordtam az APEX-be (2026-10-19-i javítócsomag, mindkét
APEX-példányon éles). A lista azt dokumentálja, miben és miért tér el a két
megvalósítás ma – a mutatók definíciója továbbra is azonos.

1. **A napi rebuild adatvesztése – két külön orvosság, egy gyökér.** Az STU
   forrástábla 4 óra után törlődött, miközben az órás aggregátum a teljes napot
   újraépítette – a nap végén a kora reggeli órák elvesztek. Az APEX-ben a
   retenció 26 órára nőtt (a teljes nap mindig fedett); itt inkrementális órás
   build dolgozik (csak az STU-ablak által fedett órák épülnek újra).
2. **`kfg_agg_stop_hour` staging.** A megállószintű napi aggregátum az órás
   stagingből származik (a route_day mintájára: órás mediánok mediána) – így
   a „hol keletkezik a késés" elemzés teljes napot lát.
3. **`tu_count` időzóna-egységesítés.** Az eredeti SQL a `to_char(observed_at,
   'hh24')`-t (UTC) vetette össze a budapesti órával – mindkét verzióban már
   budapesti óra szerepel (APEX-be visszaportolva).
4. **`build_prediction` bekötve.** Az Oracle-verzióban a függvény megvolt, de
   nem volt ütemezve – mindkét verzióban már a build hívja (APEX-be
   visszaportolva).
5. **A `hianyzo-report` hard-coded `ora >= 16` szűrése** – mindkét verzióból
   törölve (a gyűjtés első napjára volt szabva); minden óra látszik.
6. **PWA + ntfy + tema ugyanúgy**, de a belépés sosem kell: az app nyilvános
   és csak-olvas.
7. **In-app Web Push**: az APEX-verzió tervezett VAPID-megoldása itt készült
   el külső függőség nélkül (RFC 8030 VAPID + RFC 8291 aesgcm, kézi
   implementáció, tesztelve visszafejtéssel) – lásd WebPushService.
8. **PostgreSQL-kompatibilitás**: az aggregált oszlopok decimal(12,6) típusúak
   (a PG `round(double, int)`-je nem létezik, a numeric-é igen), a két
   `substr()`-es helyet PHP-oldali feldolgozás váltotta (a timestamp/date
   SQLite-on string, PG-n natív típus), és a `serve --no-reload` kell, mert a
   Laravel dev-szerver a `.env` jelenlétekor kiszűri a környezeti változókat
   (eltűnne a konténerből a `DB_CONNECTION=pgsql`). PostgreSQL-es változat:
   `docker-compose.pg.yml` + `docs/hosting-oci.hu.md` (OCI Always Free VM,
   validálva).
