<?php

namespace App\Services\Clinical;

use App\Enums\AppointmentStatus;
use App\Enums\Dentition;
use App\Enums\PlanItemStatus;
use App\Models\Appointment;
use App\Models\Doctor;
use App\Models\TreatmentPlan;
use App\Models\TreatmentPlanItem;
use App\Support\Teeth;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Lo que su plan tiene pendiente en cada pieza y cuándo es su próxima cita para eso. Une el odontograma con el plan y
 * la agenda: al tocar la 36 se ve "Endodoncia · Por hacer · sáb 5 dic, 11:00", o que todavía no tiene cita.
 * Un procedimiento de varias piezas ("11, 21" o "34-36") cuenta en cada una; uno de una zona, sin número de pieza, en
 * ninguna.
 *
 * @phpstan-type Visit array{model: Appointment, at: CarbonInterface, doctor: string|null}
 * @phpstan-type Work array{item: int, name: string, text: string, status: string, session: string|null, appointment: Visit|null}
 */
final class PlanByTooth
{
    /** @return array<int, list<Work>> Por pieza, lo pendiente en el orden del plan. */
    public function for(int $patientId): array
    {
        // Sus planes vigentes. De un presupuesto con opciones, solo la primera: dos opciones para la misma pieza no son
        // dos trabajos.
        $plans = TreatmentPlan::query()
            ->select('id')
            ->where('patient_id', $patientId)
            ->whereNull('included_in_plan_id')
            ->open()
            ->firstOfItsOptions();

        $items = TreatmentPlanItem::query()
            ->whereIn('status', TreatmentPlanItem::OPEN_STATUSES)
            ->whereNotNull('tooth')
            ->whereIn('treatment_plan_id', $plans)
            ->with(['appointments' => fn (HasMany $appointments) => $appointments
                ->whereIn('status', AppointmentStatus::open())
                ->where('starts_at', '>=', today())
                ->orderBy('starts_at')
                ->with('doctor')])
            ->orderBy('treatment_plan_id')
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        $byTooth = [];

        foreach ($items as $item) {
            foreach (self::teethOf((string) $item->tooth) as $tooth) {
                $byTooth[$tooth][] = self::work($item);
            }
        }

        return $byTooth;
    }

    /**
     * Las piezas que nombra lo anotado en el plan: "36", "11, 21" o un tramo como "34-36" o "13 al 23" (un puente, los
     * brackets), que cuenta también las del medio. Lo que no es un número de pieza (una zona, "arcada superior") no se
     * cuenta.
     *
     * @return list<int>
     */
    public static function teethOf(string $tooth): array
    {
        $teeth = [];
        $rest = preg_replace_callback('/(?<!\d)([1-8][1-8])\s*(?:-|–|al|a)\s*([1-8][1-8])(?!\d)/u', function (array $span) use (&$teeth): string {
            array_push($teeth, ...self::between((int) $span[1], (int) $span[2]));

            return ' ';
        }, $tooth);

        preg_match_all('/(?<!\d)([1-8][1-8])(?!\d)/', (string) $rest, $matches);

        return array_values(array_unique([...$teeth, ...array_map('intval', $matches[1])]));
    }

    /**
     * Las piezas de un tramo, en el orden de la arcada: de la 34 a la 36 son la 34, la 35 y la 36. Si no están en la
     * misma arcada, solo las dos que se nombran.
     *
     * @return list<int>
     */
    private static function between(int $from, int $to): array
    {
        foreach ([...Teeth::rows(Dentition::Permanent), ...Teeth::rows(Dentition::Primary)] as $row) {
            $start = array_search($from, $row, true);
            $end = array_search($to, $row, true);

            if ($start !== false && $end !== false) {
                return array_slice($row, min($start, $end), abs($start - $end) + 1);
            }
        }

        return [$from, $to];
    }

    /** @return Work */
    private static function work(TreatmentPlanItem $item): array
    {
        /** @var Appointment|null $next */
        $next = $item->appointments->first();
        /** @var Doctor|null $doctor */
        $doctor = $next?->doctor;
        /** @var CarbonInterface|null $startsAt */
        $startsAt = $next?->starts_at;
        /** @var PlanItemStatus $status */
        $status = $item->status;
        $planned = (int) $item->sessions_planned;

        return [
            'item' => $item->getKey(),
            'name' => $item->description,
            'text' => $item->description.(filled($item->surfaces) ? " ({$item->surfaces})" : ''),
            'status' => $status->getLabel(),
            'session' => $planned > 1 ? 'sesión '.min($planned, (int) $item->sessions_done + 1).' de '.$planned : null,
            'appointment' => $next === null || $startsAt === null ? null : ['model' => $next, 'at' => $startsAt, 'doctor' => $doctor?->name],
        ];
    }
}
