{{--
  Tablazat. Parameterek:
    $title, $headers (tomb), $rows (tombok tombje), $caption (opc.),
    $export (opc. CSV export route-parameter), $numericCols (opc. indexek)
--}}
<div class="kfg-region">
    {{-- a cimet a hivo oldalon escape-elt attributumkadj kapja (title="{{ __() }}") - nyers kimenet, kulonben dupla escape --}}
    <h2>{!! $title !!}</h2>
    <div class="kfg-region-body">
        <div class="kfg-table-wrap">
            <table class="kfg-table">
                <thead>
                    <tr>
                        @foreach($headers as $h)
                            <th>{{ $h }}</th>
                        @endforeach
                    </tr>
                </thead>
                <tbody>
                    @forelse($rows as $row)
                        <tr>
                            @foreach($row as $i => $cell)
                                <td class="{{ in_array($i, $numericCols ?? []) ? 'num' : '' }}">
                                    @if(($headers[$i] ?? '') === __('Vonal') && $cell)
                                        <span class="kfg-line-badge">{{ $cell }}</span>
                                    @else
                                        {{ $cell ?? '–' }}
                                    @endif
                                </td>
                            @endforeach
                        </tr>
                    @empty
                        <tr><td colspan="{{ count($headers) }}" class="kfg-muted">{{ __('Még nincs adat – a gyűjtő indulása után itt jelennek meg az eredmények.') }}</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if(!empty($export))
            <a class="kfg-export" href="{{ route('export', ['report' => $export]) }}">{{ __('⬇ CSV-export') }}</a>
        @endif
    </div>
    @if(!empty($caption))
        {{-- a hivo oldalon mar escape-elt attributum (caption="{{ __() }}") - nyers kimenet, kulonben dupla escape --}}
        <p class="kfg-caption">{!! $caption !!}</p>
    @endif
</div>
