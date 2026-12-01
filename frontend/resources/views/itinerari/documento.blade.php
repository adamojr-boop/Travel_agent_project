@php
    $fmt = fn ($d) => $d?->format('M, j Y');
    $valute = ['USD' => '$', 'EUR' => '€', 'GBP' => '£'];
    $sym = fn ($code) => $valute[$code ?? 'USD'] ?? ($code . ' ');
    $tripNights = $itinerario->data_inizio && $itinerario->data_fine && $itinerario->data_fine->gte($itinerario->data_inizio)
        ? (int) $itinerario->data_inizio->diffInDays($itinerario->data_fine)
        : null;
@endphp
<style>
    .doc { font-family: 'DejaVu Sans', sans-serif; color: #333; font-size: 12px; line-height: 1.5; }
    .doc h1 { color: #6b7a2a; font-size: 34px; margin: 0 0 4px; }
    .doc h2 { color: #6b7a2a; font-size: 20px; margin: 22px 0 8px; }
    .doc h3 { font-size: 15px; margin: 14px 0 4px; }
    .doc .sub { color: #888; font-size: 13px; margin-bottom: 10px; }
    .doc .banner { background: #6b7a2a; color: #fff; padding: 14px 18px; font-size: 16px; margin: 14px 0; }
    .doc table.grid { width: 100%; border-collapse: collapse; margin: 6px 0 12px; }
    .doc table.grid th, .doc table.grid td { border: 1px solid #ccc; padding: 6px 8px; text-align: left; vertical-align: top; }
    .doc table.grid th { background: #f4f4ee; font-size: 11px; color: #666; }
    .doc ul { margin: 4px 0 8px 18px; padding: 0; }
    .doc .green { color: #6b7a2a; font-weight: bold; }
    .doc .muted { color: #888; }
    .doc .service { border-top: 1px solid #ddd; padding-top: 10px; margin-top: 12px; }
    .doc .type { color: #6b7a2a; font-weight: bold; font-size: 11px; text-transform: uppercase; }
    .doc .tag { background: #eef0e0; color: #555; padding: 1px 6px; font-size: 10px; }
    .doc .facts td { padding: 2px 14px 2px 0; }
    .doc .pb { page-break-before: always; }
</style>

<div class="doc">
    <h1>Italy</h1>
    <div class="sub">{{ $itinerario->titolo }}@if($itinerario->codice) · {{ $itinerario->codice }}@endif</div>
    <div class="banner">{{ $itinerario->type === 'wedding' ? 'Destination wedding in Italy' : 'Welcome to Italy' }}</div>
    @if($itinerario->stato === 'bozza')
        <p><strong>Draft itinerary — services and availability are subject to confirmation.</strong></p>
    @else
        <p><strong>Itinerary marked as confirmed — check individual reservations and services.</strong></p>
    @endif

    <table class="grid">
        <tr>
            <th>Booking reference</th><th>Dates</th><th>Trip nights / days</th><th>People</th>
        </tr>
        <tr>
            <td>{{ $itinerario->codice ?? '—' }}</td>
            <td>@if($itinerario->data_inizio){{ $fmt($itinerario->data_inizio) }} - {{ $fmt($itinerario->data_fine) }}@else — @endif</td>
            <td>{{ $tripNights ?? '—' }} / {{ $tripNights !== null ? $tripNights + 1 : '—' }}</td>
            <td>{{ $itinerario->persone ?? '—' }}</td>
        </tr>
    </table>
    @if($tripNights !== null)
        <p class="muted">Trip nights describe the itinerary duration, not hotel nights. Accommodation, if any, is described separately in the listed services.</p>
    @endif

    <h2>Italy facts</h2>
    <table class="facts">
        @foreach(config('itinerario.italy_facts') as $k => $v)
            <tr><td class="green">{{ $k }}:</td><td>{{ $v }}</td></tr>
        @endforeach
    </table>

    <h2 class="pb">Summary</h2>
    @foreach($itinerario->giorni as $giorno)
        <div style="margin-bottom: 10px;">
            <span class="green">{{ $giorno->data ? $giorno->data->format('d/m/Y') : 'Data da definire' }} (giorno {{ $giorno->numero }})</span>
            @foreach($giorno->servizi as $s)
                <div>
                    <span class="muted">{{ $s->tipo }} ·</span>
                    @if($s->opzione)Option {{ $s->opzione }}) @endif
                    @if($s->opzionale)<span class="tag">Optional</span> @endif
                    {{ $s->titolo }}@if($s->tipo === 'Accommodation' && $s->notti) ({{ $s->notti }} {{ $s->notti === 1 ? 'night' : 'nights' }})@endif
                </div>
            @endforeach
        </div>
    @endforeach

    @foreach($itinerario->giorni as $giorno)
        <div class="pb">
            <h2>{{ $giorno->data ? $giorno->data->format('d/m/Y') : 'Data da definire' }} (giorno {{ $giorno->numero }})
                @if($giorno->citta)<br><span class="green" style="font-size: 16px;">{{ $giorno->citta }} welcomes you</span>@endif
            </h2>
            @if($giorno->intro)<p class="muted">{{ $giorno->intro }}</p>@endif

            @foreach($giorno->servizi as $s)
                <div class="service">
                    <div class="type">
                        {{ $s->tipo }}
                        @if($s->opzione) · Option {{ $s->opzione }}@endif
                        @if($s->opzionale) · <span class="tag">Optional</span>@endif
                    </div>
                    <h3>{{ $s->titolo }}</h3>

                    @if($s->descrizione)<p>{{ $s->descrizione }}</p>@endif

                    @if($s->partecipanti || $s->durata || $s->notti)
                        <table class="grid" style="width: auto;">
                            <tr>
                                @if($s->partecipanti)<th>Participants</th>@endif
                                @if($s->durata)<th>Duration</th>@endif
                                @if($s->notti)<th>Nights</th>@endif
                            </tr>
                            <tr>
                                @if($s->partecipanti)<td>{{ $s->partecipanti }}</td>@endif
                                @if($s->durata)<td>{{ $s->durata }}</td>@endif
                                @if($s->notti)<td>{{ $s->notti }}</td>@endif
                            </tr>
                        </table>
                    @endif

                    @if(!empty($s->inclusioni))
                        <strong>Inclusions:</strong>
                        <ul>@foreach($s->inclusioni as $i)<li>{{ $i }}</li>@endforeach</ul>
                    @endif
                    @if(!empty($s->esclusioni))
                        <strong>Exclusions:</strong>
                        <ul>@foreach($s->esclusioni as $e)<li>{{ $e }}</li>@endforeach</ul>
                    @endif
                    @if($s->prezzo_a_persona !== null)
                        <p><strong>Cost</strong> @if($s->tipo === 'Da classificare' && !$s->valuta){{ number_format((float) $s->prezzo_a_persona, 2, '.', ',') }} (valuta da definire)@else{{ $sym($s->valuta) }}{{ number_format((float) $s->prezzo_a_persona, 0, '.', ',') }}@endif per person</p>
                    @endif
                </div>
            @endforeach
        </div>
    @endforeach

    @if(config('itinerario.contact_email'))
        <h2 class="pb">Contact us</h2>
        <p class="green">{{ config('itinerario.contact_email') }}</p>
    @endif
    <p class="muted">Copyright © {{ now()->year }} All Rights Reserved.</p>
</div>
