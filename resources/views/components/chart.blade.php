{{--
  Chart.js diagram. Parameterek:
    $id      - canvas id
    $type    - 'line' | 'bar'
    $labels  - cimkek tomb
    $datasets - [{label, data}]
    $yMin/$yMax - opcionalis tengelyhatarok
    $legend  - legenda lathato-e
--}}
<div class="kfg-region">
    {{-- a cimet a hivo oldalon escape-elt attributumkadj kapja (title="{{ __() }}") - nyers kimenet, kulonben dupla escape --}}
    <h2>{!! $title !!}</h2>
    <div class="kfg-region-body">
        @php
            $chartSets = collect($datasets);
            $chartLabels = collect($labels)->values();
            $chartTitle = html_entity_decode(strip_tags($title));
            $fmt = fn ($v) => is_numeric($v) ? rtrim(rtrim(number_format((float) $v, 1, ',', ''), '0'), ',') : (string) $v;
            // szoveges osszefoglalo adatsoronkent: darab, legkisebb, legnagyobb, utolso (1.1.1)
            $chartSummary = $chartSets->map(function ($ds) use ($chartLabels, $fmt) {
                $vals = collect($ds['data'])->values()->filter(fn ($v) => is_numeric($v));
                if ($vals->isEmpty()) {
                    return __(':nev: nincs adat.', ['nev' => $ds['label']]);
                }
                $minK = $vals->search($vals->min());
                $maxK = $vals->search($vals->max());
                $lastK = $vals->keys()->last();

                return __(':nev: :n érték, legkisebb :min (:minc), legnagyobb :max (:maxc), utolsó :last (:lastc).', [
                    'nev' => $ds['label'], 'n' => $vals->count(),
                    'min' => $fmt($vals[$minK]), 'minc' => $chartLabels[$minK] ?? '',
                    'max' => $fmt($vals[$maxK]), 'maxc' => $chartLabels[$maxK] ?? '',
                    'last' => $fmt($vals[$lastK]), 'lastc' => $chartLabels[$lastK] ?? '',
                ]);
            })->implode(' ');
            $tableId = $id.'-adatok';
        @endphp
        {{-- 1.1.1: a canvas a kepernyoolvasonak nem olvashato; helyette szoveges
             osszefoglalo es gombbal lenyithato adattabla (a details/summary-t
             az Orca Chrome-ban nem nyitotta ki) --}}
        <figure class="kfg-chart-figure">
            <canvas class="kfg-chart" id="{{ $id }}" height="260" aria-hidden="true"></canvas>
            <figcaption class="sr-only">{{ __('Diagram:') }} {{ $chartTitle }}. {{ $chartSummary }}</figcaption>
        </figure>
        <button type="button" class="kfg-chart-toggle" aria-expanded="false" aria-controls="{{ $tableId }}" data-kfg-toggle>
            <span aria-hidden="true" class="kfg-chart-toggle-icon">▸</span> {{ __('Adatok táblázatban') }}
        </button>
        <div id="{{ $tableId }}" class="kfg-chart-data" hidden>
            <div class="kfg-table-wrap" tabindex="0" role="region" aria-label="{{ $chartTitle }}">
                <table class="kfg-table">
                    <caption class="sr-only">{{ $chartTitle }}</caption>
                    <thead>
                        <tr>
                            <th scope="col"><span class="sr-only">{{ __('Címke') }}</span></th>
                            @foreach($chartSets as $ds)
                                <th scope="col">{{ $ds['label'] }}</th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($chartLabels as $li => $lab)
                            <tr>
                                <th scope="row">{{ $lab }}</th>
                                @foreach($chartSets as $ds)
                                    <td class="num">{{ collect($ds['data'])->values()[$li] ?? '–' }}</td>
                                @endforeach
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    </div>
    @if(!empty($caption))
        {{-- a hivo oldalon mar escape-elt attributum (caption="{{ __() }}") - nyers kimenet, kulonben dupla escape --}}
        <p class="kfg-caption">{!! $caption !!}</p>
    @endif
</div>

@push('scripts')
<script>
(function () {
    var css = function (name) { return getComputedStyle(document.documentElement).getPropertyValue(name).trim(); };
    var ctx = document.getElementById(@json($id));
    if (!ctx || typeof Chart === 'undefined') return;

    var datasets = @json($datasets).map(function (ds, i) {
        var palette = ['#0f766e', '#b45309', '#7c3aed', '#dc2626'];
        return {
            label: ds.label,
            data: ds.data,
            borderColor: palette[i % palette.length],
            backgroundColor: @json($type) === 'bar' ? palette[i % palette.length] : 'transparent',
            tension: 0.25,
            pointRadius: 2.5
        };
    });

    new Chart(ctx, {
        type: @json($type),
        data: { labels: @json($labels), datasets: datasets },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            interaction: { mode: 'index', intersect: false },
            plugins: { legend: { display: {{ !empty($legend) ? 'true' : 'false' }}, labels: { color: css('--kfg-text') } } },
            scales: {
                x: { ticks: { color: css('--kfg-muted') }, grid: { color: css('--kfg-chart-grid') } },
                y: {
                    min: {{ isset($yMin) ? $yMin : 'undefined' }},
                    max: {{ isset($yMax) ? $yMax : 'undefined' }},
                    ticks: { color: css('--kfg-muted') },
                    grid: { color: css('--kfg-chart-grid') }
                }
            }
        }
    });
})();
</script>
@endpush
