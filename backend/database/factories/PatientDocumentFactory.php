<?php

namespace Database\Factories;

use App\Enums\PatientDocumentType;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\PatientDocument;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PatientDocument>
 */
class PatientDocumentFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'patient_id' => Patient::factory(),
            'doctor_id' => Doctor::factory(),
            'type' => PatientDocumentType::Imaging,
            'data' => ['exam' => 'Tomografía (cone beam)', 'area' => 'Pieza 36', 'reason' => 'Evaluación para implante'],
            'issued_at' => now(),
        ];
    }
}
