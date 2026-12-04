<?php

namespace App\Services\Agenda;

use App\Enums\MessageStatus;
use App\Enums\MessageTemplateKey;
use App\Models\Appointment;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\ScheduleBlock;
use App\Models\WhatsappMessage;
use App\Services\WhatsApp\WhatsAppOutbox;
use App\Support\Dates;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;

/**
 * «Avisar a los pacientes» de un bloqueo: a cada cita que quedó dentro le llega su enlace para elegir otro horario, en
 * vez de que recepción las mueva una por una. Mientras no elija, la cita sigue en la agenda marcada dentro del bloqueo
 * y no lleva recordatorio; al elegir, se mueve sola (aunque falte menos de un día) y recepción recibe el aviso.
 */
final class BlockNotices
{
    public function __construct(private readonly WhatsAppOutbox $outbox) {}

    /**
     * El porqué que va en el aviso, para retocarlo antes de enviar: "El Dr. Luis Ramos no podrá atender el lunes 7 de
     * diciembre." o, sin doctor, "El consultorio no atenderá del lunes 7 al miércoles 9 de diciembre."
     */
    public static function reason(ScheduleBlock $block): string
    {
        /** @var Doctor|null $doctor */
        $doctor = $block->doctor;
        $when = self::when($block);
        // Si termina en la hora ("7:00 p. m."), ya lleva su punto.
        $period = str_ends_with($when, '.') ? '' : '.';

        if ($doctor === null) {
            return "El consultorio no atenderá {$when}{$period}";
        }

        $article = match (true) {
            str_starts_with($doctor->name, 'Dra.') => 'La ',
            str_starts_with($doctor->name, 'Dr.') => 'El ',
            default => '',
        };

        return $article.$doctor->name." no podrá atender {$when}{$period}";
    }

    /**
     * Prepara el aviso de cada cita: uno por cita (si ya había uno por enviar, lo reemplaza) y se descartan los que
     * todavía decían su fecha, como el recordatorio. Quien no tiene celular queda para llamarlo.
     *
     * @param  iterable<Appointment>  $appointments
     * @return array{queued: int, without_phone: list<string>}
     */
    public function notify(iterable $appointments, string $reason): array
    {
        $queued = 0;
        $withoutPhone = [];

        foreach ($appointments as $appointment) {
            if ($this->outbox->queueForAppointment($appointment, MessageTemplateKey::DayClosed, extra: ['motivo' => trim($reason)])) {
                $queued++;

                continue;
            }

            /** @var Patient $patient */
            $patient = $appointment->patient;
            $withoutPhone[] = $patient->full_name;
        }

        return ['queued' => $queued, 'without_phone' => $withoutPhone];
    }

    /**
     * Ya se le pidió elegir otro horario para el que tiene ahora: el aviso salió después de su último cambio. Avisarle
     * otra vez sería repetirle lo mismo; pero si se movió a un día que después también se cerró, hay que pedírselo de nuevo.
     */
    public static function alreadyAsked(Appointment $appointment): bool
    {
        /** @var string|null $movedAt */
        $movedAt = $appointment->events()->where('type', 'rescheduled')->max('created_at');

        return WhatsappMessage::query()
            ->where('appointment_id', $appointment->getKey())
            ->where('template_key', MessageTemplateKey::DayClosed)
            ->where('status', MessageStatus::Sent)
            ->when($movedAt !== null, fn (Builder $sent) => $sent->where('created_at', '>', $movedAt))
            ->exists();
    }

    /**
     * Cuándo, como se dice: "el lunes 7 de diciembre", "del lunes 7 al miércoles 9 de diciembre" o, si es parte del
     * día, "el lunes 7 de diciembre de 3:00 p. m. a 5:00 p. m.".
     */
    private static function when(ScheduleBlock $block): string
    {
        /** @var CarbonInterface $from */
        $from = $block->starts_at;
        /** @var CarbonInterface $to */
        $to = $block->ends_at;
        $day = fn (CarbonInterface $date) => $date->translatedFormat('l j \d\e F');

        if (! $block->isWholeDays()) {
            return $from->isSameDay($to)
                ? 'el '.$day($from).' de '.Dates::time($from).' a '.Dates::time($to)
                : 'del '.$day($from).', '.Dates::time($from).', al '.$day($to).', '.Dates::time($to);
        }

        $last = $block->lastDay();

        return match (true) {
            $from->isSameDay($last) => 'el '.$day($from),
            $from->isSameMonth($last) => 'del '.$from->translatedFormat('l j').' al '.$day($last),
            default => 'del '.$day($from).' al '.$day($last),
        };
    }
}
