<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

/** Estado del plan. Mientras el paciente no lo acepta es un presupuesto; después, su plan. */
enum TreatmentPlanStatus: string implements HasColor, HasLabel
{
    case Draft = 'draft';
    case Proposed = 'proposed';
    case Accepted = 'accepted';
    case InProgress = 'in_progress';
    case Completed = 'completed';
    case Cancelled = 'cancelled';

    public function getLabel(): string
    {
        return match ($this) {
            self::Draft => 'Presupuesto en borrador',
            self::Proposed => 'Presupuesto presentado',
            self::Accepted => 'Plan aceptado',
            self::InProgress => 'En tratamiento',
            self::Completed => 'Terminado',
            self::Cancelled => 'Cancelado',
        };
    }

    /** En qué va, dicho solo: "Presupuesto presentado", "Plan aceptado", "Plan en tratamiento", "Plan terminado". */
    public function stage(): string
    {
        return match ($this) {
            self::Draft, self::Proposed, self::Accepted => $this->getLabel(),
            self::InProgress => 'Plan en tratamiento',
            self::Completed => 'Plan terminado',
            self::Cancelled => 'Plan cancelado',
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Draft => 'gray',
            self::Proposed => 'warning',
            self::Accepted => 'info',
            self::InProgress => 'primary',
            self::Completed => 'success',
            self::Cancelled => 'danger',
        };
    }
}
