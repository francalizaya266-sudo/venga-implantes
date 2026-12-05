@use('App\Filament\Support\HelpGuide')
{{--
    La ayuda del «?» de arriba (App\Livewire\PanelHelp, datos de HelpGuide): una ventana al costado con el video del
    puesto y sus partes, las preguntas rápidas, la primera semana y los otros videos. El video se carga al tocarlo y
    se detiene al cerrar la ventana (public/js/help.js). Estilos: public/css/panel.css, «Ayuda».
--}}
<div x-data x-on:open-modal.window="if ($event.detail.id === @js(HelpGuide::MODAL_ID) && ! $wire.isLoaded) $wire.load()">
    <x-filament::modal
        :id="HelpGuide::MODAL_ID"
        slide-over
        width="xl"
        heading="Ayuda"
        :description="$audience"
        class="help-modal"
    >
        {{-- La primera vez que se abre, mientras llega lo de adentro: la forma de la ayuda, no una ventana vacía. --}}
        @if ($help === null)
            <div class="help" aria-busy="true">
                <div class="help-loading fi-loading-section"></div>
                <div class="help-loading fi-loading-section"></div>
            </div>
        @else
            @php
                $main = $help['videos'][$help['main']];
                $others = collect($help['videos'])->except($help['main'])->filter(fn (array $video) => $video['player'] !== null);
            @endphp
            <div
                class="help"
                x-data="panelHelp(@js(['main' => $help['main'], 'videos' => $help['videos']]))"
                x-on:modal-closed.window="if ($event.detail.id === @js(HelpGuide::MODAL_ID)) stop()"
            >
                <section class="help-video" aria-label="Video">
                    {{-- Tocado: el reproductor. Antes, una tarjeta con lo que dura: así no se llama a YouTube en cada pantalla. --}}
                    <div class="help-screen" x-ref="screen" x-show="playing" x-cloak>
                        <template x-if="playing && video.player?.kind === 'file'">
                            <video x-bind:src="src()" controls autoplay playsinline></video>
                        </template>
                        <template x-if="playing && video.player?.kind !== 'file'">
                            <iframe x-bind:src="src()" x-bind:title="video.title" allow="autoplay; encrypted-media; picture-in-picture; fullscreen" allowfullscreen referrerpolicy="strict-origin-when-cross-origin"></iframe>
                        </template>
                    </div>
                    <div class="help-now" x-show="playing" x-cloak>
                        <strong x-text="video.title"></strong>
                        <button type="button" class="help-link" x-on:click="stop()">Cerrar el video</button>
                    </div>

                    @if ($main['player'] || $others->isNotEmpty())
                        <button type="button" class="help-poster" x-show="! playing && video.player" x-on:click="play(current)">
                            <span class="help-poster-play" aria-hidden="true">
                                <x-filament::icon icon="heroicon-s-play" class="help-poster-icon" />
                            </span>
                            <span class="help-poster-text">
                                <strong x-text="video.title">{{ $main['title'] }}</strong>
                                <small x-text="video.player?.kind === 'link' ? video.length + ' · se abre en otra pestaña' : video.length + ' · ' + video.chapters.length + ' partes'">{{ $main['length'] }} · {{ count($main['chapters']) }} partes</small>
                            </span>
                        </button>
                    @endif

                    @unless ($main['player'])
                        <div class="help-empty" x-show="! playing && ! video.player">
                            <x-filament::icon icon="heroicon-o-film" class="help-empty-icon" />
                            <p>
                                <strong>Tu video todavía no está cargado.</strong>
                                @if ($help['settingsUrl'])
                                    <span>Pega el enlace de cada video en Ajustes, pestaña Ayuda.</span>
                                    <a href="{{ $help['settingsUrl'] }}" class="help-link">Cargar los videos</a>
                                @else
                                    <span>Mientras tanto, aquí abajo están las respuestas a lo que más se pregunta.</span>
                                @endif
                            </p>
                        </div>
                    @endunless

                    {{-- Las partes del video que se está viendo, para ir directo a la que hace falta. --}}
                    <details class="help-chapters" x-show="video.player && video.player.kind !== 'link'">
                        <summary>Partes del video</summary>
                        <p class="help-note" x-show="! video.player?.seekable">En Google Drive el video empieza desde el inicio: adelántalo hasta el minuto de la parte.</p>
                        <ol>
                            <template x-for="chapter in video.chapters" x-bind:key="current + chapter.at">
                                <li>
                                    <button type="button" x-on:click="play(current, chapter.at)" x-bind:disabled="! video.player?.seekable" x-bind:aria-current="isAt(chapter) ? 'true' : null">
                                        <span class="help-time" x-text="chapter.time"></span>
                                        <span x-text="chapter.title"></span>
                                    </button>
                                </li>
                            </template>
                        </ol>
                    </details>
                </section>

                <section class="help-section" aria-labelledby="help-answers">
                    <h3 id="help-answers" class="help-heading">Preguntas rápidas</h3>
                    @foreach ($help['groups'] as $group)
                        @if (count($help['groups']) > 1)
                            <h4 class="help-group">{{ $group['title'] }}</h4>
                        @endif
                        <div class="help-answers">
                            @foreach ($group['answers'] as $answer)
                                <details class="help-answer">
                                    <summary>{{ $answer['question'] }}</summary>
                                    <div class="help-answer-body">
                                        <p>{{ HelpGuide::emphasize($answer['answer']) }}</p>
                                        @if ($answer['cue'])
                                            <button type="button" class="help-cue" x-on:click="play(@js($answer['video']), {{ $answer['at'] }})">
                                                <x-filament::icon icon="heroicon-m-play-circle" class="help-cue-icon" />
                                                {{ $answer['cue'] }}
                                            </button>
                                        @endif
                                    </div>
                                </details>
                            @endforeach
                        </div>
                    @endforeach
                </section>

                <section class="help-section" aria-labelledby="help-week">
                    <h3 id="help-week" class="help-heading">Tu primera semana</h3>
                    <ol class="help-week">
                        @foreach ($help['firstWeek'] as $step)
                            <li>{{ HelpGuide::emphasize($step) }}</li>
                        @endforeach
                    </ol>
                </section>

                @if ($others->isNotEmpty())
                    <section class="help-section" aria-labelledby="help-others">
                        <h3 id="help-others" class="help-heading">Otros videos</h3>
                        <ul class="help-others">
                            @foreach ($others as $key => $video)
                                <li>
                                    <button type="button" x-on:click="play(@js($key))" x-bind:aria-current="playing && current === @js($key) ? 'true' : null">
                                        <x-filament::icon icon="heroicon-m-play-circle" class="help-others-icon" />
                                        <span>{{ $video['title'] }}</span>
                                        <small>{{ $video['length'] }}</small>
                                    </button>
                                </li>
                            @endforeach
                        </ul>
                    </section>
                @endif
            </div>
        @endif
    </x-filament::modal>
</div>
