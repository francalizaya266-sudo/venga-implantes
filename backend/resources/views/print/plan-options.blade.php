@use('App\Support\Money')
{{-- Las opciones de un presupuesto lado a lado (implante, puente o prótesis). Sin $clinical (recepción y administración) sale sin odontograma, pieza ni diagnóstico. --}}
<x-print-layout :title="$clinical ? 'Opciones de tratamiento y presupuesto' : 'Presupuesto con opciones'" :doctor="$doctor" :patient="$patient" :date="$plan->created_at" :auto-print="! $delivered">
    @if ($deliverUrl)
        <x-slot:actions>
            <form method="POST" action="{{ $deliverUrl }}">
                @csrf
                <button type="submit" class="secondary">Ya se lo entregué al paciente</button>
            </form>
        </x-slot:actions>
    @elseif ($delivered)
        <x-slot:actions>
            <span class="note">Listo: quedaron como presentadas al paciente.</span>
        </x-slot:actions>
    @endif
    <style>
        .intro { margin: 0 0 12px; }
        .found { margin: -4px 0 12px; font-size: .85rem; color: var(--muted); }
        .found strong { color: var(--ink); font-weight: 600; }
        .mouth { display: flex; gap: 14px; align-items: center; margin: 4px 0 14px; break-inside: avoid; }
        .mouth .odontogram { flex: 0 1 400px; border: 1px solid var(--line); border-radius: 6px; padding: 4px; }
        .mouth svg { display: block; width: 100%; height: auto; }
        .mouth .odv-box.is-empty { display: none; }
        .mouth p { margin: 0; font-size: .82rem; color: var(--muted); }
        /* Una columna por opción; la primera dice qué se compara en cada fila. */
        .options { table-layout: fixed; break-inside: avoid; }
        .options col.what { width: 23mm; }
        .options th, .options td { padding: 8px 10px; border-bottom: 1px solid var(--line); vertical-align: top; }
        .options th[scope="row"] { font-size: .75rem; color: var(--muted); text-transform: none; font-weight: 600; padding-left: 0; }
        .options td + td, .options th + th { border-left: 1px solid var(--line); }
        .options thead th { text-transform: none; color: var(--ink); border-top: 3px solid var(--brand); border-bottom: 0; padding-top: 10px; }
        .options thead td { border-bottom: 0; }
        .options .number { display: block; font-size: .75rem; font-weight: 700; color: var(--brand); letter-spacing: .02em; }
        .options .name { display: block; font-size: 1.05rem; font-weight: 800; line-height: 1.25; }
        .options .scene-cell { padding-top: 0; border-bottom: 0; }
        .options .scene { display: block; width: 100%; max-width: 46mm; height: 26mm; margin: 0 auto; }
        .options .price { font-size: 1.25rem; font-weight: 800; font-variant-numeric: tabular-nums; white-space: nowrap; }
        .options .fact { font-size: .95rem; font-weight: 600; }
        .options .none { color: var(--muted); font-weight: 400; }
        .options ul { margin: 0; padding: 0; list-style: none; }
        .options li { display: flex; justify-content: space-between; gap: 8px; padding: 2px 0; font-size: .85rem; }
        .options li .line-price { flex: none; font-variant-numeric: tabular-nums; }
        .options li small { display: block; color: var(--muted); font-size: .78rem; }
        .options .payment p { margin: 0 0 2px; font-size: .82rem; }
        .options .notes { white-space: pre-line; font-size: .82rem; }
        .options .choose td { border-bottom: 0; padding-top: 12px; font-size: .9rem; font-weight: 600; }
        .options .box { display: inline-block; width: 14px; height: 14px; border: 1.5px solid var(--ink); border-radius: 3px; vertical-align: -2px; margin-right: 6px; }
        .fine { margin-top: 14px; font-size: .8rem; color: var(--muted); }
        @media screen and (max-width: 640px) {
            .options { min-width: {{ 120 + 150 * count($options) }}px; }
        }
    </style>

    <p class="intro">
        Le presentamos {{ count($options) === 2 ? 'dos' : 'tres' }} opciones para su tratamiento, con su precio, el tiempo que toma cada una y lo que incluye.
        Usted elige una: esa es la que firma y con la que empezamos.
    </p>

    @if ($diagnoses !== [])
        <p class="found">
            <strong>Lo que encontramos:</strong>
            {{ collect($diagnoses)->map(fn ($why, $tooth) => 'pieza '.$tooth.', '.mb_strtolower(\Illuminate\Support\Arr::join($why, ', ', ' y ')))->implode('; ') }}.
        </p>
    @endif

    @if ($odontogram)
        <div class="mouth">
            <div class="odontogram">
                <x-odontogram-drawing :odontogram="$odontogram" :rows="$rows" :teeth="$teeth" :spans="$spans" />
            </div>
            <p>Su odontograma del {{ $odontogram->created_at->format('d/m/Y') }}.<br>En rojo, lo que hay que tratar; en azul, lo que ya está tratado o sano.</p>
        </div>
    @endif

    <table class="options">
        <colgroup>
            <col class="what">
            @foreach ($options as $option)
                <col>
            @endforeach
        </colgroup>
        <thead>
            <tr>
                <td></td>
                @foreach ($options as $option)
                    <th scope="col">
                        <span class="number">Opción {{ $option['number'] }}</span>
                        <span class="name">{{ $option['title'] }}</span>
                    </th>
                @endforeach
            </tr>
        </thead>
        <tbody>
            @if (collect($options)->contains(fn ($option) => $option['scene'] !== null))
                <tr>
                    <th scope="row"></th>
                    @foreach ($options as $option)
                        <td class="scene-cell">{{ $option['scene'] }}</td>
                    @endforeach
                </tr>
            @endif
            <tr>
                <th scope="row">Precio</th>
                @foreach ($options as $option)
                    <td class="price">{{ Money::format($option['total']) }}</td>
                @endforeach
            </tr>
            <tr>
                <th scope="row">Tiempo aproximado</th>
                @foreach ($options as $option)
                    <td class="fact">{!! filled($option['duration']) ? e($option['duration']) : '<span class="none">Se lo decimos en la consulta</span>' !!}</td>
                @endforeach
            </tr>
            <tr>
                <th scope="row">Sesiones</th>
                @foreach ($options as $option)
                    <td class="fact">{{ $option['sessions'] }} {{ $option['sessions'] === 1 ? 'sesión' : 'sesiones' }}</td>
                @endforeach
            </tr>
            <tr>
                <th scope="row">Incluye</th>
                @foreach ($options as $option)
                    <td>
                        <ul>
                            @foreach ($option['lines'] as $line)
                                <li>
                                    <span>
                                        {{ $line['label'] }}
                                        @if ($line['contents'] !== [])
                                            <small>{{ implode(' · ', $line['contents']) }}</small>
                                        @endif
                                    </span>
                                    <span class="line-price">{{ Money::format($line['price']) }}</span>
                                </li>
                            @endforeach
                        </ul>
                    </td>
                @endforeach
            </tr>
            @if (collect($options)->contains(fn ($option) => $option['payment'] !== []))
                <tr>
                    <th scope="row">Formas de pago</th>
                    @foreach ($options as $option)
                        <td class="payment">
                            @forelse ($option['payment'] as $text)
                                <p>{{ $text }}</p>
                            @empty
                                <p class="none">Por sesión, en un solo pago o en cuotas: se elige al firmar.</p>
                            @endforelse
                        </td>
                    @endforeach
                </tr>
            @endif
            @if (collect($options)->contains(fn ($option) => $option['notes'] !== null))
                <tr>
                    <th scope="row">Notas</th>
                    @foreach ($options as $option)
                        <td class="notes">{{ $option['notes'] }}</td>
                    @endforeach
                </tr>
            @endif
            {{-- En papel, el paciente marca la que elige y firma abajo. --}}
            <tr class="choose">
                <th scope="row"></th>
                @foreach ($options as $option)
                    <td><span class="box" aria-hidden="true"></span>Elijo la opción {{ $option['number'] }}</td>
                @endforeach
            </tr>
        </tbody>
    </table>

    <p class="fine">
        Presupuesto referencial{{ $validUntil ? ', válido hasta el '.$validUntil->translatedFormat('j \d\e F \d\e Y') : '' }}. Los tiempos son aproximados: dependen de cómo responda cada paciente.
        Si durante el tratamiento cambia el diagnóstico, se lo explicamos antes de continuar.
    </p>

    <x-slot:footer>
        <div class="signatures">
            <div class="signature">Paciente o apoderado<br><span class="muted">Elijo la opción ____ y la acepto</span></div>
            <div class="signature">{{ $doctor->name }}<br><span class="muted">{{ $doctor->cop_number ? 'C.O.P. '.$doctor->cop_number : 'Firma y sello' }}</span></div>
        </div>
    </x-slot:footer>
</x-print-layout>
