<?php

namespace Database\Factories;

use App\Enums\QuestionType;
use App\Models\Event;
use App\Models\EventQuestion;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<EventQuestion>
 */
class EventQuestionFactory extends Factory
{
    public function definition(): array
    {
        return [
            'event_id' => Event::factory(),
            'position' => 0,
            'label' => 'Dietary needs',
            'type' => QuestionType::Text,
            'required' => false,
        ];
    }

    /**
     * @param  list<string>  $options
     */
    public function select(array $options): static
    {
        return $this->state(['type' => QuestionType::Select, 'options' => $options]);
    }

    public function required(): static
    {
        return $this->state(['required' => true]);
    }
}
