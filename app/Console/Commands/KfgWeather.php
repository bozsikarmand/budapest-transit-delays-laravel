<?php

namespace App\Console\Commands;

use App\Services\Kfg\BkkFetcher;
use Illuminate\Console\Command;

/** Idojaras frissites (open-meteo), 6 orankent, visszamenoleg 3 nap. */
class KfgWeather extends Command
{
    protected $signature = 'kfg:fetch-weather {--days=3 : Visszamenoleg ennyi nap}';

    protected $description = 'Idojaras (csapadek, homerseklet) orankenti letoltese Budapestre';

    public function handle(BkkFetcher $fetcher): int
    {
        $ok = $fetcher->fetchWeather((int) $this->option('days'));
        $this->info($ok ? 'Idojaras frissitve.' : 'Az idojaras-lekerdezes hibas volt (naplozva).');

        return self::SUCCESS;
    }
}
