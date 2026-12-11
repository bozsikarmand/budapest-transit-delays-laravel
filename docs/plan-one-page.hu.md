Internal working note, Hungarian only.

# Késésfigyelő – egyoldalas terv

**Cél:** a budapesti közösségi közlekedés valós idejű (GTFS-RT) adatainak
folyamatos gyűjtése, és egy weboldal, amely megmutatja: **mely vonalakon, mikor és hol késnek a járatok, és ez mennyi többletvárakozást okoz az utasoknak.**

## Architektúra

```
BKK FUTÁR API (GTFS-RT: TU/VP/Alerts; GTFS zip naponta)
        |
        v
Laravel Artisan ütemező (percenként fetch + parse; óránként aggregáció;
                         3 percenként watchdog; reggel digest + push)
        |
        v
SQLite/PostgreSQL:  nyers (kfg_rt_raw) ≠ feldolgozott (kfg_rt_*) ≠
                    statikus (kfg_st_*) ≠ aggregált (kfg_agg_*)
        |
        v
Blade + Chart.js + Leaflet weboldal (9 oldal + AI-asszisztens)
```

A gyűjtő és a web ugyanabban a folyamat-térben él; nincs külön
alkalmazásszerver-réteg, amely kieshet. Hiba esetén a nyers adatból minden
újraépíthető; a parse idempotens (unique kulcsok).

## Választott vonalak (12+1)

Villamos: **1, 2, 47** (eltérő forgalom), **4, 6** (betét), **4-6** (a közös
pályás **sűrű** vonal, csúcsidőben 2–3 percenként – az „5 percnél gyakoribb"
kritérium ezért) · Busz: **7** (legforgalmasabb), **8E** (csúcsidőben sűrű),
**105** (helyi gyűjtő) · Trolibusz: **70, 72, 79**.

Szándékosan kevert: pályás/buszos, sűrű/ritka – így a mutatók eltérő
viselkedése is látszik.

## Az első mutató-ötlet

Nem „hány perc a késés", hanem **megbízhatósági pontszám (0–100)**:
medián indulási késés + P90 + az >5 perces késések aránya; sűrű vonalon a
menetrendi késés helyett a **követési szabálytalanság** (CV → plusz várakozás
perc, E[wait] ≈ H/2·(1+CV²)). Minden állításhoz megfigyelésszám tartozik.
Saját kérdés: **mennyire pontos a FUTÁR késésbecslése?** (becsült vs.
tényleges megálló-érkezés, ≥5 perces „őszinte" becslésekkel).

## Ütemterv

1–2. nap: séma + fetch/parse + statikus betöltő · 3. nap: mutatók + retenció
· 4. nap: weboldalak · 5. nap: elemzés-oldalak + AI · 6. nap: tesztek,
dokumentáció, 3 napos futás bizonyítéka · 7. nap: csomag, mintaexport, 1.0-s kiadás.
