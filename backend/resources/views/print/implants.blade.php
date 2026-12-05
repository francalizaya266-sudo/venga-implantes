@php
    // En el carné de la billetera entran cuatro implantes; con más, tres y "y 2 más" (todos van en la hoja).
    $onCard = count($implants) > 4 ? array_slice($implants, 0, 3) : $implants;
    $more = count($implants) - count($onCard);
    // Con uno o dos, cada uno lleva también su fecha y su pieza en palabras en una línea aparte.
    $roomy = count($onCard) <= 2;
    $surgeons = collect($implants)->pluck('doctor')->filter()->unique(fn ($doctor) => $doctor->getKey());
    $document = $patient->document_number ? ($patient->document_type?->getLabel() ?? 'Documento').' '.$patient->document_number : null;
@endphp
<x-print-layout title="Carné de implantes" :doctor="$doctor" :patient="$patient" :auto-print="false">
    @if ($whatsappUrl)
        <x-slot:actions>
            <form method="POST" action="{{ $whatsappUrl }}" target="_blank">
                @csrf
                <button type="submit" class="secondary">Enviar por WhatsApp</button>
            </form>
        </x-slot:actions>
    @endif
    <style>
        @font-face { font-family: "Poppins"; font-weight: 400; font-display: swap; src: url("{{ asset('fonts/poppins-latin-400.woff2') }}") format("woff2"); }
        @font-face { font-family: "Poppins"; font-weight: 700; font-display: swap; src: url("{{ asset('fonts/poppins-latin-700.woff2') }}") format("woff2"); }
        :root { --navy: #123361; --night: #0b1f3a; --sky: #8fc7ff; --porcelain: #f3f6fa; }

        /* Lo que falta anotar: solo en la pantalla, para completarlo antes de entregarlo. */
        .to-complete { margin: 0 0 16px; padding: 10px 12px; border-radius: 8px; background: #fffbeb; box-shadow: inset 0 0 0 1px #fcd34d; color: #78350f; font-size: .875rem; }
        .to-complete strong { display: block; margin-bottom: 2px; }
        .to-complete ul { margin: 4px 0; padding-left: 18px; }
        .to-complete a { color: #92400e; font-weight: 700; }
        .to-complete p { margin: 4px 0 0; color: #92400e; }

        .lead { margin: 0 0 12px; max-width: 62ch; }
        .implants td { padding-block: 8px; }
        .implants strong { font-size: 1rem; }
        .implants .sub { display: block; font-size: .75rem; color: var(--muted); }
        .implants .trace { display: block; white-space: nowrap; font-variant-numeric: tabular-nums; }
        .implants .sub.nowrap { white-space: nowrap; }
        .implants .tooth { font-family: "Poppins", system-ui, sans-serif; font-weight: 700; font-size: 1.125rem; color: var(--navy); }

        /* El carné para la billetera: del tamaño de una tarjeta (85.6 × 54 mm), adelante y atrás, para recortar y doblar. */
        .wallet { margin-top: 22px; break-inside: avoid; }
        .wallet-note { margin: 0 0 6px; font-size: .75rem; color: var(--muted); }
        .wallet-card { display: flex; width: calc(171.2mm + 2px); border: 1px dashed #64748b; }
        .wallet-side { position: relative; width: 85.6mm; height: 54mm; overflow: hidden; padding: 4mm 4.5mm; display: flex; flex-direction: column; }
        .wallet-side + .wallet-side { border-left: 1px dotted #94a3b8; }

        .wallet-front { color: #fff; background: radial-gradient(120% 140% at 100% 0%, #1c4a86 0%, var(--navy) 45%, var(--night) 100%); }
        .wallet-front .mark { position: absolute; right: -6mm; bottom: -7mm; width: 36mm; height: 46mm; color: var(--sky); opacity: .16; }
        .wallet-front .mark svg { width: 100%; height: 100%; stroke-width: 1.1; }
        .wallet-brand { display: flex; align-items: center; gap: 2.2mm; min-height: 8mm; }
        .wallet-brand img { max-height: 8mm; max-width: 26mm; padding: .8mm 1.4mm; border-radius: 1.6mm; background: #fff; object-fit: contain; }
        .wallet-brand .tooth { display: grid; place-items: center; width: 7.5mm; height: 7.5mm; border-radius: 2mm; background: rgb(143 199 255 / .16); color: var(--sky); }
        .wallet-brand .tooth svg { width: 4.8mm; height: 4.8mm; }
        .wallet-brand span { font: 700 8.5pt/1.15 "Poppins", system-ui, sans-serif; letter-spacing: -.01em; }
        .wallet-title { margin-top: auto; font: 700 13pt/1.1 "Poppins", system-ui, sans-serif; letter-spacing: -.015em; }
        .wallet-name { margin-top: 1.4mm; font-size: 9pt; font-weight: 600; line-height: 1.2; color: #e6eefa; }
        .wallet-doc { font-size: 7pt; color: #b8cbe6; font-variant-numeric: tabular-nums; }
        .wallet-hint { margin-top: 2.6mm; padding-top: 1.8mm; border-top: 1px solid rgb(143 199 255 / .3); font-size: 6.5pt; line-height: 1.3; color: var(--sky); }

        .wallet-back { background: #fff; color: var(--ink); }
        .wallet-back h2 { margin: 0 0 1.6mm; font: 700 8.5pt/1.2 "Poppins", system-ui, sans-serif; color: var(--navy); }
        .wallet-rows { display: grid; gap: 1.4mm; }
        .wallet-row { display: grid; grid-template-columns: 6.5mm 1fr; gap: 2mm; align-items: center; }
        .wallet-row .num { display: grid; place-items: center; width: 6.5mm; height: 6.5mm; border-radius: 9999px; background: var(--navy); color: #fff; font: 700 7pt/1 "Poppins", system-ui, sans-serif; }
        .wallet-row .num.is-zone { border-radius: 1.4mm; font-size: 5.5pt; }
        .wallet-row b { display: block; font-size: 7.5pt; line-height: 1.2; }
        .wallet-row small { display: block; font-size: 6.2pt; line-height: 1.25; color: var(--muted); font-variant-numeric: tabular-nums; }
        .wallet-more { margin-top: 1.4mm; font-size: 6.5pt; color: var(--muted); }
        .wallet-foot { margin-top: auto; padding-top: 1.6mm; border-top: 1px solid var(--line); font-size: 6.2pt; line-height: 1.3; color: var(--muted); }
        .wallet-foot b { color: var(--navy); }

        @media screen and (max-width: 640px) {
            .wallet-card { flex-direction: column; width: calc(85.6mm + 2px); }
            .wallet-side + .wallet-side { border-left: 0; border-top: 1px dotted #94a3b8; }
        }
        @media print {
            .screen-only { display: none; }
        }
    </style>

    @if ($incomplete !== [])
        <div class="to-complete screen-only" role="status">
            <strong>Antes de entregarlo, complétalo</strong>
            <ul>
                @foreach ($incomplete as $surgery)
                    <li>Cirugía del {{ $surgery['when'] }}: falta anotar {{ $surgery['missing'] }}. <a href="{{ $surgery['url'] }}" target="_blank">Abrir la atención</a></li>
                @endforeach
            </ul>
            <p>Se anotan en la atención, en «Nota de evolución». Si ya está terminada, toca «Reabrir para corregir».</p>
        </div>
    @endif

    <p class="lead">Guarde este carné y muéstreselo a cualquier dentista que lo atienda: con la marca, la medida y la serie de cada implante sabrá cómo trabajar sobre él.</p>

    <table class="implants">
        <thead>
            <tr>
                <th>Pieza</th>
                <th>Implante</th>
                <th>Medida</th>
                <th>Lote y serie</th>
                <th>Colocado</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($implants as $implant)
                <tr>
                    <td>
                        <span class="tooth">{{ $implant['tooth'] ?? '—' }}</span>
                        @if ($implant['toothName'])
                            <span class="sub">{{ $implant['toothName'] }}</span>
                        @endif
                    </td>
                    <td>
                        <strong>{{ $implant['brand'] ?? '—' }}</strong>
                        @if ($implant['torque'])
                            <span class="sub nowrap">Torque {{ $implant['torque'] }}</span>
                        @endif
                    </td>
                    <td class="nowrap">{{ $implant['size'] ?? '—' }}</td>
                    <td>
                        @if ($implant['lot'])
                            <span class="trace">Lote {{ $implant['lot'] }}</span>
                        @endif
                        @foreach ($implant['serials'] as $serial)
                            <span class="trace">Serie {{ $serial }}</span>
                        @endforeach
                        @if (! $implant['lot'] && $implant['serials'] === [])
                            —
                        @endif
                    </td>
                    <td>
                        {{ $implant['date']->format('d/m/Y') }}
                        @if ($implant['doctor'])
                            <span class="sub">{{ $implant['doctor']->name }}</span>
                        @endif
                    </td>
                </tr>
            @endforeach
        </tbody>
    </table>

    {{-- El carné para la billetera: se recorta por la línea de rayas y se dobla por la de puntos. --}}
    <section class="wallet" aria-label="Carné para recortar">
        <p class="wallet-note">Recorte por la línea de rayas y doble por la de puntos: queda del tamaño de una tarjeta.</p>
        <div class="wallet-card">
            <div class="wallet-side wallet-front">
                <div class="mark">{{ \App\Support\TreatmentIcon::svg('implant') }}</div>
                <div class="wallet-brand">
                    @if ($clinic['logo'])
                        <img src="{{ $clinic['logo'] }}" alt="">
                    @else
                        <span class="tooth">{{ \App\Support\TreatmentIcon::svg('tooth') }}</span>
                    @endif
                    <span>{{ $clinic['name'] }}</span>
                </div>
                <div class="wallet-title">Carné de implantes</div>
                <div class="wallet-name">{{ $patient->full_name }}</div>
                @if ($document)
                    <div class="wallet-doc">{{ $document }}</div>
                @endif
                <div class="wallet-hint">Si lo atiende otro dentista, muéstrele este carné.</div>
            </div>
            <div class="wallet-side wallet-back">
                <h2>{{ count($implants) === 1 ? 'Su implante' : 'Sus implantes' }}</h2>
                <div class="wallet-rows">
                    @foreach ($onCard as $implant)
                        <div class="wallet-row">
                            <span @class(['num', 'is-zone' => mb_strlen((string) $implant['tooth']) > 2])>{{ $implant['tooth'] ?? '·' }}</span>
                            <span>
                                <b>{{ collect([$implant['brand'], $implant['size']])->filter()->implode(' · ') ?: 'Implante' }}</b>
                                <small>{{ collect([$implant['lot'] ? 'Lote '.$implant['lot'] : null, $implant['serials'] !== [] ? 'Serie '.implode(', ', $implant['serials']) : null, $roomy ? null : $implant['date']->format('d/m/Y')])->filter()->implode(' · ') }}</small>
                                @if ($roomy)
                                    <small>{{ collect([$implant['date']->format('d/m/Y'), $implant['toothName']])->filter()->implode(' · ') }}</small>
                                @endif
                            </span>
                        </div>
                    @endforeach
                </div>
                @if ($more > 0)
                    <div class="wallet-more">y {{ $more }} más: están en la hoja de su carné.</div>
                @endif
                <div class="wallet-foot">
                    @if ($surgeons->count() === 1)
                        {{ count($implants) === 1 ? 'Colocado' : 'Colocados' }} por {{ $surgeons->first()->name }}{{ $surgeons->first()->cop_number ? ' · C.O.P. '.$surgeons->first()->cop_number : '' }}<br>
                    @endif
                    <b>{{ $clinic['name'] }}</b>@if ($clinic['contact']) · {{ $clinic['contact'] }}@endif
                </div>
            </div>
        </div>
    </section>

    <x-slot:footer>
        <div class="signatures">
            <div class="signature">
                @if ($doctor)
                    {{ $doctor->name }}<br>
                    <span class="muted">{{ $doctor->cop_number ? 'C.O.P. '.$doctor->cop_number : 'Firma y sello' }}</span>
                @else
                    Firma y sello del doctor
                @endif
            </div>
        </div>
    </x-slot:footer>
</x-print-layout>
