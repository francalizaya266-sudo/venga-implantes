<?php

namespace App\Filament\Resources\Supplies\RelationManagers;

use App\Filament\Resources\StockMovements\StockMovementResource;
use App\Filament\Resources\Supplies\SupplyActions;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\On;

/** Cada entrada y salida del material, lo más nuevo primero. */
class MovementsRelationManager extends RelationManager
{
    protected static string $relationship = 'movements';

    protected static ?string $title = 'Movimientos';

    protected static ?string $modelLabel = 'movimiento';

    /** Tras una "Entrada" arriba, el movimiento nuevo aparece aquí sin recargar. */
    #[On(SupplyActions::STOCK_MOVED)]
    public function refreshMovements(): void
    {
        // Basta con recibir el aviso: Livewire vuelve a pintar la tabla con los movimientos de ahora.
    }

    public function table(Table $table): Table
    {
        return StockMovementResource::table($table)
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['supply', 'batch', 'patient', 'user']));
    }
}
