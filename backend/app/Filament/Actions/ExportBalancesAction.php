<?php

namespace App\Filament\Actions;

use App\Enums\AppointmentStatus;
use App\Enums\DocumentType;
use App\Models\Account;
use App\Models\Charge;
use App\Models\Patient;
use App\Models\User;
use App\Services\Billing\BillingService;
use App\Support\Money;
use App\Support\Phone;
use App\Support\Spreadsheet;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Contracts\HasTable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * "Descargar Excel" en Saldos pendientes: quién debe, cuánto y desde cuándo, con su celular, su último pago y su
 * próxima cita, para organizar las llamadas de cobranza. La lista tal como se ve (lo buscado y el orden). Solo quien
 * administra, y queda en la auditoría quién la descargó.
 */
final class ExportBalancesAction
{
    /** Lo que queda en la auditoría del usuario que la descargó. */
    public const EVENT = 'balances_exported';

    public static function make(): Action
    {
        return Action::make('exportBalances')
            ->label('Descargar Excel')
            ->icon(Heroicon::OutlinedArrowDownTray)
            ->color('gray')
            ->authorize('export', Charge::class)
            ->action(function (HasTable $livewire): ?StreamedResponse {
                /** @var Collection<int, Patient> $patients */
                $patients = $livewire->getTableQueryForExport()
                    ->withMax(['payments as last_paid_at' => fn (Builder $payments) => $payments->whereNull('voided_at')], 'paid_at')
                    ->withMin(['appointments as next_appointment_at' => fn (Builder $appointments) => $appointments->where('starts_at', '>=', now())->whereIn('status', AppointmentStatus::changeable())], 'starts_at')
                    ->get();

                if ($patients->isEmpty()) {
                    Notification::make()->warning()->title('Nadie debe en esta lista')->body('Cambia la búsqueda y vuelve a descargarla.')->send();

                    return null;
                }

                /** @var User $user */
                $user = auth()->user();
                $user->auditEvent(self::EVENT);

                return (new Spreadsheet)->sheet('Saldos pendientes', ...self::sheet(array_values($patients->all())))->download('saldos-pendientes_'.now()->format('Y-m-d'));
            });
    }

    /**
     * Encabezado, tipo de cada columna, una fila por paciente y el total por cobrar.
     *
     * @param  list<Patient>  $patients  con balance_due, last_paid_at y next_appointment_at
     * @return array{0: list<string>, 1: list<string>, 2: list<list<mixed>>, 3: list<mixed>}
     */
    public static function sheet(array $patients): array
    {
        $columns = [
            ['Apellidos', Spreadsheet::TEXT],
            ['Nombres', Spreadsheet::TEXT],
            ['Celular', Spreadsheet::TEXT],
            ['Debe', Spreadsheet::MONEY],
            ['Debe desde', Spreadsheet::DATE],
            ['Último pago', Spreadsheet::DATE],
            ['Última visita', Spreadsheet::DATE],
            ['Próxima cita', Spreadsheet::DATE],
            ['Documento', Spreadsheet::TEXT],
            ['N.º de documento', Spreadsheet::TEXT],
            // Al final: así el detalle largo se lee entero, sobre las celdas vacías de la derecha.
            ['Qué debe', Spreadsheet::TEXT],
        ];
        $total = array_sum(array_map(fn (Patient $patient) => (float) $patient->getAttribute('balance_due'), $patients));

        return [
            array_column($columns, 0),
            array_column($columns, 1),
            array_map(self::row(...), $patients),
            ['Total', null, null, round($total, 2)],
        ];
    }

    /**
     * Lo que falta de cada cargo sale de los pagos aplicados a lo más antiguo, como en el cobro: "Debe desde" es el
     * cargo más antiguo que sigue sin pagarse entero.
     *
     * @return list<mixed>
     */
    private static function row(Patient $patient): array
    {
        $unpaid = app(BillingService::class)->unpaidCharges($patient);
        /** @var Account|null $account */
        $account = $patient->account;
        /** @var DocumentType|null $document */
        $document = $patient->document_type;
        /** @var CarbonInterface|null $lastVisit */
        $lastVisit = $patient->last_visit_at;
        $at = fn (string $attribute): ?CarbonImmutable => filled($patient->getAttribute($attribute)) ? CarbonImmutable::parse($patient->getAttribute($attribute)) : null;

        return [
            $patient->last_name,
            $patient->first_name,
            $account?->phone ? Phone::display($account->phone) : null,
            (float) $patient->getAttribute('balance_due'),
            $unpaid->first()['charge']->charged_at ?? null,
            $at('last_paid_at'),
            $lastVisit,
            $at('next_appointment_at'),
            $document?->getLabel(),
            $patient->document_number,
            $unpaid->map(fn (array $row) => $row['charge']->description.': '.Money::format($row['due']).' ('.$row['charge']->charged_at->format('d/m/Y').')')->implode('; '),
        ];
    }
}
