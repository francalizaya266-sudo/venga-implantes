<?php

namespace Database\Factories;

use App\Enums\FollowUpReason;
use App\Enums\FollowUpResult;
use App\Enums\FollowUpTopic;
use App\Models\FollowUpContact;
use App\Models\Patient;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<FollowUpContact>
 */
class FollowUpContactFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'patient_id' => Patient::factory(),
            'topic' => FollowUpTopic::Checkup,
            'result' => FollowUpResult::NoAnswer,
            'next_contact_on' => today()->addDays(3),
            'contacted_at' => now(),
            'created_by_user_id' => User::factory()->reception(),
        ];
    }

    public function later(int $days = 15): static
    {
        return $this->state(fn () => ['result' => FollowUpResult::Later, 'next_contact_on' => today()->addDays($days)]);
    }

    public function declined(FollowUpReason $reason = FollowUpReason::Price): static
    {
        return $this->state(fn () => ['result' => FollowUpResult::Declined, 'reason' => $reason, 'next_contact_on' => today()->addDays(180)]);
    }
}
