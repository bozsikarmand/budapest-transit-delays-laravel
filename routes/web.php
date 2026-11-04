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
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Kesesfigyelo oldalak (az APEX app 103 navigacios menujenek portja)
|--------------------------------------------------------------------------
| Az app nyilvanos es csak-olvas (az adatok BKK OpenData, CC BY 4.0) -
| az APEX-verzio "No Authentication" dontese itt is ervenyes.
*/

Route::get('/', HomeController::class)->name('home');                          // 1. Attekinto
Route::get('/vonal', RouteDetailController::class)->name('vonal');             // 2. Vonal reszletesen
Route::get('/terkep', MapController::class)->name('terkep');                   // 5. Terkep
Route::get('/osszehasonlitas', CompareController::class)->name('osszehasonlitas'); // 8. Osszehasonlitas
Route::get('/naptar', CalendarController::class)->name('naptar');              // 6. Naptar
Route::get('/elemzes', AnalysisController::class)->name('elemzes');            // 4. Elemzes
Route::get('/adatminoseg', QualityController::class)->name('adatminoseg');     // 3. Adatminoseg
Route::get('/haromnap', ThreeDayController::class)->name('haromnap');          // 9. 3 nap egyben
Route::get('/funkciok', FeaturesController::class)->name('funkciok');          // 7. Funkciok

// Nyelvvaltas (APEX 10. oldal paritasa: preferencia + visszairanyitas)
Route::get('/nyelv/{locale}', function (string $locale) {
    abort_unless(in_array($locale, ['hu', 'en'], true), 404);
    session(['locale' => $locale]);

    return redirect()->back(fallback: route('home'));
})->name('locale.switch');

// CSV-export minden tablazathoz
Route::get('/export/{report}.csv', ExportController::class)->name('export');

// AI-asszisztens (Groq)
Route::post('/api/ai/chat', [AiController::class, 'chat'])->name('ai.chat');

// In-app Web Push (VAPID) feliratkozas-kezeles
Route::get('/api/push/key', [PushController::class, 'key'])->name('push.key');
Route::post('/api/push/subscribe', [PushController::class, 'subscribe'])->name('push.subscribe');
Route::post('/api/push/unsubscribe', [PushController::class, 'unsubscribe'])->name('push.unsubscribe');
