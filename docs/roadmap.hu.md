Internal working note, Hungarian only.

# Fejlesztési irányok (TODO)

A FEJLESZTÉSI-IRÁNYOK lista **teljesítve** (2026-10-20): az alábbi
„rövid/közép táv" elemek mind elkészültek, a dokumentum a kész állapot
emlékeként marad.

## Elkészült
- [x] **Világos/sötét téma** a diagramokra is (a Chart.js a CSS-változókat
  olvassa; a térkép sötétben halványul).
- [x] **Teljes in-app Web Push** (VAPID): saját service worker (`public/sw.js`)
  + `kfg:push-keys` kulcsgenerálás (a privát kulcs titkosan a `kfg_config`-ban)
  + RFC 8291 payload-titkosítás kézi implementációval (külső függőség nélkül).
  A 404/410-es (megszűnt) feliratkozások automatikusan törlődnek. Az ntfy-s
  csatorna másodlagos fallback maradt.
- [x] **E-mail-értesítés** a napi digestből: `DigestMail` (szöveges e-mail),
  `DIGEST_MAIL_TO` beállítás (env vagy `kfg_config`) + SMTP.
- [x] **Naptár-nézet kiteljesítése**: hálózati átlagsor, hétvége-kiemelés,
  a hét napja a fejlécben, utolsó 30 nap, megfigyelésszám a tooltipben.

## Elkészült (közép táv)
- [x] **Headway-előrejelzés**: a következő 2×15 perc várható CV-je az utolsó
  2 óra CV-trendjének lineáris extrapolációjából (`kfg_pred_headway`).
- [x] **Megállószintű előrejelzés**: az utolsó két óra súlyozott átlaga +
  konfidencia-intervallum a FUTÁR-becslés hibájából (`kfg_pred_stop`).
- [x] **Alerts-összevetés mélyebben**: a zavaros óra >5 perc aránya vs. az
  adott óra eddigi napokbeli átlaga (`kfg_alert_impact`, ok-elemzés).
- [x] **Szervertelen (queue) feldolgozás**: `kfg:parse --queue` a pending
  sorokat a `kfg` queue-ba dobja; a worker a `start.sh` / konténer-entrypoint
  része (50+ vonalhoz skálázható, alapértelmezésben sync/soros).

## Megfontolt döntések
- **Hitelesítés nincs** (mint az APEX-verzióban): az adatok nyilvánosak
  (BKK OpenData, CC BY 4.0), az app csak olvas – a bejelentkezés csak
  súrlódás lett volna.
- **SQLite az alapértelmezett** az egy-parancsos induláshoz; PostgreSQL
  támogatott (`.env` átírás).
- **A 4 órás STU-retenció miatt** a port inkrementális órás buildet használ
  (METHODOLOGY.hu.md 6. pont) – így a kora reggeli órák sem vesznek el.
- **2026-11-04 APEX-backport:** a kfg_agg_scheduled naponta egyszer épülő
  tervezett-járatszám-táblával az óránkénti build már nem számolja újra a
  statikus GTFS-t; az óránkénti futás inkrementális (obs-ablak + utolsó
  2 óra), a teljes napi újraépítést az éjjeli `kfg:build-full` (03:30 BP)
  végzi. A retenció is az APEX-szel egységes: STU 26 óra, a nyers sorok
  metadataja 49 óra után batch-elve törlődik.
- **Kétnyelvű UI (2026-11-04, az APEX-változattal egyezően):** a teljes felület magyar
  elsődlegességgel angolul is elérhető. A forrásszövegek a Blade-fájlokban
  maradnak (a magyar kulcs = szöveg), az angol fordítás a `lang/en.json`-ban;
  a nyelvváltó a navigációban (`/lang/{locale}`, session-preferencia, az
  AI-asszisztens is a választott nyelven válaszol).
