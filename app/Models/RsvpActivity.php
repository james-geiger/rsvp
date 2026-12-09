<?php

namespace App\Models;

use App\Enums\GuestStatus;
use App\Enums\RsvpActor;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An append-only log entry: a status change and/or a message for the host.
 *
 * @property int $id
 * @property int $invitation_id
 * @property int|null $guest_id
 * @property RsvpActor $actor
 * @property GuestStatus|null $from_status
 * @property GuestStatus|null $to_status
 * @property string|null $message
 * @property CarbonImmutable|null $created_at
 */
#[Fillable(['guest_id', 'actor', 'from_status', 'to_status', 'message'])]
class RsvpActivity extends Model
{
    public const UPDATED_AT = null;

    protected function casts(): array
    {
        return [
            'actor' => RsvpActor::class,
            'from_status' => GuestStatus::class,
            'to_status' => GuestStatus::class,
        ];
    }

    /**
     * @return BelongsTo<Invitation, $this>
     */
    public function invitation(): BelongsTo
    {
        return $this->belongsTo(Invitation::class);
    }

    /**
     * @return BelongsTo<Guest, $this>
     */
    public function guest(): BelongsTo
    {
        return $this->belongsTo(Guest::class);
    }
}
