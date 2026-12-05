{{-- Las atenciones abiertas, la más antigua primero: las de otro día van marcadas porque no se pueden cobrar.
     Debajo, las terminadas con algo en blanco que todavía se pueden reabrir. --}}
<x-filament-widgets::widget>
    <x-filament::section :heading="$consultations === [] && $incomplete !== [] ? 'Atenciones por completar' : 'Atenciones sin terminar'" icon="heroicon-o-document-text" wire:poll.30s>
        <x-slot name="afterHeader">
            <span class="dash-count">{{ $consultations === [] && $incomplete !== [] ? count($incomplete) : $count }}</span>
        </x-slot>

        @foreach ($consultations as $consultation)
            <div class="dash-open">
                <div class="dash-row-text">
                    <a href="{{ $consultation['url'] }}" class="dash-name">{{ $consultation['name'] }}</a>
                    <small @class(['dash-late' => $consultation['late']])>{{ $consultation['detail'] }}</small>
                </div>
                <x-filament::link :href="$consultation['url']" size="sm">Continuar</x-filament::link>
            </div>
        @endforeach

        @if ($count > count($consultations))
            <x-filament::link :href="$url" size="sm" class="dash-group-more">Ver las {{ $count }}</x-filament::link>
        @endif

        @if ($incomplete !== [])
            <section class="dash-block" @if ($consultations !== []) aria-labelledby="open-consultations-incomplete" @endif>
                @if ($consultations !== [])
                    <h3 class="dash-block-title" id="open-consultations-incomplete">Terminadas a las que les falta algo</h3>
                @endif

                @foreach ($incomplete as $consultation)
                    <div class="dash-open">
                        <div class="dash-row-text">
                            <a href="{{ $consultation['url'] }}" class="dash-name">{{ $consultation['name'] }}</a>
                            <small>{{ $consultation['detail'] }}</small>
                        </div>
                        <x-filament::link :href="$consultation['url']" size="sm">Completar</x-filament::link>
                    </div>
                @endforeach
            </section>
        @endif

        @if ($consultations === [] && $incomplete === [])
            <p class="dash-hint">Todas tus atenciones están cerradas.</p>
        @endif
    </x-filament::section>
</x-filament-widgets::widget>
