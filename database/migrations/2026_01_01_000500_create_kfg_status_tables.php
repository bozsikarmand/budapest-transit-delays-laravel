<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Kulso API-k probai + napi digest
 * (Oracle DDL: db/ddl/09_tables_api_status.sql + 10_tables_digest.sql portja).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('kfg_api_status', function (Blueprint $table) {
            $table->bigIncrements('status_id');
            $table->string('service', 32);          // GROQ | NTFY | OPENMETEO | BKK_*
            $table->timestamp('checked_at');
            $table->integer('http_status')->nullable();
            $table->integer('latency_ms')->nullable();
            $table->boolean('ok_flag');
            $table->string('note', 400)->nullable();

            $table->index(['service', 'checked_at'], 'kfg_api_status_ix1');
        });

        Schema::create('kfg_daily_digest', function (Blueprint $table) {
            $table->bigIncrements('digest_id');
            $table->date('nap');                    // az osszefoglalt nap (budapesti)
            $table->timestamp('created_at');
            $table->decimal('atlag_median_perc', 12, 6)->nullable();
            $table->string('legjobb_vonal', 64)->nullable();
            $table->decimal('legjobb_perc', 12, 6)->nullable();
            $table->string('legrosszabb_vonal', 64)->nullable();
            $table->decimal('legrosszabb_perc', 12, 6)->nullable();
            $table->integer('hianyzo_jaratok')->nullable();
            $table->integer('riasztasok')->nullable();
            $table->text('szoveg');

            $table->index('nap', 'kfg_daily_digest_ix1');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('kfg_api_status');
        Schema::dropIfExists('kfg_daily_digest');
    }
};
