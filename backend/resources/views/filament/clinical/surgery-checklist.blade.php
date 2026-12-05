{{--
    La lista de la cirugía del implante, en Atender: un renglón por punto, con su marca redonda a la izquierda. El
    consentimiento y el implante los sabe el sistema (con el botón para firmarlo o el enlace para anotarlo); la
    tomografía se marca tocando el renglón entero y la medicación previa con sus dos botones. Cada toque se guarda en el
    momento (markSurgeryCheck). Si en la historia está el enlace de la tomografía, se abre desde su renglón; si no, ahí
    mismo se agrega.
--}}
@php
    $ready = collect($checks)->where('done', true)->count();
@endphp
<div class="surgery-checks">
    <ul class="sc-list" role="list">
        @foreach ($checks as $check)
            @php
                $choices = $marks[$check['key']] ?? [];
                // Lo que tiene una sola respuesta se marca y se desmarca tocando el renglón.
                $toggle = $check['manual'] && count($choices) === 1;
                $tag = $toggle ? 'button' : 'div';
            @endphp
            <li @class(['sc-row', 'is-done' => $check['done'], 'is-missing' => ! $check['done'] && ! $check['manual']]) wire:key="surgery-check-{{ $check['key'] }}">
                <{{ $tag }}
                    class="sc-main"
                    @if ($toggle)
                        type="button"
                        role="checkbox"
                        aria-checked="{{ $check['done'] ? 'true' : 'false' }}"
                        wire:click="markSurgeryCheck('{{ $check['key'] }}', '{{ $choices[0] }}')"
                    @endif
                >
                    <span class="sc-mark" aria-hidden="true">
                        @if ($check['done'])
                            <x-filament::icon icon="heroicon-m-check" class="sc-icon" />
                        @endif
                    </span>
                    <span class="sc-text">
                        <span class="sc-label">{{ $check['label'] }}</span>
                        @if ($check['detail'])
                            <span class="sc-detail">{{ $check['detail'] }}</span>
                        @endif
                    </span>
                </{{ $tag }}>

                @if ($check['key'] === 'premedication')
                    <div class="sc-actions">
                        <div class="sc-choices" role="group" aria-label="{{ $check['label'] }}">
                            @foreach (['taken' => 'La tomó', 'none' => 'No lleva'] as $value => $label)
                                <button
                                    type="button"
                                    class="sc-choice"
                                    aria-pressed="{{ $check['value'] === $value ? 'true' : 'false' }}"
                                    wire:click="markSurgeryCheck('premedication', '{{ $value }}')"
                                >{{ $label }}</button>
                            @endforeach
                        </div>
                    </div>
                @elseif ($check['key'] === 'consent' && ! $check['done'] && ! $check['manual'])
                    <div class="sc-actions">
                        <x-filament::button size="sm" color="warning" wire:click="mountAction('signConsent')">Firmar ahora</x-filament::button>
                    </div>
                @elseif ($check['key'] === 'tomography')
                    <div class="sc-actions">
                        @if ($tomography)
                            <a class="sc-link is-plain" href="{{ $tomography->url() }}" target="_blank" rel="noopener noreferrer">Abrir la tomografía{{ $tomography->taken_at ? ' del '.$tomography->taken_at->format('d/m/Y') : '' }}</a>
                        @else
                            <button type="button" class="sc-link is-plain" wire:click="mountAction('tomographyLink')">Agregar su enlace</button>
                        @endif
                    </div>
                @elseif ($check['key'] === 'implant' && ! $check['done'])
                    <div class="sc-actions">
                        <a class="sc-link" href="#evolucion">Anotarlo en la evolución</a>
                    </div>
                @endif
            </li>
        @endforeach
    </ul>
    <p @class(['sc-status', 'is-ready' => $ready === count($checks)]) aria-live="polite">
        {{ $ready === count($checks) ? 'Todo listo para empezar.' : 'Van '.$ready.' de '.count($checks).'.' }}
    </p>
</div>
