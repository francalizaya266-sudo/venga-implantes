<?php

namespace App\Filament\Actions;

use App\Enums\ExpenseCategory;
use App\Enums\PaymentMethod;
use App\Models\Expense;
use App\Models\User;
use App\Support\Spreadsheet;
use Carbon\CarbonInterface;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Contracts\HasTable;
use Illuminate\Database\Eloquent\Collection;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * "Descargar Excel" en Gastos: los gastos tal como se ven (las fechas, lo buscado, el tipo y el orden), uno por fila,
 * para el contador o para sumar por tipo de gasto. Los anulados salen marcados y no suman al total. Solo quien
 * administra, y queda en la auditoría quién la descargó.
 */
final class ExportExpensesAction
{
    /** Lo que queda en la auditoría del usuario que la descargó. */
    public const EVENT = 'expenses_exported';

    public static function make(): Action
    {
        return Action::make('exportExpenses')
            ->label('Descargar Excel')
            ->icon(Heroicon::OutlinedArrowDownTray)
            ->color('gray')
            ->authorize('export')
            ->action(function (HasTable $livewire): ?StreamedResponse {
                /** @var Collection<int, Expense> $expenses */
                $expenses = $livewire->getTableQueryForExport()->with('paidBy')->get();

                if ($expenses->isEmpty()) {
                    Notification::make()->warning()->title('No hay gastos en esta lista')->body('Cambia las fechas o los filtros y vuelve a descargarla.')->send();

                    return null;
                }

                /** @var User $user */
                $user = auth()->user();
                $user->auditEvent(self::EVENT);

                return (new Spreadsheet)->sheet('Gastos', ...self::sheet(array_values($expenses->all())))->download('gastos_'.now()->format('Y-m-d'));
            });
    }

    /**
     * Encabezado, tipo de cada columna, una fila por gasto y el total sin los anulados.
     *
     * @param  list<Expense>  $expenses
     * @return array{0: list<string>, 1: list<string>, 2: list<list<mixed>>, 3: list<mixed>}
     */
    public static function sheet(array $expenses): array
    {
        $columns = [
            ['Fecha', Spreadsheet::DATE],
            ['Hora', Spreadsheet::TEXT],
            ['Gasto', Spreadsheet::TEXT],
            ['Tipo de gasto', Spreadsheet::TEXT],
            ['Se pagó con', Spreadsheet::TEXT],
            ['Monto', Spreadsheet::MONEY],
            ['Anulado', Spreadsheet::TEXT],
            ['Anotó', Spreadsheet::TEXT],
        ];
        $total = array_sum(array_map(fn (Expense $expense) => $expense->voided_at ? 0.0 : (float) $expense->amount, $expenses));

        return [
            array_column($columns, 0),
            array_column($columns, 1),
            array_map(self::row(...), $expenses),
            ['Total (sin anulados)', null, null, null, null, round($total, 2)],
        ];
    }

    /** @return list<mixed> */
    private static function row(Expense $expense): array
    {
        /** @var CarbonInterface $spentAt */
        $spentAt = $expense->spent_at;
        /** @var ExpenseCategory $category */
        $category = $expense->category;
        /** @var PaymentMethod $method */
        $method = $expense->method;
        /** @var User|null $paidBy */
        $paidBy = $expense->paidBy;

        return [
            $spentAt,
            $spentAt->format('H:i'),
            $expense->description,
            $category->getLabel(),
            $method->getLabel(),
            (float) $expense->amount,
            $expense->voided_at ? 'Sí: '.$expense->void_reason : null,
            $paidBy?->name,
        ];
    }
}
