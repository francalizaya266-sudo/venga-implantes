<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * Por qué se le hace seguimiento: los grupos de "Seguimiento" en "Por hacer hoy" que se cierran con lo que pasó.
 * Los cumpleaños y la opinión en Google no llevan resultado: son un saludo y un pedido, no algo que recuperar.
 */
enum FollowUpTopic: string implements HasLabel
{
    case Proposed = 'proposed';
    case Unscheduled = 'unscheduled';
    case Missed = 'missed';
    case Checkup = 'checkup';

    public function getLabel(): string
    {
        return match ($this) {
            self::Proposed => 'Presupuesto sin respuesta',
            self::Unscheduled => 'Plan sin próxima cita',
            self::Missed => 'Faltó o canceló',
            self::Checkup => 'Le toca su control',
        };
    }

    /** El aviso de WhatsApp con que se le escribe por esto: enviarlo también cuenta como contacto. */
    public function template(): MessageTemplateKey
    {
        return match ($this) {
            self::Proposed => MessageTemplateKey::PlanFollowUp,
            self::Unscheduled => MessageTemplateKey::PlanNextSession,
            self::Missed => MessageTemplateKey::MissedVisit,
            self::Checkup => MessageTemplateKey::CheckupRecall,
        };
    }

    public static function fromTemplate(MessageTemplateKey $key): ?self
    {
        foreach (self::cases() as $topic) {
            if ($topic->template() === $key) {
                return $topic;
            }
        }

        return null;
    }
}
