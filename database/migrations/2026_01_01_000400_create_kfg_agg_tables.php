<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Aggregalt elemzesi eredmenyek (Oracle DDL: db/ddl/07_tables_agg.sql +
 * 08_tables_headway.sql portja). A MetricsBuilder tolti, idempot modon
 * (torol + ujratoltes).
 */
return new class extends Migration
{
    public function up(): void
    {
        // Vonali pontossag orankenti bontasban
        Schema::create('kfg_agg_route_hour', function (Blueprint $table) {
            $table->string('route_id', 64);
            $table->date('nap');
            $table->integer('ora');
            $table->integer('obs_count')->default(0);   // megfigyelesszam: minden allitas mogott
            $table->integer('tu_count')->default(0);    // megfigyelt kulonbozo jaratok
            $table->decimal('median_dep_delay', 12, 6)->nullable();  // mp
            $table->decimal('p90_dep_delay', 12, 6)->nullable();
            $table->decimal('avg_dep_delay', 12, 6)->nullable();
            $table->decimal('pct_dep_gt5', 12, 6)->nullable();  // %: >5 perc indulasi keses

            $table->primary(['route_id', 'nap', 'ora'], 'kfg_agg_route_hour_pk');
        });

        // Kovetesi ido (headway) aggregatum: 4-6 villamos, 15 perces slotok.
        // Esemeny = jarmu elso STOPPED_AT perce egy megalloban (irany szerint).
        // CV = szoras/atlag; plusz varakozas ~ (H/2)*CV^2 (utasnyelv).
        Schema::create('kfg_agg_headway', function (Blueprint $table) {
            $table->string('route_id', 64);
            $table->date('nap');
            $table->timestamp('slot');              // 15 perces ablak kezdete (UTC)
            $table->integer('direction_id');
            $table->decimal('headway_avg_s', 12, 6)->nullable();
            $table->decimal('headway_stddev_s', 12, 6)->nullable();
            $table->decimal('cv', 12, 6)->nullable();
            $table->decimal('extra_wait_s', 12, 6)->nullable();  // (H/2)*CV^2
            $table->integer('events_count')->default(0);

            $table->primary(['route_id', 'nap', 'slot', 'direction_id'], 'kfg_agg_headway_pk');
        });

        // Tervezett vs. megfigyelt jaratok (vonal+ora) - DARABSZAM-osszevetes
        Schema::create('kfg_agg_missing', function (Blueprint $table) {
            $table->string('route_id', 64);
            $table->date('nap');
            $table->integer('ora');
            $table->integer('scheduled_trips')->default(0);
            $table->integer('observed_trips')->default(0);
            $table->integer('missing_trips')->default(0);
            $table->integer('obs_count')->default(0);   // TU sorok szama az oraban

            $table->primary(['route_id', 'nap', 'ora'], 'kfg_agg_missing_pk');
        });

        // Megalloszinu ORAS staging (port-javitas: az STU 4 oras retencioja
        // miatt a napi szintu ujraepites elvesztene a korai orakat - az oras
        // staging inkrementalisan ujraepitheto, a napi ebbol szarmazik.
        // Reszletek: METHODOLOGY.md)
        Schema::create('kfg_agg_stop_hour', function (Blueprint $table) {
            $table->string('route_id', 64);
            $table->date('nap');
            $table->integer('ora');
            $table->string('stop_id', 64);
            $table->integer('obs_count')->default(0);
            $table->decimal('avg_keses_s', 12, 6)->nullable();
            $table->decimal('median_keses_s', 12, 6)->nullable();
            $table->decimal('p90_keses_s', 12, 6)->nullable();
            $table->decimal('pct_gt5', 12, 6)->nullable();

            $table->primary(['route_id', 'nap', 'ora', 'stop_id'], 'kfg_agg_stop_hour_pk');
        });

        // Megalloszinu NAPI kesesaggregatum: a "hol keletkezik a keses" elemzes
        Schema::create('kfg_agg_stop_day', function (Blueprint $table) {
            $table->string('route_id', 64);
            $table->date('nap');
            $table->string('stop_id', 64);
            $table->integer('obs_count')->default(0);
            $table->decimal('avg_keses_s', 12, 6)->nullable();
            $table->decimal('median_keses_s', 12, 6)->nullable();
            $table->decimal('p90_keses_s', 12, 6)->nullable();
            $table->decimal('pct_gt5', 12, 6)->nullable();

            $table->primary(['route_id', 'nap', 'stop_id'], 'kfg_agg_stop_day_pk');
        });

        // Napi vonali osszefoglalo (napok kozotti osszehasonlitashoz)
        Schema::create('kfg_agg_route_day', function (Blueprint $table) {
            $table->string('route_id', 64);
            $table->date('nap');
            $table->integer('obs_count')->default(0);
            $table->decimal('median_delay_s', 12, 6)->nullable();
            $table->decimal('p90_delay_s', 12, 6)->nullable();
            $table->decimal('pct_gt5', 12, 6)->nullable();
            $table->decimal('score', 12, 6)->nullable();

            $table->primary(['route_id', 'nap'], 'kfg_agg_route_day_pk');
        });

        // SAJAT KERDES: mennyire pontos a FUTAR kesesbecslese?
        // A becsult indulast (~5 perccel az esemeny elott keszult legfrissebb
        // becsles) vetjuk ossze a tenyleges megallo-erkezessel (VP elso STOPPED_AT).
        Schema::create('kfg_agg_forecast', function (Blueprint $table) {
            $table->string('route_id', 64);
            $table->date('nap');
            $table->integer('ora');
            $table->decimal('med_abs_err_s', 12, 6)->nullable();
            $table->decimal('avg_abs_err_s', 12, 6)->nullable();
            $table->decimal('within_1min_pct', 12, 6)->nullable();   // %: |hiba| <= 60 mp
            $table->integer('obs_count')->default(0);

            $table->primary(['route_id', 'nap', 'ora'], 'kfg_agg_forecast_pk');
        });

        // Riasztasok: vonal, amelyik egy oraban szokatlanul rosszul teljesitett
        // a sajat napi atlagahoz kepest (>20 pontos %-elteres az >5 perc kesesekben)
        Schema::create('kfg_alert_feed', function (Blueprint $table) {
            $table->bigIncrements('alert_id');
            $table->string('route_id', 64);
            $table->date('nap');
            $table->integer('ora');
            $table->decimal('hourly_pct_gt5', 12, 6)->nullable();
            $table->decimal('daily_pct_gt5', 12, 6)->nullable();
            $table->timestamp('created_at');

            $table->unique(['route_id', 'nap', 'ora'], 'kfg_alert_feed_uq');
        });

        // RT trip -> statikus GTFS trip parositas
        Schema::create('kfg_trip_map', function (Blueprint $table) {
            $table->string('rt_trip_id', 256)->primary();
            $table->string('route_id', 64);
            $table->string('static_trip_id', 256)->nullable();
            $table->timestamp('mapped_at');
        });

        // Idojaras (open-meteo, kulcs nelkul) - orankent Budapest
        Schema::create('kfg_weather_hour', function (Blueprint $table) {
            $table->date('nap');
            $table->integer('ora');
            $table->decimal('precip_mm', 12, 6)->nullable();
            $table->decimal('temp_c', 12, 6)->nullable();

            $table->primary(['nap', 'ora'], 'kfg_weather_hour_pk');
        });

        // Elorejelzes: a kovetkezo orara vart pontszam (a kesobbi visszamereshez)
        Schema::create('kfg_pred_next', function (Blueprint $table) {
            $table->string('route_id', 64);
            $table->date('pred_nap');
            $table->integer('pred_ora');
            $table->decimal('pred_score', 12, 6)->nullable();
            $table->integer('days_used')->default(0);
            $table->timestamp('computed_at');

            $table->primary(['route_id', 'pred_nap', 'pred_ora'], 'kfg_pred_next_pk');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('kfg_pred_next');
        Schema::dropIfExists('kfg_weather_hour');
        Schema::dropIfExists('kfg_trip_map');
        Schema::dropIfExists('kfg_alert_feed');
        Schema::dropIfExists('kfg_agg_forecast');
        Schema::dropIfExists('kfg_agg_route_day');
        Schema::dropIfExists('kfg_agg_stop_day');
        Schema::dropIfExists('kfg_agg_stop_hour');
        Schema::dropIfExists('kfg_agg_missing');
        Schema::dropIfExists('kfg_agg_headway');
        Schema::dropIfExists('kfg_agg_route_hour');
    }
};
