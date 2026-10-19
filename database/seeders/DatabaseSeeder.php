<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Az app nyilvanos es csak-olvas (nincs felhasznaloi tabla) -
     * a seed a KFG konfiguraciot es a valasztott vonalakat tolti.
     */
    public function run(): void
    {
        $this->call(KfgSeeder::class);
    }
}
