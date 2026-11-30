{{--
  Tablazat. Parameterek:
    $title, $headers (tomb), $rows (tombok tombje), $caption (opc.),
    $export (opc. CSV export route-parameter), $numericCols (opc. indexek)
--}}
<div class="kfg-region">
    {{-- a cimet a hivo oldalon escape-elt attributumkadj kapja (title="{{ __() }}") - nyers kimenet, kulonben dupla escape --}}
    <h2>{!! $title !!}</h2>
    <div class="kfg-region-body">
        {{-- 2.1.1: gorgetheto tablazat billentyuzettel is elerheto --}}
        <div class="kfg-table-wrap" tabindex="0" role="region" aria-label="{{ html_entity_decode(strip_tags($title)) }}">
            <table class="kfg-table">
                <thead>
                    <tr>
                        @foreach($headers as $h)
                            <th scope="col">{{ $h }}</th>
                        @endforeach
                    </tr>
                </thead>
                <tbody>
                    @forelse($rows as $row)
                        <tr>
                            @foreach($row as $i => $cell)
                                {{-- az elso oszlop (vonal, megallo) sorfejlec: cellankent felolvassa, melyik sorrol van szo --}}
                                <{{ $i === 0 ? 'th scope=row' : 'td' }} class="{{ in_array($i, $numericCols ?? []) ? 'num' : '' }}">
                                    @if(($headers[$i] ?? '') === __('Vonal') && $cell)
                                        <span class="kfg-line-badge">{{ $cell }}</span>
                                    @else
                                        {{ $cell ?? '–' }}
                                    @endif
                                </{{ $i === 0 ? 'th' : 'td' }}>
                            @endforeach
                        </tr>
                    @empty
                        <tr><td colspan="{{ count($headers) }}" class="kfg-muted">{{ __('Még nincs adat – a gyűjtő indulása után itt jelennek meg az eredmények.') }}</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if(!empty($export))
            <a class="kfg-export" href="{{ route('export', ['report' => $export]) }}"><span aria-hidden="true">⬇</span> {{ __('CSV-export') }}<span class="sr-only">: {{ html_entity_decode(strip_tags($title)) }}</span></a>
        @endif
    </div>
    @if(!empty($caption))
        {{-- a hivo oldalon mar escape-elt attributum (caption="{{ __() }}") - nyers kimenet, kulonben dupla escape --}}
        <p class="kfg-caption">{!! $caption !!}</p>
    @endif
</div>
