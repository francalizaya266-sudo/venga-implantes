<x-filament-panels::page>
    {{-- Las opciones de la sección en tarjetas, por grupos: cada una dice para qué sirve y, si le falta algo, cuánto. --}}
    <nav class="hub" aria-label="{{ $this->getTitle() }}">
        @foreach ($groups as $group => $cards)
            <section class="hub-group" @if (filled($group)) aria-labelledby="hub-group-{{ $loop->index }}" @endif>
                @if (filled($group))
                    <h2 id="hub-group-{{ $loop->index }}" class="hub-group-title">{{ $group }}</h2>
                @endif
                <ul class="hub-cards">
                    @foreach ($cards as $card)
                        <li>
                            <a href="{{ $card['url'] }}" class="hub-card">
                                <span class="hub-card-icon"><x-filament::icon :icon="$card['icon']" /></span>
                                <span class="hub-card-text">
                                    <strong>{{ $card['label'] }}</strong>
                                    @if (filled($card['about']))
                                        <span>{{ $card['about'] }}</span>
                                    @endif
                                </span>
                                @if (filled($card['pending']))
                                    <span class="hub-card-pending" @if (filled($card['pendingHint'])) title="{{ $card['pendingHint'] }}" @endif>{{ $card['pending'] }}</span>
                                @endif
                                <x-filament::icon icon="heroicon-m-chevron-right" class="hub-card-arrow" />
                            </a>
                        </li>
                    @endforeach
                </ul>
            </section>
        @endforeach
    </nav>
</x-filament-panels::page>
