<?php

namespace App\Models;

use App\Enums\FollowUpReason;
use App\Enums\FollowUpResult;
use App\Enums\FollowUpTopic;
use Carbon\CarbonInterface;
use Database\Factories\FollowUpContactFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Un contacto de seguimiento y lo que pasó: agendó, más adelante, no contestó o no le interesa (y por qué). Hasta
 * next_contact_on el paciente no vuelve a salir en ese grupo de "Por hacer hoy": nadie le escribe dos veces ni
 * insiste con quien ya dijo que no. No se edita ni se borra: si algo cambia, se anota otro contacto.
 *
 * @property FollowUpTopic $topic
 * @property FollowUpResult $result
 * @property FollowUpReason|null $reason
 * @property CarbonInterface $next_contact_on
 * @property CarbonInterface $contacted_at
 */
#[Fillable(['patient_id', 'topic', 'treatment_plan_id', 'doctor_id', 'result', 'reason', 'note', 'next_contact_on', 'contacted_at', 'created_by_user_id'])]
class FollowUpContact extends Model
{
    /** @use HasFactory<FollowUpContactFactory> */
    use HasFactory;

    protected function casts(): array
    {
        return [
            'topic' => FollowUpTopic::class,
            'result' => FollowUpResult::class,
            'reason' => FollowUpReason::class,
            'next_contact_on' => 'date',
            'contacted_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Patient, $this> */
    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }

    /** El presupuesto o el plan del que se habló, si fue por uno. */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(TreatmentPlan::class, 'treatment_plan_id')->withTrashed();
    }

    /** El doctor de lo que se habló (el del plan, el de la cita que perdió o el que lo atendió la última vez). */
    public function doctor(): BelongsTo
    {
        return $this->belongsTo(Doctor::class);
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    /** Los que todavía no vuelven a salir en ese grupo de "Por hacer hoy". */
    #[Scope]
    protected function resting(Builder $query, FollowUpTopic $topic): void
    {
        $query->where('topic', $topic)->whereDate('next_contact_on', '>', today());
    }

    /** "No contestó el lun. 1 dic.", "Pidió que le escribamos más adelante, el mié. 19 nov.". */
    public function summary(): string
    {
        $on = 'el '.$this->contacted_at->translatedFormat('D j M');

        return match ($this->result) {
            FollowUpResult::Booked => 'Dijo que agendaba, '.$on,
            FollowUpResult::Later => 'Pidió que le escribamos más adelante, '.$on,
            FollowUpResult::NoAnswer => 'No contestó '.$on,
            FollowUpResult::Declined => 'No le interesa'.($this->reason ? ' ('.mb_strtolower($this->reason->getLabel()).')' : '').', '.$on,
        };
    }
}
