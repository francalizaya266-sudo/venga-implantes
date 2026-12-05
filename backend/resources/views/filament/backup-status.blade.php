{{-- Para el administrador, al pie del menú, en una línea: si la copia de cada día se hizo. El detalle (de cuándo es la
     última y cuándo se bajó una fuera del equipo) sale al pasar el mouse y está en Copias de seguridad. --}}
@if ($status)
    <a href="{{ $status['url'] }}" class="backup-status is-{{ $status['tone'] }}" title="{{ $status['text'] }} · {{ $status['detail'] }} · Ver las copias de seguridad">
        <x-filament::icon :icon="$status['tone'] === 'success' ? 'heroicon-m-shield-check' : 'heroicon-m-exclamation-triangle'" class="backup-status-icon" />
        <span>
            <strong>{{ str($status['text'])->before(':') }}</strong>
        </span>
    </a>
@endif
