<?php

namespace App\Http\Controllers;

use App\Services\Kfg\WebPushService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * In-app Web Push (VAPID) feliratkozas-kezelo vegpontok.
 * Az app nyilvanos es csak-olvas: a push-feliratkozas sem igenyel
 * bejelentkezest (az APEX "No Authentication" dontesenek megfeleloen).
 */
class PushController extends Controller
{
    /** A bongeszonek adando VAPID publikus kulcs (feliratkozashoz). */
    public function key(WebPushService $push): JsonResponse
    {
        return response()->json([
            'configured' => $push->isConfigured(),
            'publicKey' => $push->publicKey(),
        ]);
    }

    public function subscribe(Request $request, WebPushService $push): JsonResponse
    {
        if (! $push->isConfigured()) {
            return response()->json(['error' => __('A push nincs konfiguralva (kfg:push-keys).')], 503);
        }

        $data = $request->validate([
            'endpoint' => 'required|url|max:2048',
            'keys.p256dh' => 'required|string|max:512',
            'keys.auth' => 'required|string|max:128',
        ]);

        $push->subscribe(
            $data['endpoint'],
            $data['keys']['p256dh'],
            $data['keys']['auth'],
            $request->userAgent()
        );

        return response()->json(['ok' => true]);
    }

    public function unsubscribe(Request $request, WebPushService $push): JsonResponse
    {
        $data = $request->validate(['endpoint' => 'required|url|max:2048']);
        $push->unsubscribe($data['endpoint']);

        return response()->json(['ok' => true]);
    }
}
