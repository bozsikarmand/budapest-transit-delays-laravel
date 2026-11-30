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
        {{-- 1.1.1: a diagram kepkent jelenik meg, az adatai tablazatban is elerhetok --}}
        <canvas class="kfg-chart" id="{{ $id }}" height="260" role="img"
                aria-label="{{ html_entity_decode(strip_tags($title)) }}. {{ __('Az adatok a diagram alatti táblázatban.') }}"></canvas>
        @php($chartSets = collect($datasets))
        <details class="kfg-chart-data">
            <summary>{{ __('Adatok táblázatban') }}</summary>
            <div class="kfg-table-wrap" tabindex="0" role="region" aria-label="{{ html_entity_decode(strip_tags($title)) }}">
                <table class="kfg-table">
                    <thead>
                        <tr>
                            <th scope="col"><span class="sr-only">{{ __('Címke') }}</span></th>
                            @foreach($chartSets as $ds)
                                <th scope="col">{{ $ds['label'] }}</th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody>
                        @foreach(collect($labels)->values() as $li => $lab)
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
        </details>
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
