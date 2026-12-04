<?php

namespace Database\Factories;

use App\Models\Doctor;
use App\Models\Patient;
use App\Models\SatisfactionSurvey;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Una encuesta enviada ayer, sin responder.
 *
 * @extends Factory<SatisfactionSurvey>
 */
class SatisfactionSurveyFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'patient_id' => Patient::factory(),
            'doctor_id' => Doctor::factory(),
            'token' => Str::random(32),
            'visited_on' => today()->subDay(),
        ];
    }

    /** Respondida con esta nota (y el comentario, si lo dejó). */
    public function answered(int $score, ?string $comment = null): static
    {
        return $this->state(fn () => ['score' => $score, 'comment' => $comment, 'answered_at' => now()]);
    }
}
