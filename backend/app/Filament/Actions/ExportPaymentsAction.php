<?php

namespace App\Filament\Actions;

use App\Enums\PaymentMethod;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\Payment;
use App\Models\Treatment;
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
 * "Descargar Excel" en Caja: los pagos tal como se ven (las fechas, lo buscado, los filtros y el orden), uno por fila,
 * para cuadrar con el banco o pasárselos al contador. Los anulados salen marcados y no suman al total. Solo quien
 * administra, y queda en la auditoría quién la descargó.
 */
final class ExportPaymentsAction
{
    /** Lo que queda en la auditoría del usuario que la descargó. */
    public const EVENT = 'payments_exported';

    public static function make(): Action
    {
        return Action::make('exportPayments')
            ->label('Descargar Excel')
            ->icon(Heroicon::OutlinedArrowDownTray)
            ->color('gray')
            ->authorize('export')
            ->action(function (HasTable $livewire): ?StreamedResponse {
                /** @var Collection<int, Payment> $payments */
                $payments = $livewire->getTableQueryForExport()->with(['patient', 'doctor', 'treatment', 'receivedBy'])->get();

                if ($payments->isEmpty()) {
                    Notification::make()->warning()->title('No hay pagos en esta lista')->body('Cambia las fechas o los filtros y vuelve a descargarla.')->send();

                    return null;
                }

                /** @var User $user */
                $user = auth()->user();
                $user->auditEvent(self::EVENT);

                return (new Spreadsheet)->sheet('Caja', ...self::sheet(array_values($payments->all())))->download('caja_'.now()->format('Y-m-d'));
            });
    }

    /**
     * Encabezado, tipo de cada columna, una fila por pago y el total sin los anulados.
     *
     * @param  list<Payment>  $payments
     * @return array{0: list<string>, 1: list<string>, 2: list<list<mixed>>, 3: list<mixed>}
     */
    public static function sheet(array $payments): array
    {
        $columns = [
            ['Fecha', Spreadsheet::DATE],
            ['Hora', Spreadsheet::TEXT],
            ['Paciente', Spreadsheet::TEXT],
            ['Concepto', Spreadsheet::TEXT],
            ['Doctor', Spreadsheet::TEXT],
            ['Medio de pago', Spreadsheet::TEXT],
            ['N.º de operación', Spreadsheet::TEXT],
            ['Monto', Spreadsheet::MONEY],
            ['Anulado', Spreadsheet::TEXT],
            ['Registró', Spreadsheet::TEXT],
            ['Nota', Spreadsheet::TEXT],
        ];
        $total = array_sum(array_map(fn (Payment $payment) => $payment->voided_at ? 0.0 : (float) $payment->amount, $payments));

        return [
            array_column($columns, 0),
            array_column($columns, 1),
            array_map(self::row(...), $payments),
            ['Total (sin anulados)', null, null, null, null, null, null, round($total, 2)],
        ];
    }

    /** @return list<mixed> */
    private static function row(Payment $payment): array
    {
        /** @var CarbonInterface $paidAt */
        $paidAt = $payment->paid_at;
        /** @var PaymentMethod $method */
        $method = $payment->method;
        /** @var Patient|null $patient */
        $patient = $payment->patient;
        /** @var Treatment|null $treatment */
        $treatment = $payment->treatment;
        /** @var Doctor|null $doctor */
        $doctor = $payment->doctor;
        /** @var User|null $receivedBy */
        $receivedBy = $payment->receivedBy;
        $refund = (float) $payment->amount < 0;

        return [
            $paidAt,
            $paidAt->format('H:i'),
            $patient?->full_name,
            $refund ? 'Devolución' : $treatment?->name,
            $doctor?->name,
            $method->getLabel(),
            $payment->reference,
            (float) $payment->amount,
            $payment->voided_at ? 'Sí: '.$payment->void_reason : null,
            $receivedBy?->name,
            $payment->notes,
        ];
    }
}
