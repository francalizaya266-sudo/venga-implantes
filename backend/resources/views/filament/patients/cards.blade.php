{{--
    La ficha en tarjetas (PatientCards): cómo va su plan, su saldo, su próxima cita y su última atención. Lo
    importante en una línea grande; debajo, en qué está y, en ámbar, lo que hay que resolver, con su botón.
--}}
@if ($cards !== [])
    <ul class="pt-cards" aria-label="La ficha de un vistazo">
        @foreach ($cards as $card)
            <li class="pt-card is-{{ $card['tone'] }}" data-card="{{ $card['key'] }}">
                <p class="pt-card-title">
                    <x-filament::icon :icon="$card['icon']" class="pt-card-icon" />
                    {{ $card['title'] }}
                </p>
                <p class="pt-card-value">{{ $card['value'] }}</p>
                @if ($card['bar'])
                    <x-plan-bar :segments="$card['bar']" class="pt-card-bar" />
                @endif
                @if ($card['detail'])
                    <p class="pt-card-detail">{{ $card['detail'] }}</p>
                @endif
                @if ($card['note'])
                    <p class="pt-card-note">
                        <x-filament::icon icon="heroicon-m-exclamation-circle" class="pt-card-note-icon" />
                        {{ $card['note'] }}
                    </p>
                @endif
                @if ($card['link'])
                    <div class="pt-card-foot">
                        @if ($card['link']['action'])
                            <x-filament::button size="sm" :color="$card['link']['primary'] ? 'primary' : 'gray'" wire:click="mountAction('{{ $card['link']['action'] }}')">{{ $card['link']['label'] }}</x-filament::button>
                        @else
                            <x-filament::button size="sm" :color="$card['link']['primary'] ? 'primary' : 'gray'" tag="a" :href="$card['link']['url']">{{ $card['link']['label'] }}</x-filament::button>
                        @endif
                    </div>
                @endif
            </li>
        @endforeach
    </ul>
@endif
