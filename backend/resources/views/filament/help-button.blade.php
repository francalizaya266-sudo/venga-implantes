{{-- El «?» de arriba, junto al buscador: abre la ayuda del puesto de cada uno (livewire/panel-help). --}}
<x-filament::icon-button
    color="gray"
    icon="heroicon-o-question-mark-circle"
    icon-size="lg"
    label="Ayuda"
    tooltip="Ayuda: tu video, respuestas rápidas y tu primera semana"
    x-data="{}"
    x-on:click="$dispatch('open-modal', { id: '{{ \App\Filament\Support\HelpGuide::MODAL_ID }}' })"
    aria-haspopup="dialog"
    class="help-trigger"
/>
