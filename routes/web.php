<?php

use App\Http\Controllers\AiController;
use App\Http\Controllers\AnalysisController;
use App\Http\Controllers\CalendarController;
use App\Http\Controllers\CompareController;
use App\Http\Controllers\ExportController;
use App\Http\Controllers\FeaturesController;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\MapController;
use App\Http\Controllers\PushController;
use App\Http\Controllers\QualityController;
use App\Http\Controllers\RouteDetailController;
use App\Http\Controllers\ThreeDayController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Kesesfigyelo oldalak (az APEX app 103 navigacios menujenek portja)
|--------------------------------------------------------------------------
| Az app nyilvanos es csak-olvas (az adatok BKK OpenData, CC BY 4.0) -
| az APEX-verzio "No Authentication" dontese itt is ervenyes.
*/

Route::get('/', HomeController::class)->name('home');                              // 1. Overview
Route::get('/route', RouteDetailController::class)->name('route');                 // 2. Route detail
Route::get('/map', MapController::class)->name('map');                             // 5. Map
Route::get('/compare', CompareController::class)->name('compare');                 // 8. Compare
Route::get('/calendar', CalendarController::class)->name('calendar');              // 6. Calendar
Route::get('/analysis', AnalysisController::class)->name('analysis');              // 4. Analysis
Route::get('/data-quality', QualityController::class)->name('data-quality');       // 3. Data quality
Route::get('/three-days', ThreeDayController::class)->name('three-days');          // 9. Three days at once
Route::get('/features', FeaturesController::class)->name('features');              // 7. Features

// Language switch (parity with APEX page 10: preference + redirect back)
Route::get('/lang/{locale}', function (string $locale) {
    abort_unless(in_array($locale, ['hu', 'en'], true), 404);
    session(['locale' => $locale]);

    return redirect()->back(fallback: route('home'));
})->name('locale.switch');

// CSV export for every table
Route::get('/export/{report}.csv', ExportController::class)->name('export');

/*
| The Hungarian paths used until December 2026 redirect permanently to the
| English ones, keeping the query string, so old links and bookmarks work.
*/
$permanent = function (string $to) {
    return function (Request $request) use ($to) {
        $query = $request->server('QUERY_STRING') ?: null;

        // A relative Location keeps the browser on the scheme it came with: behind the
        // Cloudflare tunnel the app itself only sees plain http.
        return response('', 301, ['Location' => $to.($query !== null ? '?'.$query : '')]);
    };
};
foreach ([
    'vonal' => 'route', 'terkep' => 'map', 'osszehasonlitas' => 'compare', 'naptar' => 'calendar',
    'elemzes' => 'analysis', 'adatminoseg' => 'data-quality', 'haromnap' => 'three-days', 'funkciok' => 'features',
] as $old => $new) {
    Route::get('/'.$old, $permanent('/'.$new));
}
Route::get('/nyelv/{locale}', fn (Request $request, string $locale) => $permanent('/lang/'.$locale)($request));

// AI-asszisztens (Groq)
Route::post('/api/ai/chat', [AiController::class, 'chat'])->name('ai.chat');

// In-app Web Push (VAPID) feliratkozas-kezeles
Route::get('/api/push/key', [PushController::class, 'key'])->name('push.key');
Route::post('/api/push/subscribe', [PushController::class, 'subscribe'])->name('push.subscribe');
Route::post('/api/push/unsubscribe', [PushController::class, 'unsubscribe'])->name('push.unsubscribe');
