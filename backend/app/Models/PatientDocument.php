<?php

namespace App\Models;

use App\Enums\PatientDocumentType;
use App\Models\Concerns\Auditable;
use Database\Factories\PatientDocumentFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Un documento para el paciente tal como se entregó: el tipo y lo que se llenó (examen, zona, motivo, días…).
 *
 * @property PatientDocumentType $type
 * @property array<string, mixed> $data
 */
#[Fillable(['patient_id', 'doctor_id', 'consultation_id', 'type', 'data', 'issued_at', 'created_by_user_id'])]
class PatientDocument extends Model
{
    /** @use HasFactory<PatientDocumentFactory> */
    use Auditable, HasFactory;

    protected function casts(): array
    {
        return [
            'type' => PatientDocumentType::class,
            'data' => 'array',
            'issued_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Patient, $this> */
    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }

    /** @return BelongsTo<Doctor, $this> */
    public function doctor(): BelongsTo
    {
        return $this->belongsTo(Doctor::class);
    }

    /** @return BelongsTo<Consultation, $this> */
    public function consultation(): BelongsTo
    {
        return $this->belongsTo(Consultation::class);
    }
}
