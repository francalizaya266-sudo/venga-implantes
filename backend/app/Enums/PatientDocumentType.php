<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/** Los documentos que salen llenos para el paciente, con sus datos y los del doctor. */
enum PatientDocumentType: string implements HasLabel
{
    case Attendance = 'attendance';
    case Imaging = 'imaging';
    case Referral = 'referral';
    case RestNote = 'rest_note';

    public function getLabel(): string
    {
        return match ($this) {
            self::Attendance => 'Constancia de atención',
            self::Imaging => 'Orden de radiografía o tomografía',
            self::Referral => 'Derivación a otro especialista',
            self::RestNote => 'Descanso médico',
        };
    }

    /** El título que va impreso en la hoja. */
    public function title(): string
    {
        return match ($this) {
            self::Attendance => 'Constancia de atención',
            self::Imaging => 'Orden de examen radiográfico',
            self::Referral => 'Hoja de derivación',
            self::RestNote => 'Certificado de descanso médico',
        };
    }
}
