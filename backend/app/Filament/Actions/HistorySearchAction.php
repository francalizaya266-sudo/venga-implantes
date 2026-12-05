<?php

namespace App\Filament\Actions;

use App\Livewire\HistorySearchPanel;
use App\Models\Patient;
use Closure;
use Filament\Actions\Action;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;

/**
 * «Buscar en su historia»: una ventana al costado para encontrar en segundos lo de una pieza, un medicamento o un
 * tratamiento en todo lo del paciente (HistorySearch), sin abrir atención por atención. Está en su historia clínica,
 * en su ficha y en la pantalla de atender. Lo de adentro es HistorySearchPanel.
 */
final class HistorySearchAction
{
    /**
     * @param  Closure(): Patient  $patient
     */
    public static function make(Closure $patient): Action
    {
        return Action::make('historySearch')
            ->label('Buscar')
            ->icon(Heroicon::OutlinedMagnifyingGlass)
            ->color('gray')
            ->visible(fn () => auth()->user()->can('viewClinical', $patient()))
            ->slideOver()
            ->modalWidth(Width::TwoExtraLarge)
            ->modalHeading('Buscar en su historia')
            ->modalDescription(fn () => data_get($patient(), 'full_name'))
            ->modalSubmitAction(false)
            ->modalCancelActionLabel('Cerrar')
            ->extraModalWindowAttributes(['class' => 'hs-modal'])
            ->modalContent(fn () => view('filament.clinical.history-search', [
                'component' => HistorySearchPanel::class,
                'patientId' => $patient()->getKey(),
            ]));
    }
}
