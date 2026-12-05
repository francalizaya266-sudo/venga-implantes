@use('App\Support\Teeth')
{{--
    «Buscar en su historia» (App\Livewire\HistorySearchPanel, datos de App\Services\Clinical\HistorySearch): el campo
    arriba y, debajo, lo que tiene lo buscado. Antes de escribir, sus piezas con algo anotado para buscarlas de un
    toque. Cada resultado se abre en otra pestaña, así la atención que se está llenando no se pierde.
    Estilos: public/css/panel.css, «Buscar en su historia».
--}}
<div class="hs">
    <div class="hs-field">
        <x-filament::input.wrapper prefix-icon="heroicon-m-magnifying-glass">
            <x-filament::input
                type="search"
                wire:model.live.debounce.300ms="query"
                placeholder="Pieza, medicamento o tratamiento"
                aria-label="Buscar en su historia"
                autocomplete="off"
                autofocus
                x-on:keydown.enter.prevent
            />
        </x-filament::input.wrapper>
    </div>

    <div class="hs-body" wire:loading.class="is-loading" wire:target="query, searchTooth" aria-live="polite">
        @if (! $searched)
            <div class="hs-start">
                <p>Escribe una pieza, un medicamento, un diagnóstico o un tratamiento. Busca en sus antecedentes, su odontograma, sus atenciones, planes, radiografías, consentimientos y documentos.</p>

                @if ($teeth !== [])
                    <div class="hs-teeth" role="group" aria-labelledby="hs-teeth-label">
                        <p id="hs-teeth-label" class="hs-teeth-label">Sus piezas con algo anotado</p>
                        <div class="hs-teeth-list">
                            @foreach ($teeth as $tooth)
                                <button type="button" class="hs-tooth" wire:click="searchTooth({{ $tooth }})" title="{{ Teeth::name($tooth) }}">{{ $tooth }}</button>
                            @endforeach
                        </div>
                    </div>
                @endif

                <p class="hs-tip">No hacen falta las tildes: «extraccion» encuentra «Extracción». Con dos palabras trae lo que tiene las dos: «36 resina».</p>
            </div>
        @elseif ($total === 0)
            <div class="hs-none">
                <p><strong>No hay nada con «{{ trim($query) }}» en su historia.</strong></p>
                <p>Prueba con una sola palabra o solo con su comienzo: «endo» encuentra «Endodoncia».</p>
            </div>
        @else
            @php($count = $total === 1 ? '1 resultado' : $total.' resultados')
            <p class="hs-count">{{ $total > $limit ? "{$count}. Se muestran los {$limit} primeros: escribe algo más para afinar." : $count }}</p>

            <ol class="hs-results">
                @foreach ($results as $result)
                    <li wire:key="hs-{{ $loop->index }}-{{ md5($result['url']) }}">
                        <a href="{{ $result['url'] }}" target="_blank" rel="noopener" class="hs-hit">
                            <x-filament::icon :icon="$result['icon']" class="hs-hit-icon" />
                            <span class="hs-hit-main">
                                <span class="hs-hit-head">
                                    <span class="hs-hit-title">{!! $result['title'] !!}</span>
                                    @if ($result['date'])
                                        <span class="hs-hit-date">{{ $result['date'] }}</span>
                                    @endif
                                </span>
                                @if ($result['subtitle'])
                                    <span class="hs-hit-kind">{{ $result['subtitle'] }}</span>
                                @endif
                                @foreach ($result['matches'] as $match)
                                    <span class="hs-hit-part"><span class="hs-hit-label">{{ $match['label'] }}</span> {!! $match['html'] !!}</span>
                                @endforeach
                                <span class="fi-sr-only">(se abre en otra pestaña)</span>
                            </span>
                        </a>
                    </li>
                @endforeach
            </ol>
        @endif
    </div>
</div>
