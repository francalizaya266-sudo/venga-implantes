<?php

namespace App\Filament\Widgets;

use App\Enums\AppointmentStatus;
use App\Filament\Actions\AppointmentActions;
use App\Filament\Concerns\RefreshesWithToday;
use App\Filament\Resources\Appointments\AppointmentResource;
use App\Filament\Resources\LabOrders\LabOrderResource;
use App\Filament\Resources\Patients\PatientResource;
use App\Filament\Support\ClinicalAlerts;
use App\Filament\Support\VisitFlags;
use App\Models\Appointment;
use App\Models\LabOrder;
use App\Models\TreatmentPlanItem;
use App\Models\User;
use App\Services\Clinical\ConsentService;
use App\Services\Dashboard\DoctorDay;
use App\Support\Dates;
use App\Support\Initials;
use App\Support\PlanBar;
use Carbon\CarbonInterface;
use Filament\Actions\Action;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Widgets\Widget;
use Illuminate\Database\Eloquent\Builder;

/**
 * Para quien atiende: su próximo paciente con lo que tiene que ver antes de llamarlo (alergias, enfermedades,
 * embarazo, si su trabajo de laboratorio ya llegó, qué se le hizo la última vez), "Atender" y quién viene después.
 * Las atenciones que dejó abiertas van en su propia tarjeta, al costado (OpenConsultations).
 */
class NextPatient extends Widget implements HasActions, HasSchemas
{
    use InteractsWithActions;
    use InteractsWithSchemas;
    use RefreshesWithToday;

    /** Tu próximo paciente se ve apenas abre "Hoy", sin un recuadro vacío mientras carga. */
    protected static bool $isLazy = false;

    protected string $view = 'filament.widgets.next-patient';

    protected int|string|array $columnSpan = 'full';

    public static function canView(): bool
    {
        /** @var User|null $user */
        $user = auth()->user();

        if ($user?->doctorId() === null || ! $user->canSeeClinical()) {
            return false;
        }

        // El administrador que además atiende lo ve los días que tiene citas; los demás días, "Hoy" es de la clínica.
        return ! $user->managesAllAgendas() || (new DoctorDay($user->doctorId()))->hasAppointmentsToday();
    }

    /** El mismo "Atender" de la lista: abre la atención con su plantilla y odontograma. */
    public function startAction(): Action
    {
        return AppointmentActions::start()
            ->record(fn (array $arguments) => AppointmentResource::getEloquentQuery()->find($arguments['appointment'] ?? null));
    }

    /** @return array<string, mixed> */
    protected function getViewData(): array
    {
        /** @var User $user */
        $user = auth()->user();
        $day = new DoctorDay($user->doctorId());
        $upcoming = $day->upcoming();
        $next = $upcoming->get(0);
        $after = $upcoming->get(1);
        $waiting = $day->waiting();

        return [
            'next' => $next ? $this->nextData($day, $next) : null,
            'after' => $after ? $this->afterData($after) : null,
            'othersWaiting' => max(0, $waiting - ($next?->status === AppointmentStatus::CheckedIn ? 1 : 0)),
        ];
    }

    /** @return array<string, mixed> */
    private function nextData(DoctorDay $day, Appointment $appointment): array
    {
        $patient = $appointment->patient;
        /** @var TreatmentPlanItem|null $item */
        $item = $appointment->planItem;
        // Si es una sesión de su plan: la barra de sus sesiones y el paso de hoy ("Sesión 2 de 3 · Pilar").
        $sessions = PlanBar::forVisit($item);
        $last = $day->lastVisit($appointment);
        $waiting = $appointment->waitingMinutes();
        $inChairSince = self::inChairSince($appointment);
        // Minutos desde su hora, si ya pasó y todavía no llega (con 5 de tolerancia).
        $late = (int) $appointment->starts_at->diffInMinutes(now());
        $late = $waiting === null && $inChairSince === null && $late >= 5 ? $late : null;

        $summary = $this->summary($appointment);

        return [
            'id' => $appointment->getKey(),
            ...$summary,
            // La sesión ya la dice la barra.
            ...($sessions && $item ? ['reason' => $item->label()] : []),
            'sessions' => $sessions,
            'initials' => Initials::of($summary['name']),
            'age' => $patient->age !== null ? $patient->age.($patient->age === 1 ? ' año' : ' años') : null,
            'state' => match (true) {
                // Recepción ya lo pasó al sillón: falta que el doctor abra su atención.
                $inChairSince !== null => 'Pasó a consulta a las '.$inChairSince->format('H:i'),
                $waiting !== null => 'Llegó hace '.Dates::duration($waiting),
                $late !== null => 'Va '.Dates::duration($late).' tarde',
                $appointment->status === AppointmentStatus::Confirmed => 'Confirmó, aún no llega',
                default => 'Aún no confirma',
            },
            // Color solo para lo que pide atención: alguien esperando o que se atrasa. Lo demás, en gris.
            'stateColor' => match (true) {
                $inChairSince !== null => 'primary',
                $waiting !== null => $appointment->waitsTooLong() ? 'danger' : 'warning',
                $late !== null => 'warning',
                default => 'gray',
            },
            'hasBackground' => $patient->medicalBackground !== null,
            'alerts' => ClinicalAlerts::withSeverity($patient),
            // Si el tratamiento pide consentimiento y aún no lo firmó, se firma antes de empezar.
            'consentMissing' => app(ConsentService::class)->signedForVisit($appointment) === false,
            // Si espera un trabajo de laboratorio: si ya llegó o no, antes de llamarlo (para colocar una corona, por ejemplo).
            'lab' => $this->labWork($appointment),
            'last' => $last ? $last->treatment->name.' · '.$last->starts_at->translatedFormat('j M Y') : null,
            'notes' => $appointment->patient_note,
            // Lo que recepción (o el mismo doctor) anotó al agendar: "viene con dolor", "trae su radiografía".
            'internalNotes' => $appointment->internal_notes,
            'historyUrl' => PatientResource::getUrl('clinical', ['record' => $patient]),
        ];
    }

    /** Desde cuándo está en el sillón, si recepción ya lo pasó a consulta y el doctor todavía no abrió su atención. */
    private static function inChairSince(Appointment $appointment): ?CarbonInterface
    {
        /** @var AppointmentStatus $status */
        $status = $appointment->status;
        /** @var CarbonInterface|null $startedAt */
        $startedAt = $appointment->started_at;
        /** @var CarbonInterface $startsAt */
        $startsAt = $appointment->starts_at;

        return $status === AppointmentStatus::InProgress ? ($startedAt ?? $startsAt) : null;
    }

    /**
     * Lo que el paciente espera del laboratorio (de lo que este usuario puede ver): si ya llegó o sigue allá.
     *
     * @return list<array{tag: string, text: string, tone: 'success'|'warning'|'danger'}>
     */
    private function labWork(Appointment $appointment): array
    {
        /** @var Builder<LabOrder> $labOrders */
        $labOrders = LabOrderResource::getEloquentQuery();

        return $labOrders->forVisitOf($appointment->patient_id)->get()
            ->map(fn (LabOrder $order): ?array => $order->beforeVisit())
            ->filter()
            ->values()
            ->all();
    }

    /**
     * Quién viene después, para saberlo sin bajar a la agenda: "11:30 Ana Silva · Evaluación · ya está en sala".
     *
     * @return array{time: string, text: string}
     */
    private function afterData(Appointment $appointment): array
    {
        $summary = $this->summary($appointment);

        return [
            'time' => $summary['time'],
            'text' => collect([
                $summary['name'],
                $summary['reason'],
                $appointment->waitingMinutes() !== null ? 'ya está en sala' : null,
            ])->filter()->implode(' · '),
        ];
    }

    /**
     * La hora, el nombre y a qué viene: lo que dicen de cada uno "Tu próximo paciente" y su "Después".
     *
     * @return array{time: string, name: string, reason: string}
     */
    private function summary(Appointment $appointment): array
    {
        return [
            'time' => $appointment->starts_at->format('H:i'),
            'name' => $appointment->patient->full_name,
            'reason' => collect([
                $appointment->planItem?->label() ?? $appointment->treatment->name,
                mb_strtolower(VisitFlags::session($appointment->planItem) ?? ''),
            ])->filter()->implode(' · '),
        ];
    }
}
