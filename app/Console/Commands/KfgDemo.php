<?php

namespace App\Console\Commands;

use App\Services\Kfg\ConfigService;
use Database\Seeders\DemoSeeder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Kulcs nelkuli demo-adat betoltese (Database\Seeders\DemoSeeder).
 *
 * Valodi gyujtott adat mellett (BKK-payload vagy betoltott statikus GTFS)
 * csak --force-szal fut: a betoltes minden adattablat urit.
 */
class KfgDemo extends Command
{
    protected $signature = 'kfg:demo
        {--days=7 : Hany nap (ma + az elozo napok), 1-30}
        {--if-empty : Csak akkor tolt, ha meg nincs aggregalt adat}
        {--clear : A demo-adat torlese es a demo-mod kikapcsolasa}
        {--force : Valodi gyujtott adat felulirasa is}';

    protected $description = 'Szintetikus demo-adat (API-kulcs nelkul): minden oldal mutat adatot';

    public function handle(ConfigService $config): int
    {
        if ($this->hasRealData($config) && ! $this->option('force')) {
            $this->error('Az adatbazisban valodi gyujtott adat van - a demo ezt torolne. Ha biztos vagy benne: --force');

            return self::FAILURE;
        }

        if ($this->option('clear')) {
            DB::transaction(fn () => DemoSeeder::wipe());
            DB::table('kfg_config')->where('key', 'DEMO_MODE')->delete();
            $this->info('A demo-adat torolve, a demo-mod kikapcsolva.');

            return self::SUCCESS;
        }

        if ($this->option('if-empty') && DB::table('kfg_agg_route_day')->exists()) {
            $this->info('Mar van aggregalt adat - a demo-betoltes kimarad.');

            return self::SUCCESS;
        }

        $days = (int) $this->option('days');
        if ($days < 1 || $days > 30) {
            $this->error('A --days erteke 1 es 30 kozott lehet.');

            return self::FAILURE;
        }

        $seeder = new DemoSeeder;
        $seeder->days = $days;
        $seeder->setContainer($this->laravel)->setCommand($this);
        $seeder->__invoke();

        $this->info("Demo-adat betoltve ({$days} nap, szintetikus). Az utemezett gyujtes demo-modban all.");
        $this->line('Kikapcsolas: php artisan kfg:demo --clear');

        return self::SUCCESS;
    }

    /** Valodi adat: nyers BKK-payload vagy betoltott statikus GTFS, demo-mod nelkul. */
    private function hasRealData(ConfigService $config): bool
    {
        if ($config->isDemo()) {
            return false;
        }

        return DB::table('kfg_rt_raw')->whereNotNull('payload')->exists()
            || DB::table('kfg_st_trip')->exists();
    }
}
