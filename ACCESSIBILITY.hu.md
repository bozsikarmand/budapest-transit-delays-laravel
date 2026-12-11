[English](ACCESSIBILITY.md) · **Magyar**

# Akadálymentesség

A Késésfigyelő célja, hogy mindenki használhassa: billentyűzettel, képernyőolvasóval, nagyítással, sötét témában és csökkentett mozgás beállítással is. A célszint a **WCAG 2.2 AA**.

## Mit teszünk érte

- **Automatikus ellenőrzés minden változtatásnál:**
  - `tests/a11y/audit.mjs`: axe-core, mind a 9 oldal, világos és sötét téma;
  - `tests/a11y/keyboard.mjs`: fókuszkezelés és billentyűzetes használat.
  - Mindkettő a CI-ban fut, a súlyos hiba megállítja a buildet.
- **Minden adat szövegesen is elérhető:** a diagramok alatt lenyitható adattábla, a térkép alatt megállónkénti és vonalankénti táblázat található.
- **Billentyűzettel teljesen használható:**
  - ugrólink a tartalomra;
  - jól látható fókusz;
  - az AI-asszisztens párbeszédablaka megtartja a fókuszt, Escape-re bezárul.
- **Az állapotot nem csak szín jelzi:** a késési kategória szövegesen is megjelenik.
- **A felhasználót nem zavarja időzítés:**
  - látható lapon nincs automatikus újratöltés, mert az megszakítaná a képernyőolvasót; a kezdőlapon „Frissítés” link jelzi az adatok idejét;
  - csökkentett mozgás beállításnál nincs animáció.

A részletes audit, a kiinduló állapot és a javítások listája: [docs/a11y/baseline.hu.md](docs/a11y/baseline.hu.md).

## Futtatás helyben

```bash
docker compose up -d --build
cd tests/a11y && npm install --no-package-lock
BASE_URL=http://localhost:8000 node audit.mjs after
BASE_URL=http://localhost:8000 node keyboard.mjs
```

## Ismert korlátok

- A térkép alapcsempéi (OpenStreetMap, Esri) külső szolgáltatásból jönnek, ezek feliratait nem tudjuk befolyásolni.
- A térkép nagyítása és mozgatása egérrel kényelmesebb. Minden ott látható adat elérhető a térkép alatti táblázatokban is.

## Visszajelzés

Ha akadályba ütközik, kérem, jelezze egy GitLab- vagy GitHub-issue-ban. Igyekszem gyorsan javítani.
