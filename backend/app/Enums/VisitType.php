<?php

namespace App\Enums;

use App\Models\Treatment;
use Closure;

/**
 * Por qué viene el paciente: decide cuánto se escribe de motivo y examen. Se escriben completos una vez
 * por problema, cuando se diagnostica; después, cada sesión o control se registra con su evolución.
 */
enum VisitType: string
{
    /** Evaluación o primera consulta: motivo, examen, odontograma, diagnóstico y plan. */
    case Evaluation = 'evaluation';

    /** Viene a hacer algo de un plan armado en otra atención. */
    case PlanSession = 'plan_session';

    /** Control de algo que ya está en curso (ortodoncia, post-operatorio). */
    case Control = 'control';

    /** Sin cita, o una cita de urgencia: el motivo no puede faltar. */
    case Urgent = 'urgent';

    /** Viene por un tratamiento sin plan previo: hoy se diagnostica y se trata. */
    case FirstVisit = 'first_visit';

    /**
     * Por qué viene, con el tratamiento de su cita (sin cita, es una urgencia). Lo del plan se pregunta al
     * final, porque puede costar una consulta: en una evaluación no hace falta.
     *
     * @param  Closure(): bool  $worksOnAnEarlierPlan  Si hoy trabaja algo de un plan armado en otra atención.
     */
    public static function of(?Treatment $treatment, bool $hasAppointment, Closure $worksOnAnEarlierPlan): self
    {
        return match (true) {
            (bool) $treatment?->is_evaluation => self::Evaluation,
            $worksOnAnEarlierPlan() => self::PlanSession,
            TreatmentKind::isControl($treatment) => self::Control,
            ! $hasAppointment || TreatmentKind::isUrgent($treatment) => self::Urgent,
            default => self::FirstVisit,
        };
    }

    /** Motivo y examen ya están en otra atención: se pliegan. */
    public function repeatsAnotherVisit(): bool
    {
        return in_array($this, [self::PlanSession, self::Control], true);
    }
}
