<?php

namespace App\Filament\Resources\Patients\Pages;

use App\Filament\Concerns\KeepsSaveInView;
use App\Filament\Resources\Appointments\AppointmentResource;
use App\Filament\Resources\Patients\PatientResource;
use App\Models\Patient;
use App\Services\Patients\PatientRegistrar;
use Filament\Actions\Action;
use Filament\Resources\Pages\CreateRecord;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Model;

class CreatePatient extends CreateRecord
{
    use KeepsSaveInView;

    protected static string $resource = PatientResource::class;

    protected static ?string $title = 'Nuevo paciente';

    protected static ?string $breadcrumb = 'Nuevo';

    protected static bool $canCreateAnother = false;

    /** Si al guardarlo se pasa a agendarle la cita ("Guardar y agendar cita"). Solo dura esa petición. */
    private bool $bookAfterCreating = false;

    /** El celular agrupa a la familia: si ya existe, el paciente se suma a esa cuenta. */
    protected function handleRecordCreation(array $data): Model
    {
        return app(PatientRegistrar::class)->register(array_filter($data, fn ($value) => $value !== null && $value !== ''));
    }

    /**
     * Casi siempre se registra a alguien que está en el mostrador o al teléfono esperando su horario: "Guardar y
     * agendar cita" es el principal, en azul y en la esquina, y deja abierta la cita nueva con el paciente puesto.
     * "Volver", como en el resto del panel. Sin permiso para agendar, "Guardar" es el principal. Se dice "Guardar",
     * como en todas las ventanas de alta: aquí decía "Crear".
     */
    protected function getFormActions(): array
    {
        $canBook = AppointmentResource::canCreate();

        return [
            Action::make('createAndBook')
                ->label('Guardar y agendar cita')
                ->icon(Heroicon::OutlinedCalendarDays)
                ->visible($canBook)
                ->action(fn () => $this->createAndBook()),
            $this->getCreateFormAction()
                ->label('Guardar')
                ->color($canBook ? 'gray' : 'primary'),
            $this->getCancelFormAction()
                ->label('Volver'),
        ];
    }

    public function createAndBook(): void
    {
        $this->bookAfterCreating = true;

        try {
            $this->create();
        } finally {
            $this->bookAfterCreating = false;
        }
    }

    /** A quién se registró, no un "Creado" a secas; si sigue a la cita nueva, lo que falta ahí. */
    protected function getCreatedNotificationTitle(): ?string
    {
        /** @var Patient $patient */
        $patient = $this->getRecord();

        return 'Se registró a '.$patient->full_name.($this->bookAfterCreating ? ': ahora elige su horario' : '');
    }

    protected function getRedirectUrl(): string
    {
        return $this->bookAfterCreating
            ? AppointmentResource::newUrl(['patient' => $this->getRecord()->getKey()])
            : $this->getResource()::getUrl('view', ['record' => $this->getRecord()]);
    }
}
