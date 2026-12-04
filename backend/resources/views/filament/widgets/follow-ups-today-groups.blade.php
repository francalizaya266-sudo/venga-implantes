{{-- Los grupos de un bloque de "Por hacer hoy". Sin personas, la línea lleva a su lista; con personas, se abre ahí
     mismo. Lo que la persona abrió o cerró se respeta aunque la tarjeta se actualice (wire:ignore.self). En los de
     seguimiento, cada persona se cierra con "Resultado", y debajo se dice cuántos ya contactados esperan su fecha. --}}
@foreach ($groups as $section)
    @if ($section['rows'] === [])
        <a href="{{ $section['url'] }}" class="dash-task" aria-labelledby="follow-up-{{ $section['key'] }}" wire:key="follow-up-{{ $section['key'] }}">
            <span>
                <strong id="follow-up-{{ $section['key'] }}">{{ $section['title'] }}</strong>
                <small>{{ $section['summary'] ?? $section['hint'] }}</small>
            </span>
            <span @class(['dash-count', 'is-warning' => $section['urgent']])>{{ $section['count'] }}</span>
        </a>
    @else
        <details class="dash-group" wire:key="follow-up-{{ $section['key'] }}" wire:ignore.self{{ $section['key'] === $openKey ? ' open' : '' }}>
            <summary class="dash-task">
                <span>
                    <strong id="follow-up-{{ $section['key'] }}">{{ $section['title'] }}</strong>
                    <small>{{ $section['summary'] ?? $section['hint'] }}</small>
                </span>
                <span @class(['dash-count', 'is-warning' => $section['urgent']])>{{ $section['count'] }}</span>
            </summary>

            <ul class="dash-rows">
                @foreach ($section['rows'] as $row)
                    <li>
                        <div class="dash-row-text">
                            <a href="{{ $row['url'] }}" class="dash-name">{{ $row['name'] }}</a>
                            <small>{{ $row['detail'] }}</small>
                            @if ($row['contacted'])
                                <small class="dash-done">
                                    <x-filament::icon icon="heroicon-m-check" class="dash-done-icon" />
                                    {{ $row['contacted'] }}
                                </small>
                            @endif
                            @if ($row['last'] ?? null)
                                <small class="dash-last">{{ $row['last'] }}</small>
                            @endif
                        </div>
                        <div class="dash-row-actions">
                            @if ($row['can_message'] && $section['template'])
                                {{ ($this->whatsappAction)(['template' => $section['template'], 'patient' => $row['patient_id']]) }}
                            @endif
                            @if ($row['new_appointment_url'])
                                <x-filament::link :href="$row['new_appointment_url']" icon="heroicon-m-calendar-days" size="sm" color="gray">Nueva cita</x-filament::link>
                            @endif
                            @if ($section['topic'])
                                {{ ($this->resultAction)(['topic' => $section['topic'], 'patient' => $row['patient_id']]) }}
                            @endif
                        </div>
                    </li>
                @endforeach
            </ul>

            @if (($section['resting'] ?? 0) > 0)
                <p class="dash-resting">{{ $section['resting'] === 1 ? '1 ya contactado vuelve' : $section['resting'].' ya contactados vuelven' }} a salir en la fecha acordada.</p>
            @endif

            @if ($section['url'])
                @php($listed = $section['listed'] ?? $section['count'])
                <x-filament::link :href="$section['url']" size="sm" class="dash-group-more">
                    {{ $listed > count($section['rows']) ? 'Ver los '.$listed : 'Ver lista' }}
                </x-filament::link>
            @endif
        </details>
    @endif
@endforeach
