<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Symfony\Component\HttpFoundation\Response;

/**
 * A felhasznalo nyelvi preferenciaja (session) alapjan allitja az app
 * lokalet. APEX-paritas: a nyelvvaltas azonnali es megmarad (session).
 */
class SetLocale
{
    public function handle(Request $request, Closure $next): Response
    {
        $locale = session('locale', config('app.locale'));

        if (in_array($locale, ['hu', 'en'], true)) {
            app()->setLocale($locale);
            Carbon::setLocale($locale); // a datum-megjeleniteshez
        }

        return $next($request);
    }
}
