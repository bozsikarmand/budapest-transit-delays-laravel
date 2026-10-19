@extends('layouts.app')

@section('title', 'Késésfigyelő – Naptár')

@section('content')
<h1 style="margin-top:0">Napi pontszámok naptárban</h1>

<div class="kfg-region">
    <h2>Vonalankénti napi pontszám</h2>
    <div class="kfg-region-body">
        @if(empty($days))
            <p class="kfg-muted" style="margin:0">Még nincs napi pontszám – az első napi aggregáció után itt jelenik meg a naptár.</p>
        @else
            <div class="kfg-table-wrap">
                <table class="kfg-table kfg-cal-matrix">
                    <thead>
                        <tr>
                            <th>Vonal</th>
                            @foreach($days as $day)
                                <th>{{ \Carbon\Carbon::parse($day)->format('m-d') }}</th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($matrix as $vonal => $napok)
                            <tr>
                                <th style="text-align:left">{{ $vonal }}</th>
                                @foreach($days as $day)
                                    @php $cell = $napok[$day] ?? null; @endphp
                                    <td @if($cell) class="{{ $cell->css_class }}" title="{{ $cell->title }}" @endif>
                                        {{ $cell?->score ?? '' }}
                                    </td>
                                @endforeach
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <p class="kfg-small kfg-muted" style="margin:12px 0 0">
                <span class="kfg-badge kfg-jol">≥ 90 pont</span>
                <span class="kfg-badge kfg-kozepes">70–89 pont</span>
                <span class="kfg-badge kfg-rossz">&lt; 70 pont</span>
            </p>
        @endif
    </div>
    <p class="kfg-caption">A mátrix minden napra és vonalra megmutatja a megbízhatósági pontszámot (0–100) - a színek a minősítést jelzik: zöld a megbízható, sárga a közepes, piros a rossz nap. (Az APEX-verzio naptár-nézetének matrix-megfelelője.)</p>
</div>
@endsection
