<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * Lo que le falta a una atención terminada para que su historia quede completa: lo que pide la norma de
 * historia clínica (examen, diagnóstico CIE-10, evolución) y lo que protege al consultorio (las indicaciones
 * después de una cirugía y el consentimiento firmado).
 */
enum ConsultationGap: string implements HasLabel
{
    case Exam = 'exam';
    case Diagnosis = 'diagnosis';
    case Note = 'note';
    case Indications = 'indications';
    case Consent = 'consent';

    public function getLabel(): string
    {
        return match ($this) {
            self::Exam => 'Examen clínico',
            self::Diagnosis => 'Diagnóstico',
            self::Note => 'Nota de evolución',
            self::Indications => 'Indicaciones',
            self::Consent => 'Consentimiento',
        };
    }

    /** Cómo se avisa antes de terminar. El del consentimiento lo arma quien lo revisa, con el tratamiento. */
    public function warning(): string
    {
        return match ($this) {
            self::Exam => 'Falta el examen clínico.',
            self::Diagnosis => 'Falta el diagnóstico.',
            self::Note => 'Falta la nota de evolución: qué se hizo y cómo fue.',
            self::Indications => 'Faltan las indicaciones para después de la cirugía (o la receta).',
            self::Consent => 'Falta firmar el consentimiento.',
        };
    }

    /**
     * "Le falta el diagnóstico", "Le faltan las indicaciones", "Le faltan el examen clínico y el diagnóstico".
     *
     * @param  list<self>  $gaps
     */
    public static function sentence(array $gaps): string
    {
        $plural = count($gaps) > 1 || ($gaps[0] ?? null) === self::Indications;

        return ($plural ? 'Le faltan ' : 'Le falta ').collect($gaps)->map(fn (self $gap) => match ($gap) {
            self::Exam => 'el examen clínico',
            self::Diagnosis => 'el diagnóstico',
            self::Note => 'la nota de evolución',
            self::Indications => 'las indicaciones',
            self::Consent => 'el consentimiento firmado',
        })->join(', ', ' y ');
    }

    /** Se completa reabriendo la atención (las primeras 24 horas). El consentimiento se firma aparte, en su ficha. */
    public function needsReopening(): bool
    {
        return $this !== self::Consent;
    }
}
