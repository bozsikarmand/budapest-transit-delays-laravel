<?php

namespace App\Services\Kfg;

use Illuminate\Support\Facades\DB;
use ZipArchive;

/**
 * Statikus GTFS zip betolto (Oracle: kfg_gtfs_static + kfg_zip portja).
 *
 * Sorrend (a PL/SQL-bol hiven):
 *  1. zip kinyeres (routes/trips/stops/stop_times kotelezo; calendar,
 *     calendar_dates, feed_info opcionalis);
 *  2. regi adat torlese gyerek->szulo sorrendben (ujrafuttathato);
 *  3. routes, trips, stops, calendar, calendar_dates betoltes;
 *  4. a kivalasztott vonalak route_id-jenek feloldasa (short_name alapjan,
 *     a legtobb jarattal rendelkezo route nyer);
 *  5. stop_times SZURT betoltese (csak a kivalasztott vonalak jaratai;
 *     elotag-ellenorzessel, CSV-parse nelkul dobja a ~96%-ot);
 *  6. "csendes nulla tilott": ha 0 sor illeszkedett, az bug, nem ures nap.
 *
 * BKK oszlopsorrendek (0-alapu, a PL/SQL-bol):
 *  routes.txt:      0=agency_id, 1=route_id, 2=short_name, 3=long_name, 4=route_type
 *  trips.txt:       0=route_id, 1=trip_id, 2=service_id, 3=headsign, 4=direction_id, 6=shape_id
 *  stops.txt:       0=stop_id, 1=stop_name, 2=stop_lat, 3=stop_lon
 *  stop_times.txt:  0=trip_id, 1=stop_id, 2=arrival_time, 3=departure_time, 4=stop_sequence
 *  calendar.txt:    0=service_id, 1..7=mon..sun, 8=start_date, 9=end_date
 *  calendar_dates:  0=service_id, 1=date (YYYYMMDD), 2=exception_type (1=uzemel, 2=nem)
 */
class GtfsStaticLoader
{
    public function loadFromRaw(int $rawId): void
    {
        $raw = DB::table('kfg_rt_raw')->where('raw_id', $rawId)->first();
        if (! $raw || $raw->parse_status !== 'NEW') {
            return;
        }

        try {
            // PostgreSQL bytea oszlop eroforras-streamkent jon vissza a
            // pgsql driverrel (SQLite-n string) - normalizalni kell
            $payload = is_resource($raw->payload) ? stream_get_contents($raw->payload) : $raw->payload;
            $files = $this->extractFiles($payload);

            $feedVersion = null;
            if (isset($files['feed_info.txt'])) {
                $feedVersion = $this->feedVersion($files['feed_info.txt']);
            }

            // PostgreSQL-en egyetlen tranzakcio: az olvasok a betoltes vegeig a
            // regi menetrendet latjak (MVCC), igy a feluleten nincs ures ablak.
            // SQLite-on a perceken at nyitott irotranzakcio blokkolna a
            // percenkenti gyujtest, ott marad a ket lepes.
            if (DB::connection()->getDriverName() === 'sqlite') {
                DB::transaction(fn () => $this->replaceBaseTables($files));
                $this->resolveChosenRoutes();
                $nStopTimes = DB::transaction(fn () => $this->loadStopTimesFiltered($files['stop_times.txt']));
            } else {
                $nStopTimes = DB::transaction(function () use ($files) {
                    $this->replaceBaseTables($files);
                    $this->resolveChosenRoutes();

                    return $this->loadStopTimesFiltered($files['stop_times.txt']);
                });
            }

            $counts = [
                'routes' => DB::table('kfg_st_route')->count(),
                'trips' => DB::table('kfg_st_trip')->count(),
                'stops' => DB::table('kfg_st_stop')->count(),
                'stop_times' => $nStopTimes,
            ];

            DB::table('kfg_gtfs_load')->insert([
                'raw_id' => $rawId,
                'loaded_at' => now()->utc(),
                'feed_version' => $feedVersion,
            ]);

            // A tervezett-jaratszam aggregatum ujraepitese az uj menetrend
            // alapjan (az orankenti build_missing_trips a kfg_agg_scheduled-bol
            // dolgozik). Nem kritikus: hiba eseten az ejszakai build-full ugyis epit.
            try {
                app(MetricsBuilder::class)->buildScheduled();
            } catch (\Throwable) {
                // a betoltes sikere nem fugghet az aggregaciotol
            }

            DB::table('kfg_rt_raw')->where('raw_id', $rawId)->update([
                'parse_status' => 'OK',
                'parsed_at' => now()->utc(),
                'entities_count' => array_sum($counts),
                'error_msg' => "routes:{$counts['routes']} trips:{$counts['trips']} stops:{$counts['stops']} stop_times:{$counts['stop_times']}",
            ]);
        } catch (\Throwable $e) {
            DB::table('kfg_rt_raw')
                ->where('raw_id', $rawId)
                ->where('parse_status', 'NEW')
                ->update([
                    'parse_status' => 'ERROR',
                    'parsed_at' => now()->utc(),
                    'error_msg' => substr('GTFS betoltesi hiba: '.$e->getMessage(), 0, 4000),
                ]);
        }
    }

    /**
     * @return array<string, string> fajlnev => tartalom
     */
    private function extractFiles(string $zipPayload): array
    {
        $tmp = tempnam(sys_get_temp_dir(), 'kfg_gtfs_');
        file_put_contents($tmp, $zipPayload);

        $zip = new ZipArchive;
        if ($zip->open($tmp) !== true) {
            unlink($tmp);
            throw new \RuntimeException('A GTFS zip nem nyithato meg');
        }

        $files = [];
        foreach (['routes.txt', 'trips.txt', 'stops.txt', 'stop_times.txt', 'calendar.txt', 'calendar_dates.txt', 'feed_info.txt'] as $name) {
            $content = $zip->getFromName($name);
            if ($content !== false) {
                $files[$name] = $content;
            }
        }
        $zip->close();
        unlink($tmp);

        foreach (['routes.txt', 'trips.txt', 'stops.txt', 'stop_times.txt'] as $required) {
            if (! isset($files[$required])) {
                throw new \RuntimeException("A GTFS zipbol hianyzik: {$required}");
            }
        }

        return $files;
    }

    /** feed_info.txt elso adatsoranak 7. mezoje = feed_version */
    private function feedVersion(string $content): ?string
    {
        $lines = explode("\n", $content);
        if (count($lines) < 2) {
            return null;
        }
        $fields = self::parseCsvLine(rtrim($lines[1], "\r"));

        return $fields[6] ?? null;
    }

    /** Idezojel-tudatos CSV-szetszedes ("" escape), UTF-8-biztos. */
    public static function parseCsvLine(string $line): array
    {
        $fields = [];
        $len = strlen($line);
        $i = 0;
        $buf = '';
        $inQuotes = false;

        while ($i < $len) {
            $ch = $line[$i];
            if ($inQuotes) {
                if ($ch === '"') {
                    if ($i + 1 < $len && $line[$i + 1] === '"') {
                        $buf .= '"';
                        $i += 2;

                        continue;
                    }
                    $inQuotes = false;
                    $i++;

                    continue;
                }
                $buf .= $ch;
                $i++;
            } else {
                if ($ch === '"') {
                    $inQuotes = true;
                    $i++;
                } elseif ($ch === ',') {
                    $fields[] = $buf;
                    $buf = '';
                    $i++;
                } else {
                    $buf .= $ch;
                    $i++;
                }
            }
        }
        $fields[] = $buf;

        return $fields;
    }

    /** GTFS "HH:MM:SS" -> mp a szolgaltatasi nap 0:00-jatol; lehet > 86400! */
    public static function gtfsTimeToSecs(?string $time): ?int
    {
        if ($time === null || ! preg_match('/^\d{1,3}:\d{2}:\d{2}$/', $time)) {
            return null;
        }
        [$h, $m, $s] = array_map('intval', explode(':', $time));

        return $h * 3600 + $m * 60 + $s;
    }

    /** Szam konverzio vesszo->pont tizedessel, NLS-fuggetlenul. */
    private static function toFloat(?string $v): ?float
    {
        if ($v === null || trim($v) === '') {
            return null;
        }
        $v = str_replace(',', '.', trim($v));

        return is_numeric($v) ? (float) $v : null;
    }

    private static function toInt(?string $v): ?int
    {
        $v = trim((string) $v);

        return is_numeric($v) ? (int) $v : null;
    }

    /**
     * Sorokat olvato generator: fejlec kihagyva, \r levagva, sorhibak toleralva.
     *
     * @return \Generator<int, array<int, string>>
     */
    private static function csvRows(string $content): \Generator
    {
        $pos = 0;
        $len = strlen($content);
        $lineNo = 0;

        while ($pos < $len) {
            $eol = strpos($content, "\n", $pos);
            if ($eol === false) {
                $eol = $len;
            }
            $line = substr($content, $pos, $eol - $pos);
            $pos = $eol + 1;
            $lineNo++;
            if ($lineNo === 1) {
                continue; // fejlec
            }
            $line = rtrim($line, "\r");
            if ($line === '') {
                continue;
            }
            yield $lineNo => self::parseCsvLine($line);
        }
    }

    private function loadRoutes(string $content): void
    {
        $rows = [];
        foreach (self::csvRows($content) as $f) {
            try {
                $rows[] = [
                    'route_id' => $f[1] ?? null,
                    'agency_id' => $f[0] ?? null,
                    'route_short_name' => isset($f[2]) ? substr($f[2], 0, 16) : null,
                    'route_long_name' => isset($f[3]) ? substr($f[3], 0, 200) : null,
                    'route_type' => self::toInt($f[4] ?? null),
                ];
            } catch (\Throwable) {
                // serult sor kihagyva
            }
        }
        $this->chunkedUpsert('kfg_st_route', $rows, ['route_id']);
    }

    private function loadTrips(string $content): void
    {
        $rows = [];
        foreach (self::csvRows($content) as $f) {
            try {
                if (empty($f[1])) {
                    continue;
                }
                $rows[] = [
                    'trip_id' => $f[1],
                    'route_id' => $f[0] ?? '',
                    'service_id' => $f[2] ?? '',
                    'trip_headsign' => isset($f[3]) ? substr($f[3], 0, 200) : null,
                    'direction_id' => self::toInt($f[4] ?? null),
                    'shape_id' => $f[6] ?? null,
                ];
            } catch (\Throwable) {
            }
        }
        $this->chunkedUpsert('kfg_st_trip', $rows, ['trip_id']);
    }

    private function loadStops(string $content): void
    {
        $rows = [];
        foreach (self::csvRows($content) as $f) {
            try {
                if (empty($f[0])) {
                    continue;
                }
                $rows[] = [
                    'stop_id' => $f[0],
                    'stop_name' => isset($f[1]) ? substr($f[1], 0, 200) : null,
                    'stop_lat' => self::toFloat($f[2] ?? null),
                    'stop_lon' => self::toFloat($f[3] ?? null),
                ];
            } catch (\Throwable) {
            }
        }
        $this->chunkedUpsert('kfg_st_stop', $rows, ['stop_id']);
    }

    private function loadCalendar(?string $content): void
    {
        if ($content === null) {
            return;
        }
        $rows = [];
        foreach (self::csvRows($content) as $f) {
            try {
                if (empty($f[0])) {
                    continue;
                }
                $rows[] = [
                    'service_id' => $f[0],
                    'monday' => self::toInt($f[1] ?? null),
                    'tuesday' => self::toInt($f[2] ?? null),
                    'wednesday' => self::toInt($f[3] ?? null),
                    'thursday' => self::toInt($f[4] ?? null),
                    'friday' => self::toInt($f[5] ?? null),
                    'saturday' => self::toInt($f[6] ?? null),
                    'sunday' => self::toInt($f[7] ?? null),
                    'start_date' => $f[8] ?? null,
                    'end_date' => $f[9] ?? null,
                ];
            } catch (\Throwable) {
            }
        }
        $this->chunkedUpsert('kfg_st_calendar', $rows, ['service_id']);
    }

    private function loadCalendarDates(?string $content): void
    {
        if ($content === null) {
            return;
        }
        $rows = [];
        foreach (self::csvRows($content) as $f) {
            try {
                if (empty($f[0]) || empty($f[1])) {
                    continue;
                }
                $rows[] = [
                    'service_id' => $f[0],
                    'date_str' => $f[1],
                    'exception_type' => self::toInt($f[2] ?? null) ?? 0,
                ];
            } catch (\Throwable) {
            }
        }
        $this->chunkedUpsert('kfg_st_calendar_dates', $rows, ['service_id', 'date_str']);
    }

    /**
     * Kivalasztott vonalak route_id-jenek feloldasa: short_name alapjan a
     * legtobb jarattal biro route nyer (a PL/SQL MERGE portja).
     */
    private function resolveChosenRoutes(): void
    {
        $best = DB::table('kfg_st_route as r')
            ->leftJoin('kfg_st_trip as t', 't.route_id', '=', 'r.route_id')
            ->select('r.route_short_name', 'r.route_id', DB::raw('count(t.trip_id) as trip_db'))
            ->groupBy('r.route_short_name', 'r.route_id')
            ->orderByDesc('trip_db')
            ->get()
            ->groupBy('route_short_name')
            ->map(fn ($g) => $g->first()->route_id);

        foreach ($best as $short => $routeId) {
            DB::table('kfg_chosen_route')
                ->where('route_short_name', $short)
                ->update(['route_id' => $routeId]);
        }
    }

    /**
     * stop_times SZURT betoltese: csak a kivalasztott vonalak jarataihoz.
     * Elotag-ellenorzes (az elso vesszoig), CSV-parse nelkul dobja a tobbit.
     * Visszater: beillesztett sorok szama. 0 = kivetel (csendes nulla tilott).
     */
    /**
     * Regi statikus adat torlese (gyerek->szulo sorrendben) es az alaptablak
     * betoltese; a kivalasztott vonalak feloldasa a stop_times ELOTT kell.
     *
     * @param  array<string, string>  $files
     */
    private function replaceBaseTables(array $files): void
    {
        DB::table('kfg_st_stop_time')->delete();
        DB::table('kfg_st_trip')->delete();
        DB::table('kfg_st_stop')->delete();
        DB::table('kfg_st_route')->delete();
        DB::table('kfg_st_calendar_dates')->delete();
        DB::table('kfg_st_calendar')->delete();

        $this->loadRoutes($files['routes.txt']);
        $this->loadTrips($files['trips.txt']);
        $this->loadStops($files['stops.txt']);
        $this->loadCalendar($files['calendar.txt'] ?? null);
        $this->loadCalendarDates($files['calendar_dates.txt'] ?? null);
    }

    private function loadStopTimesFiltered(string $content): int
    {
        $trips = DB::table('kfg_st_trip as t')
            ->join('kfg_chosen_route as c', 'c.route_id', '=', 't.route_id')
            ->pluck('t.trip_id')
            ->flip()
            ->map(fn () => true)
            ->all();

        $ok = 0;
        $batch = [];

        $pos = 0;
        $len = strlen($content);
        $lineNo = 0;

        while ($pos < $len) {
            $eol = strpos($content, "\n", $pos);
            if ($eol === false) {
                $eol = $len;
            }
            $line = substr($content, $pos, $eol - $pos);
            $pos = $eol + 1;
            $lineNo++;
            if ($lineNo === 1) {
                continue; // fejlec
            }
            $line = rtrim($line, "\r");
            if ($line === '') {
                continue;
            }

            // elotag-ellenorzes parse nelkul
            $comma = strpos($line, ',');
            if ($comma === false) {
                continue;
            }
            $tid = substr($line, 0, $comma);
            if (! isset($trips[$tid])) {
                continue;
            }

            try {
                $f = self::parseCsvLine($line);
                $batch[] = [
                    'trip_id' => $f[0],
                    'stop_sequence' => self::toInt($f[4] ?? null) ?? 0,
                    'stop_id' => $f[1] ?? '',
                    'arrival_time' => $f[2] ?? null,
                    'departure_time' => $f[3] ?? null,
                    'arrival_secs' => self::gtfsTimeToSecs($f[2] ?? null),
                    'departure_secs' => self::gtfsTimeToSecs($f[3] ?? null),
                ];
                $ok++;
            } catch (\Throwable) {
                // serult sor kihagyva
            }

            if (count($batch) >= 1000) {
                DB::table('kfg_st_stop_time')->insertOrIgnore($batch);
                $batch = [];
            }
        }

        if ($batch !== []) {
            DB::table('kfg_st_stop_time')->insertOrIgnore($batch);
        }

        if ($ok === 0) {
            throw new \RuntimeException(
                'stop_times: egy sor sem illesztheto be (ures a szurt trip-halmaz vagy tomeges attrhiba)'
            );
        }

        return $ok;
    }

    private function chunkedUpsert(string $table, array $rows, array $uniqueBy): void
    {
        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table($table)->upsert($chunk, $uniqueBy);
        }
    }
}
