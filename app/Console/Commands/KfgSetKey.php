<?php

namespace App\Console\Commands;

use App\Services\Kfg\ConfigService;
use Illuminate\Console\Command;

/**
 * API-kulcsok titkos beallitasa (Oracle: kfg_conf.set_api_key portja).
 * A kulcs az adatbazisba kerul is_secret=1 jelolesel - a configSafe()
 * maszkolja, a hibauzenetekbe sosem kerul bele.
 */
class KfgSetKey extends Command
{
    protected $signature = 'kfg:set-key {--groq : Groq kulcs beallitasa (alapertelmezett: BKK)}';

    protected $description = 'BKK/Groq API-kulcs titkos tarolasa a kfg_config tablaban';

    public function handle(ConfigService $config): int
    {
        $isGroq = (bool) $this->option('groq');
        $name = $isGroq ? 'GROQ_API_KEY' : 'BKK_API_KEY';

        $key = $this->secret("Add meg a {$name} erteket (nem jelenik meg)");
        if ($key === null || strlen(trim($key)) < 10) {
            $this->error('Az API kulcs uresnek vagy tul rovidenek tunik.');

            return self::FAILURE;
        }

        $config->set($name, trim($key), true);
        $this->info("{$name} tarolva (titkos, hossz: ".strlen(trim($key)).' karakter).');

        return self::SUCCESS;
    }
}
