<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A FEJLESZTESI-IRANYOK lista teljesitese:
 *  - kfg_push_subscription: in-app Web Push (VAPID) feliratkozasok
 *  - kfg_pred_headway: kovetesi szabalytalansag elorejelzese (CV-trend)
 *  - kfg_pred_stop: megalloszintu elorejelzes konfidencia-intervallummal
 *  - kfg_alert_impact: a BKK Alerts zavarok ok-elemzese (zavaros ora vs atlag)
 */
return new class extends Migration
{
    public function up(): void
    {
        // Web Push (VAPID) feliratkozasok - az endpoint a push-szolgaltato
        // egyedi azonositoja; a kulcsok a RFC 8291 titkositashoz kellenek.
        Schema::create('kfg_push_subscription', function (Blueprint $table) {
            $table->bigIncrements('subscription_id');
            $table->text('endpoint');                 // a bongeszo push-endpointja (unique)
            $table->string('p256dh', 512);            // nyilvanos kulcs (base64url)
            $table->string('auth', 128);              // auth-titok (base64url)
            $table->string('user_agent', 512)->nullable();
            $table->timestamp('created_at')->nullable();

            $table->unique('endpoint', 'kfg_push_sub_uq'); // SQLite kompatibilis: nem kulcscsoport
        });

        // Headway-elorejelzes: a kovetkezo 2x15 perc varhato CV-je az utolso
        // 2 ora CV-trendjenek linearis extrapolaciojabol (iranyonkent).
        Schema::create('kfg_pred_headway', function (Blueprint $table) {
            $table->string('route_id', 64);
            $table->date('nap');
            $table->timestamp('pred_slot');           // elorejelzett 15 perces ablak kezdete (UTC)
            $table->integer('direction_id');
            $table->decimal('vart_cv', 12, 6)->nullable();    // varhato szabalytalansag (extrapolalt)
            $table->decimal('vart_extra_wait_s', 12, 6)->nullable(); // (H/2)*CV^2 az utolso atlag H-val
            $table->integer('slots_used')->default(0);       // a trendhez hasznalt ablakok szama
            $table->timestamp('computed_at');

            $table->primary(['route_id', 'nap', 'pred_slot', 'direction_id'], 'kfg_pred_headway_pk');
        });

        // Megalloszintu elorejelzes a kovetkezo orara: az utolso orak
        // sulyozott atlaga, intervallum a FUTAR becslesi hibajabol
        // (kfg_agg_forecast med_abs_err_s).
        Schema::create('kfg_pred_stop', function (Blueprint $table) {
            $table->string('route_id', 64);
            $table->string('stop_id', 64);
            $table->date('nap');
            $table->integer('pred_ora');              // budapesti ora
            $table->decimal('vart_keses_s', 12, 6)->nullable();   // varhato indulasi keses (mp)
            $table->decimal('also_s', 12, 6)->nullable();         // intervallum also hatara (mp)
            $table->decimal('felso_s', 12, 6)->nullable();        // intervallum felso hatara (mp)
            $table->integer('obs_count')->default(0);     // a becsles mogotti megfigyelesszam
            $table->timestamp('computed_at');

            $table->primary(['route_id', 'stop_id', 'nap', 'pred_ora'], 'kfg_pred_stop_pk');
        });

        // Alerts ok-elemzes: egy BKK zavar altal erintett vonal-orahoz a
        // >5 perc arany a zavaros oraban vs. az adott ora eddigi atlagai.
        Schema::create('kfg_alert_impact', function (Blueprint $table) {
            $table->bigIncrements('impact_id');
            $table->unsignedBigInteger('alert_row_id');
            $table->string('route_id', 64);
            $table->date('nap');
            $table->integer('ora');                   // a zavar budapesti oraja
            $table->decimal('pct_gt5_zavaros_ora', 12, 6)->nullable();  // az orai >5 perc arany
            $table->decimal('pct_gt5_atlag', 12, 6)->nullable();        // az ora eddigi napokbeli atlaga
            $table->decimal('kulonbseg_pct', 12, 6)->nullable();        // elteres (szazalekpont)
            $table->timestamp('computed_at');

            $table->unique(['alert_row_id', 'route_id'], 'kfg_alert_impact_uq');
            $table->index('nap', 'kfg_alert_impact_ix1');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('kfg_alert_impact');
        Schema::dropIfExists('kfg_pred_stop');
        Schema::dropIfExists('kfg_pred_headway');
        Schema::dropIfExists('kfg_push_subscription');
    }
};
