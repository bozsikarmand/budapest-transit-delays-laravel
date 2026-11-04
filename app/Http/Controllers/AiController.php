<?php

namespace App\Http\Controllers;

use App\Services\Kfg\ConfigService;
use App\Services\Kfg\ReportQueries;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * AI-asszisztens (APEX: kfg-asszisztens agent portja).
 *
 * Groq OpenAI-kompatibilis chat completions (openai/gpt-oss-120b); a negy
 * eszkoz (keses_adatok, kovetesi_adatok, hianyzo_jaratok, idojaras_hatas)
 * az APEX "augmentSystemPrompt" mintajara a rendszerpromptba kerul JSON-kent.
 */
class AiController extends Controller
{
    private const SYSTEM_PROMPT = <<<'PROMPT'
Te a Késésfigyelő budapesti közlekedési elemző rendszer AI asszisztense vagy.
A rendszer percenként gyűjti a BKK GTFS-RT adatait (12 választott vonal: villamos 1, 2, 4-6, 47, 51; busz 7, 8E, 105; trolibusz 70, 72, 79).

A rendelkezésedre álló adat (kfg_agg_route_hour tábla, vonal+nap+óra bontásban):
- median_dep_delay: indulási késés másodpercben (medián)
- p90_dep_delay: 90. percentilis késés
- pct_dep_gt5: az 5 percnél nagyobb késések aránya százalékban
- obs_count: megfigyelésszám (mindig említsd meg, ha számolsz valamit)
- reliability pontszám: 0–100 (100 = pontos)

Szabályok:
- __NYELV_SZABALY__
- Soha ne fabrikálj adatot: csak a mellékelt JSON-ban szereplő számokra hivatkozz; ha nincs adat, azt mondd.
- Mindig jelezd, ha a kérdéshez nincs elég adat (pl. az adat gyűjtése most indult).
- Percben fogalmazz, ne másodpercben.
- A keses_adatok eszköz válasza az utolsó három budapesti nap összegzése (JSON-tömb, 'nap' mező: yyyy-mm-dd).
- A kovetesi_adatok eszköz a mai követési szabálytalanságot adja (CV: minél magasabb, annál jobban összetorlódnak a járművek; 'plusz_varakozas_perc' az utasra eső többletvárakozás).
- A hianyzo_jaratok eszköz a mai tervezett vs. látott járatokat adja vonalanként ('hianyzo' = nem jelent meg).
- Az idojaras_hatas eszköz a mai óránkénti csapadékot és a hozzá tartozó késésarányt adja - ebből lehet esős vs. száraz összevetést válaszolni. 'Ma', 'tegnap' és intervallumos kérdésekre (pl. 'az utolsó 3 napban') is ebből válaszolj; ha a kérdés intervallumos, az érintett napok adatait aggregáld fejben, és jelezd, ha valamelyik nap hiányzik.
PROMPT;

    public function chat(Request $request, ReportQueries $q, ConfigService $config)
    {
        $request->validate([
            'message' => 'required|string|max:1000',
            'history' => 'array|max:20',
            'history.*.role' => 'in:user,assistant',
            'history.*.content' => 'string|max:4000',
        ]);

        $apiKey = $config->groqApiKey();
        if (! $apiKey) {
            $reply = app()->getLocale() === 'en'
                ? 'The AI assistant has no Groq API key configured '
                    .'(php artisan kfg:set-key --groq). The other pages work without it.'
                : 'Az AI-asszisztenshez nincs beállítva Groq API-kulcs '
                    .'(php artisan kfg:set-key --groq). A többi oldal működik nélküle.';

            return response()->json(['reply' => $reply], 200);
        }

        // A negy eszkoz adatai a rendszerpromptba (augmentSystemPrompt minta)
        $tools = [
            'keses_adatok' => $q->aiKesesAdatok(),
            'kovetesi_adatok' => $q->aiKovetesiAdatok(),
            'hianyzo_jaratok' => $q->aiHianyzoJaratok(),
            'idojaras_hatas' => $q->aiIdojarasHatas(),
        ];

        // Nyelvi szabaly (APEX-paritas: a felhasznalo nyelven, minden
        // nyelven mindig ugyanolyan formatumu valasz, adat-fabrikalas nelkul)
        $nyelvSzabaly = app()->getLocale() === 'en'
            ? 'Always answer in English, concisely, in plain language (lay passengers read it). '
                .'Use the exact same response format in every language.'
            : 'Magyarul, tömören, közérthetően válaszolj (laikus utasok olvassák). '
                .'Minden nyelven mindig ugyanolyan formátumú választ adj.';

        $system = str_replace('__NYELV_SZABALY__', $nyelvSzabaly, self::SYSTEM_PROMPT)
            ."\n\nAktuális adatok (JSON):\n"
            .json_encode($tools, JSON_UNESCAPED_UNICODE);

        $messages = [['role' => 'system', 'content' => $system]];
        foreach ($request->input('history', []) as $msg) {
            $messages[] = ['role' => $msg['role'], 'content' => $msg['content']];
        }
        $messages[] = ['role' => 'user', 'content' => $request->input('message')];

        try {
            $response = Http::withToken($apiKey)
                ->timeout(30)
                ->post('https://api.groq.com/openai/v1/chat/completions', [
                    'model' => 'openai/gpt-oss-120b',
                    'messages' => $messages,
                    'temperature' => 0.3,
                    'max_tokens' => 800,
                ]);

            if (! $response->ok()) {
                Log::warning('Groq hiba', ['status' => $response->status()]);

                return response()->json(['reply' => __('Az AI-szolgáltatás most nem elérhető (HTTP :status). Próbáld később!', ['status' => $response->status()])], 200);
            }

            return response()->json([
                'reply' => $response->json('choices.0.message.content') ?? __('Nem érkezett válasz.'),
            ]);
        } catch (\Throwable $e) {
            return response()->json(['reply' => __('Hálózati hiba az AI-hívás közben.')], 200);
        }
    }
}
