[English](database-schema.md) · **Magyar**

# Adatbázis-séma (Késésfigyelő, Laravel)

A nyers (raw) és a feldolgozott (parsed) adat **szigorúan külön táblákban**:
hibás feldolgozás esetén a nyers adatból minden újraépíthető. A táblanevek és
oszlopok az APEX/Oracle-verzióval azonosak (`kfg_` prefix).

## Nyers tárolás

| Tábla | Szerep |
|---|---|
| `kfg_rt_raw` | Minden letöltési kísérlet egy sor: `feed_type`, `fetched_at` (UTC), `http_status`, `feed_timestamp` (a feed saját ts-e), `payload` (változatlan), `error_msg`, `parse_status` (NEW/OK/ERROR/DUPLICATE) |
| `kfg_config` | Konfiguráció (URL-ek, retenció); a titkok `is_secret=1` – a `ConfigService::configSafe()` maszkolja |

Dedup: részleges unique index `(feed_type, feed_timestamp)` az OK/NEW sorokon
(+fetch-előtti ellenőrzés); a DUPLICATE sorok payload nélkül tárolódnak.

## Feldolgozott GTFS-RT

| Tábla | Tartalom | Unique kulcs (idempotencia) |
|---|---|---|
| `kfg_rt_trip_update` | Járatszintű késésbecslés, jármű, trip-azonosítók | `(raw_id, entity_id)` |
| `kfg_rt_stop_time_update` | Megállószintű érkezési/indulási adatok + realcity menetrendi idők | `(raw_id, trip_id, coalesce(stop_sequence,-1), coalesce(stop_id,'~'))` |
| `kfg_rt_vehicle_position` | Járműpozíció-idősor: koordináta, aktuális megálló, állapot | `(raw_id, vehicle_id)` |
| `kfg_rt_alert` + `kfg_rt_alert_entity` | Zavarok + érintett elemek (`affects_chosen`) | `(raw_id, alert_id)` |

## Statikus GTFS

| Tábla | Tartalom |
|---|---|
| `kfg_st_route` | Vonalak (BKK oszloprend: agency_id, route_id, short_name, long_name, type) |
| `kfg_st_trip` | Járatok (route_id, trip_id, service_id, headsign, direction, shape) |
| `kfg_st_stop` | Megállók |
| `kfg_st_stop_time` | Menetrendi megállóidők **csak a 13 választott vonalhoz** (`arrival_secs`/`departure_secs` > 24h-t is tud) |
| `kfg_st_calendar` / `kfg_st_calendar_dates` | Szolgáltatási napok |
| `kfg_chosen_route` | A választott vonalak short_name-je + feloldott `route_id` |
| `kfg_gtfs_load` | Betöltési napló (melyik ZIP-ből, feed_version) |

## Aggregált elemzés

| Tábla | Tartalom |
|---|---|
| `kfg_agg_route_hour` | Vonali pontosság óránként: medián/P90/átlag késés, >5 perc %, megfigyelésszám |
| `kfg_agg_route_day` | Napi vonali összesítés + megbízhatósági pontszám |
| `kfg_agg_stop_hour` | Megállószintű ÓRÁS staging (port-javítás: az STU 4 órás ablaka miatt, lásd [METHODOLOGY.hu.md](../METHODOLOGY.hu.md) 6.) |
| `kfg_agg_stop_day` | Megállószintű napi késésaggregátum (a „hol keletkezik a késés" elemzés) |
| `kfg_agg_headway` | Követési idő 15 perces slotokban: átlag, szórás, CV, plusz várakozás |
| `kfg_agg_missing` | Tervezett vs. megfigyelt járatok (vonal+óra, darabszám) |
| `kfg_agg_scheduled` | Tervezett járatszám (vonal+óra) a statikus GTFS-ből – naponta egyszer épül, az óránkénti missing-tripsz ebből dolgozik |
| `kfg_agg_forecast` | FUTÁR-becslés pontossága (saját kérdés): medián |hiba|, 1 percen belül % |
| `kfg_alert_feed` | Riasztások (órai >5 perc arány > napi átlag + 20 pont) |
| `kfg_trip_map` | RT trip → statikus GTFS trip párosítás |
| `kfg_weather_hour` | Időjárás (open-meteo): csapadék, hőmérséklet, óránként |
| `kfg_pred_next` | Előrejelzés a következő órára (+ előzmény-napok száma) |
| `kfg_pred_headway` | Követési szabálytalanság előrejelzés (CV-trend, következő 2×15 perc) |
| `kfg_pred_stop` | Megállónkénti késés-előrejelzés a következő órára (± intervallum) |
| `kfg_alert_impact` | BKK zavarok ok-elemzése (zavaros óra vs. óra-átlag) |
| `kfg_push_subscription` | In-app Web Push (VAPID) feliratkozások |
| `kfg_api_status` | Külső API-k egészségügyi próbái (GROQ/NTFY/OPENMETEO) |
| `kfg_daily_digest` | Napi automatikus összefoglaló (kezdőlap + push) |

## „Nézetek"

Az Oracle-nézetek (`kfg_vw_quality_hourly`, `kfg_vw_quality_obs_hourly`,
`kfg_vw_quality_gaps`, `kfg_vw_last_fetch`, `kfg_vw_uptime`, `kfg_vw_dep_delay_obs`)
a Laravel-verzióban szolgáltatás-metódusok (`ReportQueries`, `UptimeService`,
`MetricsBuilder::depDelayObservations`) – adatbázis-függetlenül (SQLite és
PostgreSQL felett is ugyanaz).
