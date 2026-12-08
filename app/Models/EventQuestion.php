<?php

namespace App\Models;

use App\Enums\QuestionType;
use Carbon\CarbonImmutable;
use Database\Factories\EventQuestionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A short per-guest question the host attaches to an event's RSVP form.
 *
 * @property int $id
 * @property int $event_id
 * @property int $position
 * @property string $label
 * @property QuestionType $type
 * @property list<string>|null $options
 * @property bool $required
 * @property string|null $help_text
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
#[Fillable(['position', 'label', 'type', 'options', 'required', 'help_text'])]
class EventQuestion extends Model
{
    /** @use HasFactory<EventQuestionFactory> */
    use HasFactory;

    protected function casts(): array
    {
        return [
            'type' => QuestionType::class,
            'options' => 'array',
            'required' => 'boolean',
            'position' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<Event, $this>
     */
    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }
}
