<?php

namespace Database\Factories;

use App\Enums\GuestStatus;
use App\Models\Guest;
use App\Models\Invitation;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Guest>
 */
class GuestFactory extends Factory
{
    public function definition(): array
    {
        return [
            'invitation_id' => Invitation::factory(),
            'name' => fake()->name(),
            'status' => GuestStatus::Pending,
        ];
    }

    public function status(GuestStatus $status): static
    {
        return $this->state([
            'status' => $status,
            'responded_at' => $status === GuestStatus::Pending ? null : now(),
        ]);
    }

    public function extra(): static
    {
        return $this->state(['is_extra' => true, 'name' => null]);
    }
}
