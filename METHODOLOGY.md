**English** · [Magyar](METHODOLOGY.hu.md)

# Methodology – Budapest Transit Delays (Laravel edition)

This document is a port of the MODSZERTAN.md of the APEX/Oracle version: the
same metrics, the same decisions. Section 6 collects the differences (the
points fixed during the port).

## 1. Data source and its nature

- **Static GTFS** (`kfg_st_*`): the timetable. BKK's public ZIP, downloadable
  without a key, is updated daily (the system reloads it every day at 03:40,
  `kfg:fetch-static`, Budapest time).
- **GTFS-Realtime** (`kfg_rt_*`):
  - `TripUpdates`: trip- and stop-level **delay estimate** (`delay` field,
    seconds), with an absolute estimated time (`time`) and uncertainty.
  - `VehiclePositions`: vehicle position, current stop, vehicle status
    (`INCOMING_AT / STOPPED_AT / IN_TRANSIT_TO`), on-board timestamp.
  - `Alerts`: service disruptions.

### 1.1 Does the feed give an estimate or the actual time?

Three properties hidden in the data, which had to be noticed in the raw feed:

1. **BKK's TripUpdates do not (or hardly ever) fill in the `delay` field** –
   the StopTimeEvent only holds the absolute estimated time (`time`, epoch s).
2. **The scheduled reference arrives in the realcity extension**
   (`gtfs-realtime-realcity.proto`, field 1006): `scheduled_arrival` /
   `scheduled_departure`. So the delay can be computed directly from the feed:
   `delay = estimated departure − scheduled departure` (both epoch s).
3. **The RT `trip_id` is a FUTÁR-internal identifier, but it often matches the
   static GTFS `trip_id`** (~64% in live data). So `kfg_trip_map` pairs them
   by **direct identifier match**, and fills in the scheduled departure from
   the static `stop_times` where the realcity extension does not send it
   (e.g. not at all for the 4-6).

**Static times and the accepted range:** a static departure time counts from the
start of the GTFS service day, which is noon minus 12 hours in Budapest time.
This differs from midnight by one hour on the two clock-change days. Delays
outside −5 minutes to +3 hours are treated as bad data and left out of every
delay metric.

The `VehiclePositions` timestamp is the time of the **on-board GPS state**:
it is closer to the actual event.

**Decision – "when did a vehicle actually leave a stop?":** we handle two
observation channels separately:
- *Estimate-based* departure delay: the TripUpdates `departure.time` (from the
  per-minute sample).
- *Event-based* departure: by processing VehiclePositions rows in time order –
  when a vehicle moves from `STOPPED_AT` to `IN_TRANSIT_TO`, the on-board
  timestamp of the first such sample is the departure time. Because of the
  60 s sampling, the resolution is about ±1 minute.

### 1.2 Disappearing and never-appearing trips

- If a trip disappears from the data and then returns: by watching the
  stop-level `schedule_relationship` (the `NO_DATA`/`SKIPPED` values are
  excluded from the delay metrics).
- If a trip never appears at all: by **comparing counts** of planned (static)
  and observed trips, per day and per route (`kfg_agg_missing`) – since the RT
  trip_id cannot be linked to the static one, a count comparison is used
  instead of a trip-level comparison.

## 2. My reliability metrics

Every metric comes with its **number of observations** (`obs_count`).

### 2.1 Route punctuality, per hour (`kfg_agg_route_hour`)

- `median_dep_delay`: the **median** of the departure delays measured in the
  hour (s) – the median is robust against outliers.
- `p90_dep_delay`: 90th percentile – the "bad day" metric.
- `pct_dep_gt5`: the share of observations with a delay over 5 minutes
  (300 s) (%).
- `avg_dep_delay`: mean (sensitive to the length of congestion, so only
  supplementary).

**Reliability score (0–100, v0):**
`100 − min(avg_delay,600)/600·50 − (share_over_5min)/100·50`
– i.e. at most 50 points can be deducted for the average delay (in full above
10 minutes), and at most 50 for frequent large delays.

### 2.2 Busy route – headway (4–6)

Instead of schedule delay, **the metric that matters to the passenger is the
waiting time**: with a regular H-minute headway the average wait is H/2; with
an irregular headway (CV = standard deviation/mean):

  E[wait] ≈ (H/2)·(1 + CV²),  **extra wait ≈ (H/2)·CV²**

From the vehicle positions we compute a headway series per direction from the
pairwise time differences of arrival events at the same stop (first
STOPPED_AT sample); only headways of 1–30 minutes are evaluated (the rest are
gaps, not headways).

### 2.3 Delay build-up along the route

At stop level (`kfg_agg_stop_day`) the mean/median of the departure delay:
where the delay **originates**, the jump in section delay grows.

### 2.4 Missing trips (`kfg_agg_missing`)

The planned trips come from the static timetable: the departure hour at the
first stop of the trips running on the service day (`calendar_dates`
exception_type=1). Observed: the number of distinct RT trip_ids seen in that
hour. The difference may be a real cancellation or an identification limit –
so the number of observations is always shown next to the table. An extra
trip is not a "negative shortfall".

### 2.5 My own question – how accurate is the FUTÁR delay estimate?

**Question:** the feed's `departure_time` field is a forecast. Can it be
trusted?

**Method:** using the same FUTÁR `trip_id`, we pair the estimated departure
with the actual stop arrival (the vehicle's first `STOPPED_AT` minute). We only
look at **honest forecasts**: the latest estimate made at least 5 minutes
before the event. Pairs with |error| > 30 minutes are discarded (mismatches).
Result: `kfg_agg_forecast`.

## 3. "Passenger language"

- Less frequent route (H > 5 minutes): the delay against the scheduled
  departure ≈ direct extra waiting time.
- Busy route: headway irregularity + the specific cancelled trips matter (2.2).
- For every route: "on average this many minutes of extra waiting per hour",
  from `avg_dep_delay` and the headway CV, also shown as text on the page.

## 4. My collection decisions (Laravel edition)

- **Why Laravel + SQLite/PostgreSQL?** The original version was Oracle APEX +
  PL/SQL (the whole system ran inside the database). The port follows the
  classic web application approach: the collector is part of the application
  (Artisan scheduler), storage is relational (SQLite by default – zero
  configuration, starts with one command; for PostgreSQL only the `.env`
  needs to change).
- **Route selection (12+1):** trams 1, 2, 47 · 4–6 shared track for the busy
  route (every 2–3 minutes at peak) · buses 7, 8E, 105 · trolleybuses 70, 72,
  79. Deliberately mixed: rail and bus, busy and infrequent at peak. The "4"
  and "6" short-working services stay as separate rows.
- **Frequency**: 60 s (TU+VP), Alerts every 5 minutes. Reason: the FUTÁR feed
  updates about every 10–20 s; 60 s is in line with BKK's guidelines (do not
  overload); it gives ±1 minute precision for event detection.
- **Where it runs**: anywhere PHP runs (own machine, VPS, container). The
  scheduler is `schedule:work`/`schedule:run`; the continuity of unattended
  running is shown by the continuity counter on the Data quality page.
- **Re-runnability**: raw payload + `parse_status` state machine + unique
  keys; parsing can be restarted at any time (`kfg:parse --reparse=<id>`).
- **Retention**: raw payload 3 hours, STU 4 hours, TU/VP 48 hours, alerts
  48 hours; aggregates are kept permanently.
- **Continuity proof**: UptimeService gives the start and length of the
  current uninterrupted recording with millisecond precision. A gap longer than
  5 minutes between successful (HTTP 200) requests of the TRIP_UPDATES and
  VEHICLE_POSITIONS feeds counts as an interruption.

## 5.1 Predictions and cause analysis (methodology of the extensions)

Extensions built since release 1.0 (all can be checked against later data,
and each comes with its number of observations):

- **Headway prediction** (`kfg_pred_headway`): we fit a least-squares line to
  the 15-minute headway irregularity (CV) of the last 2 hours and extrapolate
  the trend to the next two 15-minute windows. At least 3 windows are needed;
  the expected extra wait follows from the usual (H/2)·CV² formula. Limit:
  short trend, it cannot foresee external disruptions (accident, closure).
- **Stop-level prediction** (`kfg_pred_stop`): the point estimate is the
  obs-weighted mean of the per-stop delay over the last two hours; the
  half-width of the interval is the day's median absolute error of the FUTÁR
  estimate (at least 30 s). Limit: within-day trend, not weather-dependent.
- **Disruption cause analysis** (`kfg_alert_impact`): we compare the >5 minute
  share measured in the hour of a BKK disruption affecting our selected routes
  with the average of the same hour on earlier days. A positive difference =
  the disruption probably caused the deterioration; a zero difference does not
  prove causation (the disruption may also be a consequence of the delay).

## 5. My known limitations (honestly)
- **Schedule anchor from two sources**: the delay source per row is
  `realcity_ext` or `static_gtfs`; while the static load is in progress, the
  median of some routes (e.g. 4-6) may temporarily be NULL even with
  observations – this is a start-up state, not an error.
- **The "8E 0 minutes" effect**: at weekends FUTÁR may also send dynamically
  added trips for route_ids that do not run according to the timetable – these
  have no schedule anchor, their delay is 0/NULL, but their obs count is high.
  This is a property of the BKK feed.
- `TripUpdates.delay` is an **estimate**: at the start of the route (large
  `uncertainty`) it is less reliable; hence median + P90, not max.
- 60 s sampling: event times are ±1 minute; the headway CV is slightly biased
  accordingly.
- The cause of disappearing vehicles (GPS error vs. actual cancellation) cannot
  be decided from the feed: we estimate it by looking at
  `schedule_relationship` and recurrence.
- Loading the static GTFS (~5M stop_times rows) can take minutes – so it runs
  at night at 3:40, filtered (only the rows of trips on the selected routes).
- All stored times are UTC; display is Europe/Budapest.
- **Trips after midnight**: GTFS times above 24 hours (e.g. "25:30" = 01:30 the
  next day) fall into the 24+ hours in the missing-trip analysis (the
  behaviour of the original APEX version); splitting them exactly between days
  is a known limitation.

## 6. Refinements found during the port (the two versions in sync)

During the port some subtle bugs surfaced in the Oracle version; I carried the
findings back to APEX as well (fix bundle of 2026-10-19, live on both APEX
instances). The list documents how and why the two implementations differ
today – the metric definitions remain identical.

1. **Data loss in the daily rebuild – two separate remedies, one root cause.**
   The STU source table was deleted after 4 hours while the hourly aggregate
   rebuilt the whole day – at the end of the day the early morning hours were
   lost. In APEX the retention was raised to 26 hours (the whole day is always
   covered); here an incremental hourly build runs (only the hours covered by
   the STU window are rebuilt).
2. **`kfg_agg_stop_hour` staging.** The stop-level daily aggregate comes from
   the hourly staging (following route_day: median of hourly medians) – so the
   "where does the delay originate" analysis sees the whole day.
3. **`tu_count` time zone alignment.** The original SQL compared
   `to_char(observed_at, 'hh24')` (UTC) with the Budapest hour – both versions
   now use the Budapest hour (back-ported to APEX).
4. **`build_prediction` wired in.** In the Oracle version the function existed
   but was not scheduled – in both versions the build now calls it
   (back-ported to APEX).
5. **The hard-coded `ora >= 16` filter of `hianyzo-report`** – removed from
   both versions (it was tailored to the first day of collection); every hour
   is shown.
6. **PWA + ntfy + theme the same way**, but login is never needed: the app is
   public and read-only.
7. **In-app Web Push**: the planned VAPID solution of the APEX version was
   built here without an external dependency (RFC 8030 VAPID + RFC 8291
   aesgcm, hand-written implementation, tested by decryption) – see
   WebPushService.
8. **PostgreSQL compatibility**: the aggregated columns are decimal(12,6)
   (PG has no `round(double, int)`, but numeric does), the two `substr()`
   places were replaced by PHP-side processing (timestamp/date is a string on
   SQLite, a native type on PG), and `serve --no-reload` is needed because the
   Laravel dev server filters out environment variables when `.env` is present
   (`DB_CONNECTION=pgsql` would disappear from the container). PG stack:
   `docker-compose.pg.yml` + `docs/hosting-oci.md` (OCI Always Free VM,
   validated).
