{{ __('Késésfigyelő – napi összefoglaló (:nap)', ['nap' => $nap]) }}

{{ __('Átlagos medián késés:') }} {{ $atlagMedianPerc ?? '–' }} {{ __('perc') }}
{{ __('Legpontosabb vonal:') }} {{ $legjobbVonal }} ({{ $legjobbPerc }} {{ __('perc') }})
{{ __('Legrosszabb vonal:') }} {{ $legrosszabbVonal }} ({{ $legrosszabbPerc }} {{ __('perc') }})
{{ __('Hiányzó járatok:') }} {{ $hianyzoJaratok }}
{{ __('Riasztások:') }} {{ $riasztasok }}

{{ __('Részletes elemzés:') }} {{ config('app.url') }}

—
{{ __('A Késésfigyelő a BKK OpenData (CC BY 4.0) alapján, saját gyűjtésű adatokból készült riportja.') }}
