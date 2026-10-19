# Fejlesztési irányok (TODO)

Amit **még nem valósítottam meg**, azt itt gyűjtöttem össze. Ahol
„helyettesítő" megoldás van, az most is működik; a lista a továbbfejlesztés
lehetőségeit mutatja. (Az APEX-verzió megfelelő dokumentumának portja.)

## Rövid táv
- [x] **Világos/sötét téma** a diagramokra is (a Chart.js a CSS-változókat
  olvassa; a térkép sötétben halványul).
- [ ] **Teljes in-app Web Push** (VAPID): saját service worker +
  kulcsgenerálás + aláírt küldés. Addig az ntfy-s megoldás + egykattintásos
  link a navigációban működik.
- [ ] **E-mail-értesítés** a napi digestről (helyettesítő: az ntfy push).
- [ ] **Naptár-nézet kiteljesítése**, ahogy a többnapos adat gyűlik.

## Közép táv
- [ ] **Headway-előrejelzés**: az elkövetkező 1–2 óra várható követési
  szabálytalansága egyszerű idősor-modellből.
- [ ] **Megállószintű előrejelzés**: a FUTÁR becslés pontosságának
  (`kfg_agg_forecast`) felhasználásával konfidencia-intervallum a közeljövő
  késésére.
- [ ] **Alerts-összevetés mélyebben**: a BKK Alerts feed ok-elemzése a
  késés-riasztásokhoz („zavar okozta-e?").
- [ ] **Szervertelen (queue) feldolgozás** nagyobb terheléshez: a parse
  jelenleg sorban fut percenként; 50+ vonalhoz Laravel queue + worker
  skálázna.

## Megfontolt döntések
- **Hitelesítés nincs** (mint az APEX-verzióban): az adatok nyilvánosak
  (BKK OpenData, CC BY 4.0), az app csak olvas – a bejelentkezés csak
  súrlódás lett volna.
- **SQLite az alapértelmezett** az egy-parancsos induláshoz; PostgreSQL
  támogatott (`.env` átírás).
- **A 4 órás STU-retenció miatt** a port inkrementális órás buildet használ
  (MODSZERTAN.md 6. pont) – így a kora reggeli órák sem vesznek el.
