# Minta-adatcsomag

Ezt a csomagot az élő rendszer adataiból lehet generálni:

```bash
php artisan kfg:export-samples
```

– hogy látható legyen: az elemzések mögött valódi, mennyiségileg is látható
adat áll. (A nyers feed-sorok a retenció miatt rövidebb ideig élnek; a minta az
értelmezett, végleges mutatókat tartalmazza.)

| Fájl | Tartalom |
|---|---|
| `kfg_agg_route_hour.csv` | Vonali késésstatisztika óránként (medián/P90/átlag mp, >5 perc %) |
| `kfg_agg_route_day.csv` | Napi vonali összesítés + megbízhatósági pontszám |
| `kfg_agg_stop_day.csv` | Megállónkénti késés a választott vonalakon (napi) |
| `kfg_agg_headway.csv` | Követési idő szabálytalanság (CV, plusz várakozás mp) időszeletekben |
| `kfg_agg_missing.csv` | Hiányzó járatok (tervezett vs. látott) óránként |
| `kfg_agg_forecast.csv` | FUTÁR becslés pontossága (saját kérdés) óránként |
| `kfg_vw_quality_hourly.csv` | Adatminőség: a nyers fetch-sorok (óránként összesíthető) |
| `kfg_vw_uptime.csv` | Folyamatossági pillanatkép: a megszakítás nélküli futás kezdete és hossza |
| `kfg_daily_digest.csv` | A napi automatikus összefoglalók |

Oszlopdefiníciók: [docs/database-schema.hu.md](../docs/database-schema.hu.md).
