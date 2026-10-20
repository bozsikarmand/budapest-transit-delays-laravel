Késésfigyelő – napi összefoglaló ({{ $nap }})

Átlagos medián késés: {{ $atlagMedianPerc ?? '–' }} perc
Legpontosabb vonal: {{ $legjobbVonal }} ({{ $legjobbPerc }} perc)
Legrosszabb vonal: {{ $legrosszabbVonal }} ({{ $legrosszabbPerc }} perc)
Hiányzó járatok: {{ $hianyzoJaratok }}
Riasztások: {{ $riasztasok }}

Részletes elemzés: {{ config('app.url') }}

—
A Késésfigyelő a BKK OpenData (CC BY 4.0) alapján, saját gyűjtésű adatokból készült riportja.
