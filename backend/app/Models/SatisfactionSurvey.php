<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Database\Factories\SatisfactionSurveyFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * La encuesta de una pregunta que llega al día siguiente de la atención: "del 0 al 10, ¿nos recomendarías?". Se
 * responde con un toque en su enlace. Una nota de 6 o menos le avisa a quien administra para que lo llame; la llamada
 * queda anotada aquí. No toca el pedido de opinión en Google: ese sigue igual para todos, sea cual sea la nota.
 *
 * @property CarbonInterface $visited_on
 * @property int|null $score
 * @property CarbonInterface|null $answered_at
 * @property CarbonInterface|null $called_at
 * @property CarbonInterface $created_at
 */
#[Fillable(['patient_id', 'appointment_id', 'doctor_id', 'whatsapp_message_id', 'token', 'visited_on', 'score', 'comment', 'answered_at', 'called_at', 'called_by_user_id', 'call_note'])]
class SatisfactionSurvey extends Model
{
    /** @use HasFactory<SatisfactionSurveyFactory> */
    use HasFactory;

    /** De 0 a 6 no nos recomendaría: se le llama para saber qué pasó. */
    public const LOW_UP_TO = 6;

    /** 9 y 10: nos recomienda. */
    public const RECOMMENDS_FROM = 9;

    /** Días sin volver a preguntarle al mismo celular: la encuesta no puede volverse otro mensaje de todos los días. */
    public const ASK_AGAIN_AFTER_DAYS = 90;

    /** Días que el enlace sirve para responder. */
    public const ANSWER_DAYS = 14;

    protected function casts(): array
    {
        return [
            'visited_on' => 'date',
            'score' => 'integer',
            'answered_at' => 'datetime',
            'called_at' => 'datetime',
        ];
    }

    /**
     * Quien respondió, aunque después se haya borrado su ficha: la respuesta sigue contando en el reporte.
     *
     * @return BelongsTo<Patient, $this>
     */
    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class)->withTrashed();
    }

    /** @return BelongsTo<Appointment, $this> */
    public function appointment(): BelongsTo
    {
        return $this->belongsTo(Appointment::class);
    }

    /**
     * Con quien se atendió, aunque ya no trabaje en el consultorio.
     *
     * @return BelongsTo<Doctor, $this>
     */
    public function doctor(): BelongsTo
    {
        return $this->belongsTo(Doctor::class)->withTrashed();
    }

    /** @return BelongsTo<User, $this> */
    public function calledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'called_by_user_id');
    }

    /** Respondió con una nota de 6 o menos. */
    public function isLow(): bool
    {
        return $this->score !== null && $this->score <= self::LOW_UP_TO;
    }

    /** Todavía se puede responder (o cambiar la nota) desde su enlace. */
    public function isOpen(): bool
    {
        return $this->created_at->gt(now()->subDays(self::ANSWER_DAYS));
    }

    /** El enlace que va en el WhatsApp. */
    public function url(): string
    {
        return route('patient.survey', ['token' => $this->token]);
    }

    /** @param  Builder<SatisfactionSurvey>  $query */
    #[Scope]
    protected function answered(Builder $query): void
    {
        $query->whereNotNull('score');
    }

    /**
     * Las notas bajas que nadie llamó todavía.
     *
     * @param  Builder<SatisfactionSurvey>  $query
     */
    #[Scope]
    protected function toCall(Builder $query): void
    {
        $query->where('score', '<=', self::LOW_UP_TO)->whereNull('called_at');
    }
}
