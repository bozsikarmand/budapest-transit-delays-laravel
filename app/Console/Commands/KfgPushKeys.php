<?php

namespace App\Console\Commands;

use App\Services\Kfg\ConfigService;
use App\Services\Kfg\WebPushService;
use Illuminate\Console\Command;

/**
 * VAPID kulcspar generalasa az in-app Web Push-hez.
 *
 * A privat kulcs TITKENT a kfg_config tablaba kerul (is_secret=1, a
 * configSafe maszkolja); a publikus kulcs a bongeszo push-feliratkozasahoz
 * kell - a parancs kiirja. Meglevo kulcs felulirasa: --force (a regi
 * feliratkozasok ilyenkor ervenytelenek lesznek).
 */
class KfgPushKeys extends Command
{
    protected $signature = 'kfg:push-keys {--force : Meglevo kulcs felulirasa}';

    protected $description = 'VAPID kulcspar generalasa az in-app Web Push ertesitesekhez';

    public function handle(ConfigService $config): int
    {
        if ($config->get('VAPID_PRIVATE_KEY') && ! $this->option('force')) {
            $this->error('Mar van VAPID kulcs. Felulirashoz: kfg:push-keys --force');
            $this->line('A publikus kulcs: '.$config->get('VAPID_PUBLIC_KEY'));

            return self::FAILURE;
        }

        $keys = WebPushService::generateKeys();
        $config->set('VAPID_PUBLIC_KEY', $keys['public']);
        $config->set('VAPID_PRIVATE_KEY', $keys['private_pem'], true);
        if (! $config->get('VAPID_SUBJECT')) {
            $config->set('VAPID_SUBJECT', 'mailto:admin@kesesfigyelo.local');
        }

        $this->info('VAPID kulcspar elkeszult es tarolva.');
        $this->line('Publikus kulcs (bongeszo/szerver nyilvanos):');
        $this->line($keys['public']);
        $this->line('A privat kulcs titkosan a kfg_config tablaban van (VAPID_PRIVATE_KEY).');

        return self::SUCCESS;
    }
}
