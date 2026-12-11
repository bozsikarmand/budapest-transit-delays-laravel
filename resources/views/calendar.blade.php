@extends('layouts.app')

@section('title', __('Késésfigyelő – Naptár'))

@section('content')
<h1 style="margin-top:0">{{ __('Napi pontszámok naptárban') }}</h1>

<div class="kfg-region">
    <h2>{{ __('Vonalankénti napi pontszám') }}</h2>
    <div class="kfg-region-body">
        @if(empty($days))
            <p class="kfg-muted" style="margin:0">{{ __('Még nincs napi pontszám – az első napi aggregáció után itt jelenik meg a naptár.') }}</p>
        @else
            <div class="kfg-table-wrap" tabindex="0" role="region" aria-label="{{ __('Vonalankénti napi pontszám') }}">
                <table class="kfg-table kfg-cal-matrix">
                    <thead>
                        <tr>
                            <th scope="col">{{ __('Vonal') }}</th>
                            @foreach($days as $day)
                                <th scope="col" class="{{ $headers[$day]->hetvege ? 'kfg-hetvege' : '' }}">{{ $headers[$day]->cimke }}</th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody>
                        <tr class="kfg-halozat">
                            <th scope="row" style="text-align:left"><span aria-hidden="true">🌐</span> {{ __('Hálózati átlag') }}</th>
                            @foreach($days as $day)
                                @php $atlag = $networkAvg[$day] ?? null; @endphp
                                <td @if($atlag !== null) class="{{ $atlag >= 90 ? 'kfg-jol' : ($atlag >= 70 ? 'kfg-kozepes' : 'kfg-rossz') }}" title="{{ __('Hálózati átlag: :atlag pont', ['atlag' => $atlag]) }}" @endif>
                                    {{ $atlag ?? '' }}
                                </td>
                            @endforeach
                        </tr>
                        @foreach($matrix as $vonal => $napok)
                            <tr>
                                <th scope="row" style="text-align:left">{{ $vonal }}</th>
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
                <span class="kfg-badge kfg-jol">{{ __('≥ 90 pont') }}</span>
                <span class="kfg-badge kfg-kozepes">{{ __('70–89 pont') }}</span>
                <span class="kfg-badge kfg-rossz">{{ __('< 70 pont') }}</span>
                {{ __('· a dőlt fejlécű oszlopok hétvégék · az utolsó 30 nap látszik') }}
            </p>
        @endif
    </div>
    <p class="kfg-caption">{{ __('A mátrix minden napra és vonalra megmutatja a megbízhatósági pontszámot (0–100) - a színek a minősítést jelzik: zöld a megbízható, sárga a közepes, piros a rossz nap. A „Hálózati átlag" sor a választott vonalak napi középértékét adja, a hétvégi oszlopok külön jelölve vannak, így a hét ritmusa is látszik. (Az APEX-verzió naptár-nézetének kiteljesített megfelelője.)') }}</p>
</div>
@endsection
