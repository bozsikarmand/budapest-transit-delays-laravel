**English** · [Magyar](database-schema.hu.md)

# Database schema (Budapest Transit Delays, Laravel)

Raw and parsed data are kept **strictly in separate tables**: if parsing goes
wrong, everything can be rebuilt from the raw data. Table and column names are
the same as in the APEX/Oracle version (`kfg_` prefix).

## Raw storage

| Table | Role |
|---|---|
| `kfg_rt_raw` | One row per download attempt: `feed_type`, `fetched_at` (UTC), `http_status`, `feed_timestamp` (the feed's own ts), `payload` (unchanged), `error_msg`, `parse_status` (NEW/OK/ERROR/DUPLICATE) |
| `kfg_config` | Configuration (URLs, retention); secrets have `is_secret=1` – `ConfigService::configSafe()` masks them |

Dedup: partial unique index `(feed_type, feed_timestamp)` on the OK/NEW rows
(+ a check before fetching); DUPLICATE rows are stored without a payload.

## Parsed GTFS-RT

| Table | Content | Unique key (idempotency) |
|---|---|---|
| `kfg_rt_trip_update` | Trip-level delay estimate, vehicle, trip identifiers | `(raw_id, entity_id)` |
| `kfg_rt_stop_time_update` | Stop-level arrival/departure data + realcity scheduled times | `(raw_id, trip_id, coalesce(stop_sequence,-1), coalesce(stop_id,'~'))` |
| `kfg_rt_vehicle_position` | Vehicle position time series: coordinates, current stop, status | `(raw_id, vehicle_id)` |
| `kfg_rt_alert` + `kfg_rt_alert_entity` | Disruptions + affected entities (`affects_chosen`) | `(raw_id, alert_id)` |

## Static GTFS

| Table | Content |
|---|---|
| `kfg_st_route` | Routes (BKK column order: agency_id, route_id, short_name, long_name, type) |
| `kfg_st_trip` | Trips (route_id, trip_id, service_id, headsign, direction, shape) |
| `kfg_st_stop` | Stops |
| `kfg_st_stop_time` | Scheduled stop times **only for the 13 selected routes** (`arrival_secs`/`departure_secs` can exceed 24h) |
| `kfg_st_calendar` / `kfg_st_calendar_dates` | Service days |
| `kfg_chosen_route` | short_name of the selected routes + resolved `route_id` |
| `kfg_gtfs_load` | Load log (which ZIP, feed_version) |

## Aggregated analysis

| Table | Content |
|---|---|
| `kfg_agg_route_hour` | Route punctuality per hour: median/P90/mean delay, >5 min %, number of observations |
| `kfg_agg_route_day` | Daily route summary + reliability score |
| `kfg_agg_stop_hour` | Stop-level HOURLY staging (port fix: because of the 4-hour STU window, see [METHODOLOGY.md](../METHODOLOGY.md) 6.) |
| `kfg_agg_stop_day` | Stop-level daily delay aggregate (the "where does the delay originate" analysis) |
| `kfg_agg_headway` | Headway in 15-minute slots: mean, standard deviation, CV, extra wait |
| `kfg_agg_missing` | Planned vs. observed trips (route+hour, count) |
| `kfg_agg_scheduled` | Planned number of trips (route+hour) from the static GTFS – built once a day, the hourly missing-trips calculation works from it |
| `kfg_agg_forecast` | Accuracy of the FUTÁR estimate (own question): median |error|, % within 1 minute |
| `kfg_alert_feed` | Alerts (hourly >5 min share > daily average + 20 points) |
| `kfg_trip_map` | RT trip → static GTFS trip pairing |
| `kfg_weather_hour` | Weather (open-meteo): precipitation, temperature, per hour |
| `kfg_pred_next` | Prediction for the next hour (+ number of history days) |
| `kfg_pred_headway` | Headway irregularity prediction (CV trend, next 2×15 minutes) |
| `kfg_pred_stop` | Per-stop delay prediction for the next hour (± interval) |
| `kfg_alert_impact` | Cause analysis of BKK disruptions (disrupted hour vs. hour average) |
| `kfg_push_subscription` | In-app Web Push (VAPID) subscriptions |
| `kfg_api_status` | Health probes of external APIs (GROQ/NTFY/OPENMETEO) |
| `kfg_daily_digest` | Automatic daily summary (home page + push) |

## "Views"

The Oracle views (`kfg_vw_quality_hourly`, `kfg_vw_quality_obs_hourly`,
`kfg_vw_quality_gaps`, `kfg_vw_last_fetch`, `kfg_vw_uptime`, `kfg_vw_dep_delay_obs`)
are service methods in the Laravel edition (`ReportQueries`, `UptimeService`,
`MetricsBuilder::depDelayObservations`) – database-independent (the same on
SQLite and PostgreSQL).
