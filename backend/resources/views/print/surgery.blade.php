{{--
    Informe de la cirugía de implante, en una hoja: el implante que se colocó (los mismos datos que su carné), lo que se
    revisó antes de empezar (la lista de la cirugía), lo que se hizo, lo que se lleva a casa y lo que sigue.
--}}
@php
    $tooth = $implant['tooth'] ? $implant['tooth'].($implant['toothName'] ? ' · '.$implant['toothName'] : '') : null;
@endphp
<x-print-layout title="Informe de la cirugía de implante" :doctor="$doctor" :patient="$patient" :date="$date" :details="['Pieza' => $tooth, 'Hora' => $date->format('H:i')]" :auto-print="false">
    <x-slot:actions>
        <button type="button" class="secondary" onclick="window.open(@js($cardUrl), '_blank')">Carné de implantes</button>
    </x-slot:actions>
    <style>
        @font-face { font-family: "Poppins"; font-weight: 700; font-display: swap; src: url("{{ asset('fonts/poppins-latin-700.woff2') }}") format("woff2"); }
        :root { --navy: #123361; }

        /* Lo que falta anotar del implante: solo en la pantalla, para completarlo antes de entregarlo. */
        .to-complete { margin: 0 0 14px; padding: 10px 12px; border-radius: 8px; background: #fffbeb; box-shadow: inset 0 0 0 1px #fcd34d; color: #78350f; font-size: .875rem; }
        .to-complete strong { display: block; margin-bottom: 2px; }
        .to-complete a { color: #92400e; font-weight: 700; }
        .to-complete p { margin: 2px 0 0; }

        .block { margin-top: 14px; break-inside: avoid; }
        .block:first-of-type { margin-top: 0; }
        .block h2 { margin: 0 0 6px; padding-bottom: 3px; border-bottom: 1px solid var(--line); font: 700 .95rem/1.3 "Poppins", system-ui, sans-serif; color: var(--navy); }

        .implant td { padding-block: 7px; }
        .implant strong { font-size: 1rem; }
        .implant .tooth { font: 700 1.125rem/1.2 "Poppins", system-ui, sans-serif; color: var(--navy); }
        .implant .sub { display: block; font-size: .75rem; color: var(--muted); }
        .implant .trace { display: block; white-space: nowrap; font-variant-numeric: tabular-nums; }
        .implant .code { white-space: nowrap; }

        /* La lista de la cirugía: la marca redonda llena si se cumplió; vacía si no. */
        .checks { display: grid; grid-template-columns: 1fr 1fr; gap: 6px 18px; margin: 0; padding: 0; list-style: none; }
        .checks li { display: flex; gap: 8px; align-items: flex-start; }
        .checks .mark { flex: none; display: grid; place-items: center; width: 18px; height: 18px; margin-top: 1px; border-radius: 9999px; border: 1.5px solid #94a3b8; font-size: 11px; font-weight: 700; line-height: 1; color: #fff; }
        .checks .is-done .mark { border-color: var(--navy); background: var(--navy); }
        .checks b { display: block; }
        .checks span.detail { display: block; font-size: .8125rem; color: var(--muted); }
        .checks .is-pending span.detail { color: #92400e; }

        .facts { display: grid; grid-template-columns: 8.5rem 1fr; gap: 5px 14px; margin: 8px 0 0; }
        .facts dt { color: var(--muted); font-size: .8125rem; padding-top: 1px; }
        .facts dd { margin: 0; }
        .facts .text { white-space: pre-line; }
        .facts ul { margin: 0; padding-left: 16px; }

        /* En el celular: la lista en una columna, y «Lote» y «Serie» bajan su código a otra línea para que la tabla quepa. */
        @media screen and (max-width: 640px) {
            .checks { grid-template-columns: 1fr; }
            .facts { gap: 4px 12px; }
            .implant .trace { white-space: normal; }
        }
        @media print {
            .screen-only { display: none; }
        }
    </style>

    @if ($missing)
        <div class="to-complete screen-only" role="status">
            <strong>Antes de entregarlo, complétalo</strong>
            <p>Falta anotar {{ $missing }} del implante. <a href="{{ $consultationUrl }}" target="_blank">Abrir la atención</a></p>
            <p>Se anotan en la atención, en «Nota de evolución». Si ya está terminada, toca «Reabrir para corregir».</p>
        </div>
    @endif

    <section class="block">
        <h2>Implante colocado</h2>
        <table class="implant">
            <thead>
                <tr>
                    <th>Pieza</th>
                    <th>Implante</th>
                    <th>Medida</th>
                    <th>Torque</th>
                    <th>Lote y serie</th>
                </tr>
            </thead>
            <tbody>
                <tr>
                    <td><span class="tooth">{{ $implant['tooth'] ?? '—' }}</span></td>
                    <td><strong>{{ $implant['brand'] ?? '—' }}</strong></td>
                    <td class="nowrap">{{ $implant['size'] ?? '—' }}</td>
                    <td class="nowrap">{{ $implant['torque'] ?? '—' }}</td>
                    <td>
                        @if ($implant['lot'])
                            <span class="trace">Lote <span class="code">{{ $implant['lot'] }}</span></span>
                        @endif
                        @foreach ($implant['serials'] as $serial)
                            <span class="trace">Serie <span class="code">{{ $serial }}</span></span>
                        @endforeach
                        @if (! $implant['lot'] && $implant['serials'] === [])
                            —
                        @endif
                    </td>
                </tr>
            </tbody>
        </table>
    </section>

    <section class="block">
        <h2>Antes de empezar</h2>
        <ul class="checks">
            @foreach ($checks as $check)
                <li class="{{ $check['done'] ? 'is-done' : 'is-pending' }}">
                    <span class="mark" aria-hidden="true">{{ $check['done'] ? '✓' : '' }}</span>
                    <span>
                        <b>{{ $check['label'] }}</b>
                        <span class="detail">{{ $check['detail'] ?? ($check['done'] ? 'Sí.' : 'No se marcó.') }}</span>
                    </span>
                </li>
            @endforeach
        </ul>
        <dl class="facts">
            <dt>Signos vitales</dt>
            <dd>{{ $consultation->vitalsSummary() ?? 'No se anotaron.' }}</dd>
            <dt>Antecedentes</dt>
            <dd>{{ $background }}</dd>
        </dl>
    </section>

    <section class="block">
        <h2>La cirugía</h2>
        <dl class="facts">
            @if ($diagnoses !== [])
                <dt>Diagnóstico</dt>
                <dd>{{ implode('; ', $diagnoses) }}</dd>
            @endif
            <dt>Lo que se hizo</dt>
            <dd class="text">{{ filled($consultation->procedures) ? trim($consultation->procedures) : 'No se anotó.' }}</dd>
        </dl>
    </section>

    <section class="block">
        <h2>Para la casa</h2>
        <dl class="facts">
            <dt>Indicaciones</dt>
            <dd class="text">{{ filled($consultation->indications) ? trim($consultation->indications) : 'No se anotaron.' }}</dd>
            <dt>Receta</dt>
            <dd>
                @if ($medications === [])
                    Sin receta.
                @else
                    <ul>
                        @foreach ($medications as $medication)
                            <li><b>{{ $medication['medication'] }}</b>@if ($medication['instructions']): {{ $medication['instructions'] }}@endif</li>
                        @endforeach
                    </ul>
                @endif
            </dd>
        </dl>
    </section>

    @if (filled($consultation->next_steps) || $nextVisit)
        <section class="block">
            <h2>Lo que sigue</h2>
            <dl class="facts">
                @if (filled($consultation->next_steps))
                    <dt>Próximos pasos</dt>
                    <dd class="text">{{ trim($consultation->next_steps) }}</dd>
                @endif
                @if ($nextVisit)
                    <dt>Próxima cita</dt>
                    <dd>{{ ucfirst($nextVisit->starts_at->translatedFormat('l d/m/Y')) }} a las {{ $nextVisit->starts_at->format('H:i') }}{{ $nextVisit->treatment ? ' · '.$nextVisit->treatment->name : '' }}</dd>
                @endif
            </dl>
        </section>
    @endif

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
