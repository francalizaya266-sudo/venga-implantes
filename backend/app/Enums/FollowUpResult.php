<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasIcon;
use Filament\Support\Contracts\HasLabel;
use Filament\Support\Icons\Heroicon;

/** Lo que pasó con un contacto de seguimiento. Según lo que pasó, el paciente deja de salir en "Por hacer hoy" unos días. */
enum FollowUpResult: string implements HasColor, HasIcon, HasLabel
{
    case Booked = 'booked';
    case Later = 'later';
    case NoAnswer = 'no_answer';
    case Declined = 'declined';

    /** "Más adelante": en cuántos días se le vuelve a escribir. */
    public const LATER_DAYS = [15 => 'En 15 días', 30 => 'En 30 días', 90 => 'En 3 meses'];

    public function getLabel(): string
    {
        return match ($this) {
            self::Booked => 'Agendó',
            self::Later => 'Más adelante',
            self::NoAnswer => 'No contestó',
            self::Declined => 'No le interesa',
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Booked => 'success',
            self::Later => 'primary',
            self::NoAnswer => 'gray',
            self::Declined => 'danger',
        };
    }

    public function getIcon(): Heroicon
    {
        return match ($this) {
            self::Booked => Heroicon::OutlinedCalendarDays,
            self::Later => Heroicon::OutlinedClock,
            self::NoAnswer => Heroicon::OutlinedPhoneXMark,
            self::Declined => Heroicon::OutlinedHandThumbDown,
        };
    }

    /**
     * Por cuántos días deja de salir: si agendó, lo que tarda en tener su cita (si no la tiene, vuelve); si no
     * contestó, unos días; si no le interesa, medio año. "Más adelante" lo elige quien lo anota.
     */
    public function quietDays(): ?int
    {
        return match ($this) {
            self::Booked => 14,
            self::Later => null,
            self::NoAnswer => 3,
            self::Declined => 180,
        };
    }
}
