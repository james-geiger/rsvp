<?php

namespace App\Models;

use App\Enums\GuestStatus;
use Carbon\CarbonImmutable;
use Database\Factories\GuestFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One person on an invitation. Extra guests (plus-ones) may be unnamed.
 *
 * @property int $id
 * @property int $invitation_id
 * @property int|null $contact_id
 * @property string|null $name
 * @property bool $is_extra
 * @property GuestStatus $status
 * @property CarbonImmutable|null $responded_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
#[Fillable(['contact_id', 'name', 'is_extra', 'status', 'responded_at'])]
class Guest extends Model
{
    /** @use HasFactory<GuestFactory> */
    use HasFactory;

    protected $attributes = [
        'status' => 'pending',
        'is_extra' => false,
    ];

    protected function casts(): array
    {
        return [
            'status' => GuestStatus::class,
            'is_extra' => 'boolean',
            'responded_at' => 'datetime',
        ];
    }

    public function displayName(): string
    {
        if (filled($this->name)) {
            return (string) $this->name;
        }

        return 'Guest of '.$this->invitation->name;
    }

    /**
     * @return BelongsTo<Invitation, $this>
     */
    public function invitation(): BelongsTo
    {
        return $this->belongsTo(Invitation::class);
    }

    /**
     * @return BelongsTo<Contact, $this>
     */
    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }

    /**
     * @return HasMany<GuestAnswer, $this>
     */
    public function answers(): HasMany
    {
        return $this->hasMany(GuestAnswer::class);
    }
}
