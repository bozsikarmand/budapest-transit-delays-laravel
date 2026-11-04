<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * kfg_agg_scheduled - tervezett jaratszam (vonal+ora) a statikus GTFS-bol.
 *
 * APEX-backport (2026-11-04): az orankenti build_missing_trips a ~700e soros
 * statikus osszevetest NAPONTA egyszer ide irja (kfg:build-full + a statikus
 * frissites utan), az orankenti futas ebbol a kis tablabol dolgozik. Ugyanez a
 * minta volt az APEX-es 20-40 perces futasok fo oka a korlatozott CPU-n.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('kfg_agg_scheduled', function (Blueprint $table) {
            $table->string('route_id', 64);
            $table->date('nap');
            $table->integer('ora');
            $table->integer('scheduled_trips')->default(0);
            $table->primary(['route_id', 'nap', 'ora'], 'kfg_agg_scheduled_pk');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('kfg_agg_scheduled');
    }
};
