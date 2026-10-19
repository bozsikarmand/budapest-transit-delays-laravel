<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * NYERS tarolas (Oracle DDL: db/ddl/02_tables_raw.sql portja).
 *
 * Minden lekerdezesi kiserlet egy sor. A payload a valtozatlan valasz.
 * A nyers es a feldolgozott szigetelve van: hibas feldolgozas utan a parse
 * ujrafuttathato (parse_status visszaallithato NEW-ra), az adat nem veszik el.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('kfg_rt_raw', function (Blueprint $table) {
            $table->bigIncrements('raw_id');
            $table->string('feed_type', 20);          // TRIP_UPDATES / VEHICLE_POSITIONS / ALERTS / GTFS_ZIP
            $table->timestamp('fetched_at')->useCurrent();
            $table->integer('http_status')->nullable();   // null = HTTP hiba (lasd error_msg)
            $table->bigInteger('feed_timestamp')->nullable(); // a feed sajat timestampje (epoch mp)
            $table->binary('payload')->nullable();      // nyers valasz; DUPLICATE sorokban null
            $table->integer('payload_bytes')->nullable();
            $table->text('error_msg')->nullable();      // TITKOK nelkul!
            $table->string('parse_status', 10)->default('NEW'); // NEW / OK / ERROR / DUPLICATE
            $table->timestamp('parsed_at')->nullable();
            $table->integer('entities_count')->nullable();
            $table->integer('skipped_count')->nullable();

            $table->index(['parse_status', 'feed_type', 'raw_id'], 'kfg_rt_raw_ix1');
            $table->index(['feed_type', 'fetched_at'], 'kfg_rt_raw_ix2');
        });

        // Igazi duplikacio-vedelem: egy (feed_type, feed_timestamp) parbol csak egy
        // feldolgozott/pending (OK/NEW) sor lehet. Reszleges unique index (sqlite/pgsql).
        $driver = DB::getDriverName();
        if (in_array($driver, ['sqlite', 'pgsql', 'sqlsrv'])) {
            DB::statement(
                'create unique index kfg_rt_raw_uq on kfg_rt_raw (feed_type, feed_timestamp)
                 where parse_status in (\'NEW\',\'OK\') and feed_timestamp is not null'
            );
        }

        // Konfiguracio (URL-ek, futasi parameterek; az API kulcs titokkent, is_secret=1)
        Schema::create('kfg_config', function (Blueprint $table) {
            $table->string('key', 100)->primary();
            $table->text('value')->nullable();
            $table->boolean('is_secret')->default(false);
            $table->timestamp('updated_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('kfg_rt_raw');
        Schema::dropIfExists('kfg_config');
    }
};
