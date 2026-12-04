<?php

namespace App\Models;

use App\Enums\ClinicalFileType;
use App\Models\Concerns\Auditable;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Radiografía, foto clínica o documento adjunto (disco privado), o el enlace de una tomografía: la guarda el centro de
 * imágenes y en la historia queda solo su enlace, sin archivo.
 *
 * @property ClinicalFileType $type
 */
#[Fillable(['patient_id', 'consultation_id', 'type', 'title', 'disk', 'path', 'link', 'mime_type', 'size_bytes', 'taken_at', 'uploaded_by_user_id'])]
class ClinicalFile extends Model
{
    use Auditable, SoftDeletes;

    protected function casts(): array
    {
        return [
            'type' => ClinicalFileType::class,
            'taken_at' => 'date',
        ];
    }

    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }

    public function consultation(): BelongsTo
    {
        return $this->belongsTo(Consultation::class);
    }

    public function uploadedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by_user_id');
    }

    public function isImage(): bool
    {
        return str_starts_with((string) $this->mime_type, 'image/');
    }

    /** Es el enlace de una tomografía: se ve en la página del centro de imágenes, no hay archivo en el disco. */
    public function isLink(): bool
    {
        return $this->link !== null;
    }

    /**
     * Dirección para abrirlo: dentro del panel, donde solo lo abre quien puede ver la historia del paciente, o la del
     * centro de imágenes si es un enlace.
     */
    public function url(bool $thumbnail = false): string
    {
        if ($this->link !== null) {
            return $this->link;
        }

        return Filament::getPanel('admin')->route('clinical-files.show', ['file' => $this, 'mini' => $thumbnail ? 1 : null]);
    }
}
