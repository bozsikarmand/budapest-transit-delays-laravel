<?php

namespace App\Console\Commands;

use App\Services\Kfg\UptimeService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Minta-adatcsomag exportja (Oracle: scripts/export_samples.sql portja).
 * Az aggregalt tablakat CSV-be menti a samples/ konyvtarba - igy lathato,
 * hogy az elemzesek mogott mennyisegileg is lathato adat all.
 */
class KfgExportSamples extends Command
{
    protected $signature = 'kfg:export-samples {--dir=samples : Celkonyvtar}';

    protected $description = 'Az aggregalt mutatok exportja CSV-be (samples/ csomag)';

    public function handle(UptimeService $uptime): int
    {
        $dir = base_path($this->option('dir'));
        if (! is_dir($dir)) {
            mkdir($dir, 0755, true);
        }

        $tables = [
            'kfg_agg_route_hour',
            'kfg_agg_route_day',
            'kfg_agg_stop_day',
            'kfg_agg_headway',
            'kfg_agg_missing',
            'kfg_agg_forecast',
            'kfg_daily_digest',
        ];

        foreach ($tables as $table) {
            $this->exportTable($table, "{$dir}/{$table}.csv");
        }

        // Adatminoseg: orankenti sikeressegek
        $this->exportQuery(
            "{$dir}/kfg_vw_quality_hourly.csv",
            ['FEED_TYPE', 'FETCHED_AT', 'HTTP_STATUS', 'FEED_TIMESTAMP', 'PAYLOAD_BYTES', 'PARSE_STATUS'],
            DB::table('kfg_rt_raw')
                ->whereNotIn('feed_type', ['GTFS_ZIP', 'WEATHER'])
                ->orderByDesc('fetched_at')
                ->limit(10000)
                ->get(['feed_type', 'fetched_at', 'http_status', 'feed_timestamp', 'payload_bytes', 'parse_status'])
                ->map(fn ($r) => [$r->feed_type, $r->fetched_at, $r->http_status, $r->feed_timestamp, $r->payload_bytes, $r->parse_status])
                ->all()
        );

        // Folyamatossagi pillanatkep
        $upt = $uptime->current();
        $this->exportQuery(
            "{$dir}/kfg_vw_uptime.csv",
            ['RUN_START_UTC', 'RUN_START_BUDAPEST', 'NAP', 'ORA', 'PERC', 'MP', 'EZREDMP', 'SZOVEG'],
            [[$upt['run_start'], $upt['run_start_bp'], $upt['nap'], $upt['ora'], $upt['perc'], $upt['mp'], $upt['ezredmp'], $upt['szoveg']]]
        );

        $this->info("A minta-csomag exportalva a {$dir} konyvtarba.");

        return self::SUCCESS;
    }

    private function exportTable(string $table, string $path): void
    {
        $rows = DB::table($table)->get();
        $header = $rows->isNotEmpty() ? array_keys((array) $rows->first()) : [];
        $this->exportQuery($path, $header, $rows->map(fn ($r) => array_values((array) $r))->all());
    }

    private function exportQuery(string $path, array $header, array $rows): void
    {
        $out = fopen($path, 'w');
        if ($header !== []) {
            fputcsv($out, array_map('strtoupper', $header));
        }
        foreach ($rows as $row) {
            fputcsv($out, $row);
        }
        fclose($out);
        $this->line('  '.basename($path).': '.count($rows).' sor');
    }
}
