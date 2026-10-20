<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * FELDOLGOZOTT tarolas (Oracle DDL: db/ddl/03_tables_parsed.sql portja).
 * Minden tablan unique kulcs a (raw_id, ...) - ugyanannak a nyers sornak az
 * ujboli parse-ja nem keletkeztet duplikatumot.
 */
return new class extends Migration
{
    public function up(): void
    {
        // TripUpdates: jaratszintu kesesbecslesek
        Schema::create('kfg_rt_trip_update', function (Blueprint $table) {
            $table->bigIncrements('trip_update_id');
            $table->unsignedBigInteger('raw_id');
            $table->string('entity_id', 256)->nullable();
            $table->string('trip_id', 256);
            $table->string('route_id', 64)->nullable();
            $table->integer('direction_id')->nullable();
            $table->string('trip_start_date', 8)->nullable();
            $table->string('trip_start_time', 8)->nullable();
            $table->integer('trip_schedule_rel')->nullable();
            $table->string('vehicle_id', 256)->nullable();
            $table->string('vehicle_label', 256)->nullable();
            $table->bigInteger('tu_timestamp')->nullable();
            $table->integer('tu_delay')->nullable();
            $table->timestamp('observed_at');       // a fetch ideje = a megfigyeles ideje

            $table->unique(['raw_id', 'entity_id'], 'kfg_rt_tu_uq');
            $table->index(['trip_id', 'observed_at'], 'kfg_rt_tu_ix1');
            $table->index(['route_id', 'observed_at'], 'kfg_rt_tu_ix2');
            $table->index('observed_at', 'kfg_rt_tu_ix3');
            $table->foreign('raw_id')->references('raw_id')->on('kfg_rt_raw');
        });

        // TripUpdates: megalloszinu erkezesi/indulasi kesesbecslesek
        Schema::create('kfg_rt_stop_time_update', function (Blueprint $table) {
            $table->bigIncrements('stu_id');
            $table->unsignedBigInteger('raw_id');
            $table->string('trip_id', 256);         // denormalizalt: konnyebb elemzes
            $table->integer('stop_sequence')->nullable();
            $table->string('stop_id', 64)->nullable();
            $table->integer('arrival_delay')->nullable();
            $table->bigInteger('arrival_time')->nullable();     // epoch mp (abszolut becsult)
            $table->integer('arrival_uncertainty')->nullable();
            $table->integer('departure_delay')->nullable();
            $table->bigInteger('departure_time')->nullable();
            $table->integer('departure_uncertainty')->nullable();
            $table->integer('schedule_relationship')->nullable();
            $table->bigInteger('sched_arrival_time')->nullable();   // realcity ext (mezo 1006)
            $table->bigInteger('sched_departure_time')->nullable(); // realcity ext (mezo 1006)
            $table->timestamp('observed_at');

            $table->index(['stop_id', 'observed_at'], 'kfg_rt_stu_ix1');
            $table->index(['trip_id', 'stop_sequence', 'observed_at'], 'kfg_rt_stu_ix2');
            $table->index('observed_at', 'kfg_rt_stu_ix3');
            $table->index(['trip_id', 'stop_id', 'observed_at'], 'kfg_rt_stu_ix4');
            $table->foreign('raw_id')->references('raw_id')->on('kfg_rt_raw');
        });

        // Unique kulcs coalesce-szal: (raw_id, trip_id, coalesce(stop_sequence,-1), coalesce(stop_id,'~'))
        $driver = DB::getDriverName();
        if (in_array($driver, ['sqlite', 'pgsql'])) {
            DB::statement(
                "create unique index kfg_rt_stu_uq on kfg_rt_stop_time_update (raw_id, trip_id, coalesce(stop_sequence, -1), coalesce(stop_id, '~'))"
            );
        }

        // VehiclePositions: jarmupoziciok idosorai
        Schema::create('kfg_rt_vehicle_position', function (Blueprint $table) {
            $table->bigIncrements('vehicle_pos_id');
            $table->unsignedBigInteger('raw_id');
            $table->string('entity_id', 256)->nullable();
            $table->string('trip_id', 256)->nullable();
            $table->string('route_id', 64)->nullable();
            $table->integer('direction_id')->nullable();
            $table->string('trip_start_date', 8)->nullable();
            $table->integer('trip_schedule_rel')->nullable();
            $table->string('vehicle_id', 64);
            $table->string('vehicle_label', 256)->nullable();
            $table->decimal('latitude', 12, 6)->nullable();
            $table->decimal('longitude', 12, 6)->nullable();
            $table->decimal('bearing', 12, 6)->nullable();
            $table->decimal('speed', 12, 6)->nullable();
            $table->integer('current_stop_sequence')->nullable();
            $table->string('stop_id', 64)->nullable();
            $table->integer('current_status')->nullable();  // 0 INCOMING_AT / 1 STOPPED_AT / 2 IN_TRANSIT_TO
            $table->bigInteger('vp_timestamp')->nullable();
            $table->integer('congestion_level')->nullable();
            $table->integer('occupancy_status')->nullable();
            $table->timestamp('observed_at');

            $table->unique(['raw_id', 'vehicle_id'], 'kfg_rt_vp_uq');
            $table->index(['vehicle_id', 'observed_at'], 'kfg_rt_vp_ix1');
            $table->index(['trip_id', 'observed_at'], 'kfg_rt_vp_ix2');
            $table->index(['route_id', 'direction_id', 'observed_at'], 'kfg_rt_vp_ix3');
            $table->index('observed_at', 'kfg_rt_vp_ix4');
            $table->foreign('raw_id')->references('raw_id')->on('kfg_rt_raw');
        });

        // Alerts: forgalmi zavarok (entitas + erintett elemek)
        Schema::create('kfg_rt_alert', function (Blueprint $table) {
            $table->bigIncrements('alert_row_id');
            $table->unsignedBigInteger('raw_id');
            $table->string('alert_id', 256)->nullable();    // a feed entitas id-je
            $table->integer('cause')->nullable();
            $table->integer('effect')->nullable();
            $table->text('header_text')->nullable();
            $table->text('description_text')->nullable();
            $table->timestamp('observed_at');

            $table->unique(['raw_id', 'alert_id'], 'kfg_rt_alert_uq');
            $table->foreign('raw_id')->references('raw_id')->on('kfg_rt_raw');
        });

        Schema::create('kfg_rt_alert_entity', function (Blueprint $table) {
            $table->bigIncrements('alert_entity_id');
            $table->unsignedBigInteger('raw_id');
            $table->unsignedBigInteger('alert_row_id');
            $table->string('agency_id', 64)->nullable();
            $table->string('route_id', 64)->nullable();
            $table->integer('route_type')->nullable();
            $table->string('trip_id', 256)->nullable();
            $table->string('stop_id', 64)->nullable();
            $table->boolean('affects_chosen')->default(false); // erinti-e a kivalasztott vonalainkat

            $table->index('route_id', 'kfg_rt_ae_ix1');
            $table->index('alert_row_id', 'kfg_rt_ae_ix2');
            $table->foreign('raw_id')->references('raw_id')->on('kfg_rt_raw');
            $table->foreign('alert_row_id')->references('alert_row_id')->on('kfg_rt_alert');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('kfg_rt_alert_entity');
        Schema::dropIfExists('kfg_rt_alert');
        Schema::dropIfExists('kfg_rt_vehicle_position');
        Schema::dropIfExists('kfg_rt_stop_time_update');
        Schema::dropIfExists('kfg_rt_trip_update');
    }
};
