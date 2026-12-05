<?php

namespace App\Filament\Concerns;

use Filament\Support\Enums\Alignment;

/**
 * Un formulario que ocupa la página entera: sus botones van en una barra fija abajo, a la derecha, con el principal
 * en la esquina. En Editar paciente, Mi perfil o Nueva campaña "Guardar" quedaba a más de mil píxeles del inicio y
 * a la izquierda, mientras que las ventanas ("Cancelar · Agendar cita") lo tenían a la derecha.
 */
trait KeepsSaveInView
{
    public function areFormActionsSticky(): bool
    {
        return true;
    }

    public function getFormActionsAlignment(): string|Alignment
    {
        return Alignment::End;
    }
}
