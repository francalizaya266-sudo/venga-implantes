<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/** Por qué no le interesa: le dice al doctor por qué se le van los pacientes. */
enum FollowUpReason: string implements HasLabel
{
    case Price = 'price';
    case Fear = 'fear';
    case Elsewhere = 'elsewhere';
    case NoTime = 'no_time';
    case Away = 'away';
    case Other = 'other';

    public function getLabel(): string
    {
        return match ($this) {
            self::Price => 'El precio',
            self::Fear => 'Miedo o nervios',
            self::Elsewhere => 'Se atiende en otro lado',
            self::NoTime => 'No tiene tiempo',
            self::Away => 'Se mudó o está de viaje',
            self::Other => 'Otro motivo',
        };
    }
}
