<?php

namespace App\Livewire;

use App\Filament\Support\HelpGuide;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Livewire\Component;

/**
 * La ayuda que abre el «?» de arriba, en todas las pantallas: el video del puesto de cada uno con sus partes, las
 * preguntas rápidas y la primera semana (HelpGuide). Va al final de la página, fuera de la barra de arriba.
 *
 * La ventana abre al instante, pero lo de adentro se arma recién la primera vez que alguien la abre: así no viaja en
 * cada pantalla. El video, además, se carga solo cuando se toca.
 */
class PanelHelp extends Component
{
    /** Lo avisa Ajustes al guardar: si cambió el enlace de un video, se vuelve a armar sin recargar la pantalla. */
    public const CHANGED = 'help-changed';

    public bool $isLoaded = false;

    /** @var array<string, string> */
    protected $listeners = [self::CHANGED => '$refresh'];

    public function load(): void
    {
        $this->isLoaded = true;
    }

    public function render(): View
    {
        /** @var User $user */
        $user = auth()->user();

        return view('livewire.panel-help', [
            'audience' => HelpGuide::audience($user),
            'help' => $this->isLoaded ? HelpGuide::for($user) : null,
        ]);
    }
}
