<?php

namespace App\Support;

use App\Models\TreatmentPlanItem;
use Illuminate\Support\Collection;

/**
 * La barra de avance del plan, en tramos: uno por procedimiento en la ficha del paciente y uno por sesión en la cita.
 * Cada tramo está hecho, en curso (o es el de esta cita) o por hacer.
 *
 * @phpstan-type Segment 'done'|'current'|'todo'
 */
final class PlanBar
{
    /**
     * Un tramo por procedimiento, en el orden del plan: hecho, empezado o por hacer.
     *
     * @param  Collection<int, TreatmentPlanItem>  $items  Los procedimientos del plan, sin los cancelados.
     * @return list<Segment>
     */
    public static function forPlan(Collection $items): array
    {
        return $items
            ->map(fn (TreatmentPlanItem $item): string => match (true) {
                ! $item->isOpen() => 'done',
                (int) $item->sessions_done > 0 => 'current',
                default => 'todo',
            })
            ->values()
            ->all();
    }

    /**
     * Las sesiones de un procedimiento en una cita: las hechas, la de esta cita y las que faltan, con su nombre
     * ("Sesión 2 de 3") y, si tiene paso a paso, el paso de esta sesión ("Pilar"). Null si es de una sola sesión.
     *
     * @return array{segments: list<Segment>, label: string, step: string|null}|null
     */
    public static function forVisit(?TreatmentPlanItem $item, bool $attended = false): ?array
    {
        $total = (int) $item?->sessions_planned;

        if ($item === null || $total <= 1) {
            return null;
        }

        $done = min((int) $item->sessions_done, $total);
        // La cita ya atendida es la última hecha; la que espera, la que sigue a las hechas.
        $session = $attended ? max(1, $done) : min($done + 1, $total);
        $kind = TreatmentSteps::kindOf($item);
        $steps = $kind ? TreatmentSteps::for($kind) : [];
        $step = $kind && ! $attended && $item->isOpen() ? $steps[TreatmentSteps::currentStep($kind, $item, duringVisit: true) - 1]['title'] ?? null : null;

        return [
            'segments' => array_map(fn (int $number): string => match (true) {
                $number === $session && ! $attended && $item->isOpen() => 'current',
                $number <= $done => 'done',
                default => 'todo',
            }, range(1, $total)),
            'label' => "Sesión {$session} de {$total}",
            'step' => $step,
        ];
    }
}
