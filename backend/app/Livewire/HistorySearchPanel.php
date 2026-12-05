<?php

namespace App\Livewire;

use App\Models\Patient;
use App\Models\User;
use App\Services\Clinical\HistorySearch;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * La ventana «Buscar en su historia» (HistorySearchAction): se escribe y aparece lo que lo tiene, sin tocar la
 * pantalla de atrás. Va aparte para que cada letra no vuelva a armar la atención o la historia que está debajo.
 *
 * Solo la abre quien puede ver la historia del paciente, y se vuelve a revisar en cada búsqueda.
 */
class HistorySearchPanel extends Component
{
    #[Locked]
    public int $patientId;

    public string $query = '';

    public function mount(int $patientId): void
    {
        $this->patientId = $patientId;
        $this->patient();
    }

    /** Una pieza de las sugeridas: se busca de un toque. */
    public function searchTooth(int $tooth): void
    {
        $this->query = (string) $tooth;
    }

    public function render(): View
    {
        $patient = $this->patient();
        $search = app(HistorySearch::class);
        $searched = HistorySearch::words($this->query) !== [];

        return view('livewire.history-search-panel', [
            ...$search->search($patient, $this->query),
            'searched' => $searched,
            'teeth' => $searched ? [] : $search->teeth($patient),
            'limit' => HistorySearch::LIMIT,
        ]);
    }

    private function patient(): Patient
    {
        $patient = Patient::query()->findOrFail($this->patientId);
        /** @var User $user */
        $user = auth()->user();

        abort_unless($user->can('viewClinical', $patient), 403);

        return $patient;
    }
}
