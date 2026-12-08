<?php

namespace Database\Factories;

use App\Enums\EventState;
use App\Enums\GuestStatus;
use App\Models\Event;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Event>
 */
class EventFactory extends Factory
{
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'title' => fake()->randomElement(['Summer BBQ', 'Birthday Dinner', 'Book Club', 'Housewarming', 'Game Night']),
            'description' => fake()->paragraph(),
            'starts_at' => fake()->dateTimeBetween('+1 week', '+2 months'),
            'timezone' => 'America/Chicago',
            'location_name' => fake()->company(),
            'location_address' => fake()->streetAddress().', '.fake()->city(),
            'state' => EventState::Published,
        ];
    }

    public function draft(): static
    {
        return $this->state(['state' => EventState::Draft]);
    }

    /**
     * @param  array<string, string>  $labels  status value => label, in display order
     */
    public function responseOptions(array $labels): static
    {
        return $this->state(['response_options' => array_map(
            fn (string $status, string $label) => ['status' => GuestStatus::from($status)->value, 'label' => $label],
            array_keys($labels),
            $labels,
        )]);
    }
}
