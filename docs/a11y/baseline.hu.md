[English](baseline.md) · **Magyar**

# Akadálymentességi audit: kiinduló állapot és javítások

Cél: WCAG 2.2 AA megfelelés mind a 9 oldalon, világos és sötét témában.
Eszköz: axe-core 4.10 Playwrighttal (`tests/a11y/audit.mjs`), a `wcag2a`, `wcag2aa`, `wcag21a`, `wcag21aa` és `wcag22aa` szabálycsoportokkal, csökkentett mozgás beállítással.

## Kiinduló állapot (2026-11-30)

**Élő oldal** (kesesfigyelo-laravel.armands.dev, valós adattal), 9 oldal, 2 téma:

| Szabály | WCAG | Súlyosság | Érintett elemek | Oldalak |
|---|---|---|---|---|
| `target-size` | 2.5.8 | súlyos | 1076 | térkép |
| `color-contrast` | 1.4.3 | súlyos | 46 | mind a 9 |
| `scrollable-region-focusable` | 2.1.1 | súlyos | 4 | 2 |

**Helyi példány adat nélkül:** 40 kontraszthiba és 2 görgethető régió.

Az automatikus mérés csak a hibák egy részét látja. A kódátnézés további problémákat talált:

- Nem volt ugrólink, és nem volt egységes, jól látható fókuszjelzés (2.4.1, 2.4.7).
- A navigáció nem jelezte az aktuális oldalt (`aria-current`), a mobilmenü gombja nem jelezte a nyitott állapotot (`aria-expanded`).
- Az emoji ikonokat a képernyőolvasó felolvasta.
- Az AI-asszisztens párbeszédablakából hiányzott a dialógus szerep és a cím, a fókusz nem került bele, nem maradt benne, és bezáráskor nem került vissza. A válaszokat a képernyőolvasó nem jelentette be, és az input mezőnek nem volt címkéje.
- A kezdőlap 60 másodpercenként újratöltötte magát, akkor is, ha a felhasználó épp gépelt vagy a párbeszédablak nyitva volt (2.2.1).
- Az üzemidő-számláló 50 ms-onként frissült, megállítási lehetőség nélkül (2.2.2).
- A diagramoknak (Chart.js canvas) és a térképnek nem volt szöveges megfelelője (1.1.1), a térkép csak színnel kódolta az állapotot (1.4.1).
- A vonalválasztó lista már a kiválasztáskor új oldalt töltött be (3.2.2).

## Javítások

| Terület | Megoldás | WCAG |
|---|---|---|
| Színek | Új `--kfg-brand-ink` szövegszín (világos `#0f766e`, sötét `#5eead4`), sötétebb `muted`, `ok`, `warn` a világos, világosabb változatok a sötét témában | 1.4.3 |
| Navigáció | Ugrólink a tartalomra, `aria-current="page"`, `aria-expanded` és `aria-controls` a menügombon, Escape a fókusz visszaadásával | 2.4.1, 4.1.2 |
| Fókusz | `:focus-visible` körvonal 3 px-es kiemelőszínnel mindkét témában | 2.4.7, 2.4.11 |
| Ikonok | Az összes díszítő emoji `aria-hidden="true"` | 1.1.1 |
| AI-párbeszéd | `role="dialog"`, `aria-modal`, `aria-labelledby`, fókuszcsapda, Escape, fókusz-visszaadás, `role="log"` és `aria-live="polite"` az üzenetekre, rejtett címke az inputon | 2.1.2, 2.4.3, 4.1.3 |
| Időzítés | Látható lapon nincs automatikus újratöltés (az Orca-bejárás szerint felolvasás közben megszakította a képernyőolvasót); helyette „Frissítés” link az utolsó frissítés idejével, és frissítés, ha a felhasználó másik lapról tér vissza; csökkentett mozgásnál az üzemidő másodpercenként frissül | 2.2.1, 2.2.2 |
| Táblázatok | A görgethető táblázat billentyűzettel elérhető régió, `th scope` | 2.1.1, 1.3.1 |
| Diagramok | `role="img"` leírással, és minden diagram alatt lenyitható adattábla | 1.1.1 |
| Térkép | 24 × 24 px-es járműjelölők; a megállók és a járművek szöveges táblázatban is elérhetők, az állapot szóval is szerepel; a több ezer jelölő nem kerül a tab-sorrendbe | 1.1.1, 1.4.1, 2.5.8 |
| Űrlapok | A vonalválasztás külön gombbal indul | 3.2.2 |
| Mozgás | `prefers-reduced-motion` mellett nincs animáció és átmenet | 2.3.3 |

## Eredmény

| | Előtte | Utána |
|---|---|---|
| Súlyos axe-hibák, élő oldal (valós adattal) | 1126 | 0 |
| Súlyos axe-hibák, helyi példány adat nélkül | 42 | 0 |
| Billentyűzetes ellenőrzések (`tests/a11y/keyboard.mjs`) | | 13 / 13 |

Az élő mérés 2026-11-30-án készült, mind a 9 oldalon, mindkét témában, 702 járművel és 552 megállóval a térképen (`tests/a11y/reports/live-after.json`). Az első élő mérés még a naptár táblázatát jelezte, ezt külön javítottuk.

**Lighthouse 12** (akadálymentességi kategória, világos téma):

| Oldal | Előtte | Utána |
|---|---|---|
| `/elemzes` | 95 (színkontraszt) | 100 |
| a többi 8 oldal | 100 | 100 |

A Lighthouse csak az alapértelmezett, világos témát méri, és a célterület méretét nem pontozza. Ezért adott majdnem mindenhol 100-at már a javítás előtt is, holott az axe a sötét témában és a térképen több mint ezer súlyos hibát talált. Emiatt a mérés alapja a két témát vizsgáló axe-audit, a Lighthouse csak kiegészítés.

## Kézi bejárás Orca képernyőolvasóval (Ubuntu, Chrome)

Az automatikus tesztek után kézi bejárás következett. Ez négy problémát talált, amit egyik szkenner sem jelzett:

| Probléma | Javítás |
|---|---|
| A kezdőlap percenkénti újratöltése felolvasás közben megszakította az Orcát (fehér villanás, a felolvasás leállt). | Látható lapon nincs automatikus újratöltés; „Frissítés” link az adatok idejével. |
| A számkártyák egyetlen szövegtömbként hangzottak el, minden címke kétszer; az 50 ms-onként változó üzemidő zavarta a felolvasást. | Lista és címsorok; az üzemidő helyett a kezdő időpont hangzik el. |
| A díszítő ikonokat és a hosszú tizedes számokat szó szerint felolvasta. | Ikonok `aria-hidden`, számok egy tizedesre. |
| A diagramokat nem olvasta fel, a lenyitható adattáblát nem nyitotta ki. | Szöveges összefoglaló adatsoronként (legkisebb, legnagyobb, utolsó érték); `aria-expanded` állapotú gomb nyitja az adattáblát. |

A javítások után a felhasználó megerősítette, hogy az Orca a kezdőlapot végigolvassa, a diagramok összefoglalóját felolvassa, és a táblázatok lenyithatók és bejárhatók.

## Regresszióvédelem

A `.github/workflows/ci.yml` minden pushra elindítja az alkalmazást Dockerben, és lefuttatja rajta az axe-auditot és a billentyűzetes tesztet. Kritikus vagy súlyos hiba esetén a build elbukik.
