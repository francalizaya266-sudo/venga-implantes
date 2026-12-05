<?php

namespace App\Filament\Actions;

use App\Enums\AppointmentOrigin;
use App\Enums\DocumentType;
use App\Enums\PatientRelationship;
use App\Enums\Sex;
use App\Models\Account;
use App\Models\Charge;
use App\Models\Patient;
use App\Models\User;
use App\Support\Phone;
use App\Support\Spreadsheet;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Contracts\HasTable;
use Illuminate\Database\Eloquent\Collection;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * "Descargar Excel" en Pacientes: la lista tal como se ve (la pestaña, lo buscado, los filtros y el orden), con todos
 * sus datos de contacto y de visitas en columnas, para trabajarla en Excel. Solo quien administra: son los datos
 * personales de todos juntos (Ley 29733), y queda en la auditoría quién la descargó. No lleva nada de la historia
 * clínica.
 */
final class ExportPatientsAction
{
    /** Lo que queda en la auditoría del usuario que la descargó. */
    public const EVENT = 'patients_exported';

    public static function make(): Action
    {
        return Action::make('exportPatients')
            ->label('Descargar Excel')
            ->icon(Heroicon::OutlinedArrowDownTray)
            ->color('gray')
            ->authorize('export')
            ->action(function (HasTable $livewire): ?StreamedResponse {
                /** @var Collection<int, Patient> $patients */
                $patients = $livewire->getTableQueryForExport()->with('account')->get();

                if ($patients->isEmpty()) {
                    Notification::make()->warning()->title('No hay pacientes en esta lista')->body('Cambia la búsqueda o los filtros y vuelve a descargarla.')->send();

                    return null;
                }

                return self::download(array_values($patients->all()));
            });
    }

    /** @param  list<Patient>  $patients */
    public static function download(array $patients): StreamedResponse
    {
        /** @var User $user */
        $user = auth()->user();
        $withBalance = $user->can('viewAny', Charge::class);
        $book = (new Spreadsheet)->sheet('Pacientes', ...self::sheet($patients, $withBalance));
        $name = 'pacientes_'.now()->format('Y-m-d');
        $user->auditEvent(self::EVENT);

        [$contents, $type, $extension] = Spreadsheet::canWriteXlsx()
            ? [$book->toXlsx(), 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'xlsx']
            : [$book->toCsv(), 'text/csv; charset=UTF-8', 'csv'];

        return response()->streamDownload(function () use ($contents): void {
            echo $contents;
        }, "{$name}.{$extension}", ['Content-Type' => $type]);
    }

    /**
     * Encabezado, tipo de cada columna y una fila por paciente.
     *
     * @param  list<Patient>  $patients
     * @return array{0: list<string>, 1: list<string>, 2: list<list<mixed>>}
     */
    public static function sheet(array $patients, bool $withBalance): array
    {
        $columns = [
            ['Apellidos', Spreadsheet::TEXT],
            ['Nombres', Spreadsheet::TEXT],
            ['Documento', Spreadsheet::TEXT],
            ['N.º de documento', Spreadsheet::TEXT],
            ['Fecha de nacimiento', Spreadsheet::DATE],
            ['Edad', Spreadsheet::COUNT],
            ['Sexo', Spreadsheet::TEXT],
            ['Celular', Spreadsheet::TEXT],
            ['De quién es el celular', Spreadsheet::TEXT],
            ['Correo', Spreadsheet::TEXT],
            ['Dirección', Spreadsheet::TEXT],
            ['Distrito', Spreadsheet::TEXT],
            ['Ocupación', Spreadsheet::TEXT],
            ['Cómo nos conoció', Spreadsheet::TEXT],
            ['Primera visita', Spreadsheet::DATE],
            ['Última visita', Spreadsheet::DATE],
            ['Próxima cita', Spreadsheet::DATE],
            ['Hora de la próxima cita', Spreadsheet::TEXT],
            ...($withBalance ? [['Saldo', Spreadsheet::MONEY]] : []),
            ['Contacto de emergencia', Spreadsheet::TEXT],
            ['Parentesco', Spreadsheet::TEXT],
            ['Celular de emergencia', Spreadsheet::TEXT],
            ['Apoderado', Spreadsheet::TEXT],
            ['Documento del apoderado', Spreadsheet::TEXT],
            ['Registrado el', Spreadsheet::DATE],
        ];

        return [
            array_column($columns, 0),
            array_column($columns, 1),
            array_map(fn (Patient $patient) => self::row($patient, $withBalance), $patients),
        ];
    }

    /** @return list<mixed> */
    private static function row(Patient $patient, bool $withBalance): array
    {
        /** @var DocumentType|null $document */
        $document = $patient->document_type;
        /** @var Sex|null $sex */
        $sex = $patient->sex;
        /** @var PatientRelationship|null $relationship */
        $relationship = $patient->relationship;
        /** @var AppointmentOrigin|null $origin */
        $origin = $patient->origin;
        /** @var CarbonInterface|null $birthDate */
        $birthDate = $patient->birth_date;
        /** @var CarbonInterface|null $firstVisit */
        $firstVisit = $patient->first_visit_at;
        /** @var CarbonInterface|null $lastVisit */
        $lastVisit = $patient->last_visit_at;
        /** @var CarbonInterface|null $registered */
        $registered = $patient->created_at;
        $next = filled($patient->getAttribute('next_appointment_at')) ? CarbonImmutable::parse($patient->getAttribute('next_appointment_at')) : null;
        /** @var Account|null $account */
        $account = $patient->account;
        $phone = $account?->phone;

        return [
            $patient->last_name,
            $patient->first_name,
            $document?->getLabel(),
            $patient->document_number,
            $birthDate,
            $patient->age,
            $sex?->getLabel(),
            $phone ? Phone::display($phone) : null,
            $phone ? ($relationship === null || $relationship === PatientRelationship::Self ? 'Suyo' : $relationship->getLabel()) : null,
            $patient->email,
            $patient->address,
            $patient->district,
            $patient->occupation,
            $origin?->getLabel(),
            $firstVisit,
            $lastVisit,
            $next,
            $next?->format('H:i'),
            ...($withBalance ? [(float) $patient->getAttribute('balance_due')] : []),
            $patient->emergency_contact_name,
            $patient->emergency_contact_relationship,
            $patient->emergency_contact_phone ? Phone::display($patient->emergency_contact_phone) : null,
            $patient->guardian_name,
            $patient->guardian_document,
            $registered,
        ];
    }
}
