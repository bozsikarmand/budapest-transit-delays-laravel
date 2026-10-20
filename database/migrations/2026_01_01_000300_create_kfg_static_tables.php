<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Statikus GTFS (menetrend) es kivalasztott vonalak
 * (Oracle DDL: db/ddl/04_tables_static.sql portja).
 */
return new class extends Migration
{
    public function up(): void
    {
        // Betoltesi naplo: melyik GTFS zipbol mikor toltottunk
        Schema::create('kfg_gtfs_load', function (Blueprint $table) {
            $table->bigIncrements('load_id');
            $table->unsignedBigInteger('raw_id');   // a GTFS_ZIP nyers sor
            $table->timestamp('loaded_at')->useCurrent();
            $table->string('feed_version', 64)->nullable();  // feed_info.feed_version, ha van
            $table->string('gtfs_version', 20)->nullable();
            $table->foreign('raw_id')->references('raw_id')->on('kfg_rt_raw');
        });

        Schema::create('kfg_st_route', function (Blueprint $table) {
            $table->string('route_id', 64)->primary();
            $table->string('agency_id', 64)->nullable();
            $table->string('route_short_name', 16)->nullable();   // "4" vagy "8E"
            $table->string('route_long_name', 200)->nullable();
            $table->integer('route_type')->nullable();            // 0 villamos / 3 busz / 11 troli
        });

        Schema::create('kfg_st_trip', function (Blueprint $table) {
            $table->string('trip_id', 256)->primary();
            $table->string('route_id', 64);
            $table->string('service_id', 64);
            $table->string('trip_headsign', 200)->nullable();
            $table->integer('direction_id')->nullable();
            $table->string('shape_id', 64)->nullable();

            $table->index(['route_id', 'service_id'], 'kfg_st_trip_ix1');
        });

        Schema::create('kfg_st_stop', function (Blueprint $table) {
            $table->string('stop_id', 64)->primary();
            $table->string('stop_name', 200)->nullable();
            $table->decimal('stop_lat', 12, 6)->nullable();
            $table->decimal('stop_lon', 12, 6)->nullable();
        });

        // Menetrendi megalloidok. A GTFS "HH:MM:SS" szoveget masodpercben is taroljuk
        // (a szolgaltatasi nap 0:00-jatol; lehet > 86400, pl. "25:30:00" = 91800).
        Schema::create('kfg_st_stop_time', function (Blueprint $table) {
            $table->string('trip_id', 256);
            $table->integer('stop_sequence');
            $table->string('stop_id', 64);
            $table->string('arrival_time', 8)->nullable();
            $table->string('departure_time', 8)->nullable();
            $table->integer('arrival_secs')->nullable();
            $table->integer('departure_secs')->nullable();

            $table->primary(['trip_id', 'stop_sequence'], 'kfg_st_stop_time_pk');
            $table->index('stop_id', 'kfg_st_st_ix2');
        });

        // Szolgaltatasi napok
        Schema::create('kfg_st_calendar', function (Blueprint $table) {
            $table->string('service_id', 64);
            $table->integer('monday')->nullable();
            $table->integer('tuesday')->nullable();
            $table->integer('wednesday')->nullable();
            $table->integer('thursday')->nullable();
            $table->integer('friday')->nullable();
            $table->integer('saturday')->nullable();
            $table->integer('sunday')->nullable();
            $table->string('start_date', 8)->nullable();
            $table->string('end_date', 8)->nullable();

            $table->primary('service_id', 'kfg_st_calendar_pk');
        });

        Schema::create('kfg_st_calendar_dates', function (Blueprint $table) {
            $table->string('service_id', 64);
            $table->string('date_str', 8);          // YYYYMMDD
            $table->integer('exception_type');      // 1 = uzemel, 2 = nem uzemel

            $table->primary(['service_id', 'date_str'], 'kfg_st_caldates_pk');
        });

        // A vizsgalt (kivalasztott) vonalak (short_name alapjan)
        Schema::create('kfg_chosen_route', function (Blueprint $table) {
            $table->string('route_short_name', 16)->primary();
            $table->string('route_id', 64)->nullable();    // a static GTFS-bol toltodik fel
            $table->string('note', 200)->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('kfg_chosen_route');
        Schema::dropIfExists('kfg_st_calendar_dates');
        Schema::dropIfExists('kfg_st_calendar');
        Schema::dropIfExists('kfg_st_stop_time');
        Schema::dropIfExists('kfg_st_stop');
        Schema::dropIfExists('kfg_st_trip');
        Schema::dropIfExists('kfg_st_route');
        Schema::dropIfExists('kfg_gtfs_load');
    }
};
