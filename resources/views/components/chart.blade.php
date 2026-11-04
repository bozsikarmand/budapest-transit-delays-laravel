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
        <canvas class="kfg-chart" id="{{ $id }}" height="260"></canvas>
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
