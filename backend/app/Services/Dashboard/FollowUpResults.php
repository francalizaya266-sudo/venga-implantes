<?php

namespace App\Services\Dashboard;

use App\Enums\AppointmentStatus;
use App\Enums\FollowUpReason;
use App\Enums\FollowUpResult;
use App\Enums\FollowUpTopic;
use App\Models\FollowUpContact;
use App\Models\Patient;
use App\Models\TreatmentPlan;
use App\Models\User;
use App\Services\Clinical\TreatmentPlanService;
use App\Services\Patients\PatientInsights;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Lo que pasó con cada contacto de seguimiento de "Por hacer hoy": se anota con el presupuesto o el plan y el doctor
 * de lo que se habló, y con el día desde el que vuelve a salir. Si no le interesa el presupuesto, se cierra con el
 * motivo, igual que con "No lo aceptó" en Presupuestos: así deja de contarse como "sin respuesta".
 */
final class FollowUpResults
{
    /** Hasta cuántos días atrás el último resultado se recuerda al lado del nombre cuando vuelve a salir. */
    public const REMEMBER_DAYS = 180;

    public function __construct(
        private readonly TreatmentPlanService $plans,
        private readonly PatientInsights $insights,
    ) {}

    /**
     * @param  array{result: FollowUpResult|string, later_days?: int|string|null, reason?: FollowUpReason|string|null, note?: string|null}  $data
     */
    public function record(Patient $patient, FollowUpTopic $topic, array $data, ?User $by = null): FollowUpContact
    {
        $result = $data['result'] instanceof FollowUpResult ? $data['result'] : FollowUpResult::from($data['result']);
        $reason = $result === FollowUpResult::Declined ? self::reason($data['reason'] ?? null) : null;
        $note = filled($data['note'] ?? null) ? Str::limit(trim((string) $data['note']), 300, '') : null;
        $awaiting = $topic === FollowUpTopic::Proposed ? TreatmentPlan::query()->whereBelongsTo($patient)->awaitingAnswer()->oldest('proposed_at')->get() : new EloquentCollection;
        $plan = $topic === FollowUpTopic::Unscheduled ? TreatmentPlan::query()->whereBelongsTo($patient)->unscheduled()->oldest('id')->first() : $awaiting->first();
        // El presupuesto que no le interesa se cierra: no hace falta esperar para volver a mostrar uno nuevo.
        $closesBudgets = $topic === FollowUpTopic::Proposed && $result === FollowUpResult::Declined;

        return DB::transaction(function () use ($patient, $topic, $result, $reason, $note, $awaiting, $plan, $closesBudgets, $data, $by): FollowUpContact {
            $contact = FollowUpContact::query()->create([
                'patient_id' => $patient->getKey(),
                'topic' => $topic,
                'treatment_plan_id' => $plan?->getKey(),
                'doctor_id' => $this->doctorId($patient, $topic, $plan),
                'result' => $result,
                'reason' => $reason,
                'note' => $note,
                'next_contact_on' => today()->addDays($closesBudgets ? 0 : self::quietDays($result, $data['later_days'] ?? null)),
                'contacted_at' => now(),
                'created_by_user_id' => $by?->getKey(),
            ]);

            if ($closesBudgets) {
                $why = 'el paciente no lo aceptó ('.mb_strtolower(($reason ?? FollowUpReason::Other)->getLabel()).($note ? ': '.$note : '').')';
                // Con opciones (implante o puente), se cierran todas: no eligió ninguna.
                $awaiting->each(fn (TreatmentPlan $budget) => $this->plans->decline($budget, $why));
            }

            return $contact;
        });
    }

    /** Por cuántos días deja de salir: lo que pide el resultado, o lo elegido en "Más adelante" (15 días si no se eligió). */
    public static function quietDays(FollowUpResult $result, mixed $laterDays = null): int
    {
        $chosen = is_numeric($laterDays) ? (int) $laterDays : 0;

        return $result->quietDays() ?? (array_key_exists($chosen, FollowUpResult::LATER_DAYS) ? $chosen : array_key_first(FollowUpResult::LATER_DAYS));
    }

    /**
     * El último resultado de cada paciente por esto (de los últimos seis meses), para decirlo al lado de su nombre.
     *
     * @param  iterable<int>  $patientIds
     * @return array<int, FollowUpContact> Id del paciente => su último contacto
     */
    public function latest(iterable $patientIds, FollowUpTopic $topic): array
    {
        return FollowUpContact::query()
            ->whereIn('patient_id', collect($patientIds)->all())
            ->where('topic', $topic)
            ->where('contacted_at', '>=', today()->subDays(self::REMEMBER_DAYS))
            ->orderBy('contacted_at')
            ->orderBy('id')
            ->get()
            ->keyBy('patient_id')
            ->all();
    }

    /** El doctor de lo que se habló: el del plan, el de la cita que perdió o el que lo atendió la última vez. */
    private function doctorId(Patient $patient, FollowUpTopic $topic, ?TreatmentPlan $plan): ?int
    {
        $doctorId = match ($topic) {
            FollowUpTopic::Proposed, FollowUpTopic::Unscheduled => $plan?->doctor_id,
            FollowUpTopic::Missed => $this->insights->missedVisit($patient)?->doctor_id,
            FollowUpTopic::Checkup => $patient->appointments()->where('status', AppointmentStatus::Completed)->latest('starts_at')->value('doctor_id'),
        };

        return $doctorId === null ? null : (int) $doctorId;
    }

    private static function reason(mixed $reason): FollowUpReason
    {
        return $reason instanceof FollowUpReason ? $reason : (FollowUpReason::tryFrom((string) $reason) ?? FollowUpReason::Other);
    }
}
