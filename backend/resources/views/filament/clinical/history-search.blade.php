{{-- La ventana «Buscar en su historia» (App\Filament\Actions\HistorySearchAction): lo de adentro va aparte, en App\Livewire\HistorySearchPanel. --}}
@livewire($component, ['patientId' => $patientId], key('history-search-'.$patientId))
