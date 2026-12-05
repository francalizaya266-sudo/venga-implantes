<?php

namespace App\Filament\Resources\Supplies\Pages;

use App\Filament\Resources\Supplies\SupplyActions;
use App\Filament\Resources\Supplies\SupplyResource;
use App\Models\Supply;
use App\Support\Quantity;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Contracts\Support\Htmlable;
use Livewire\Attributes\On;

/** Un material: lo que hay, sus lotes con vencimiento y cada entrada o salida. */
class ViewSupply extends ViewRecord
{
    protected static string $resource = SupplyResource::class;

    public function getSubheading(): string|Htmlable|null
    {
        /** @var Supply $supply */
        $supply = $this->getRecord();

        return $supply->category->getLabel().' · se cuenta en '.Quantity::unit($supply->unit, 2).($supply->tracks_serial ? ' · cada unidad con su número de serie' : '');
    }

    /** "Inventario › Guantes de nitrilo": se llama como en el menú, sin el "Ver" del final. */
    public function getBreadcrumbs(): array
    {
        /** @var Supply $supply */
        $supply = $this->getRecord();

        return [
            SupplyResource::getUrl('index') => 'Inventario',
            $supply->name,
        ];
    }

    /** Al dar de baja un lote abajo, "Hay", "Vence primero" y lo vencido de arriba se ponen al día sin recargar. */
    #[On(SupplyActions::STOCK_MOVED)]
    public function refreshStock(): void
    {
        // Basta con recibir el aviso: Livewire vuelve a pintar la ficha con lo que hay ahora.
    }

    protected function getHeaderActions(): array
    {
        return [
            SupplyActions::receive(fn () => $this->getRecord()),
            EditAction::make()->color('gray'),
        ];
    }
}
