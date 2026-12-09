<?php

namespace App\Models;

use App\Enums\DeliveryChannel;
use App\Enums\DeliveryKind;
use App\Enums\DeliveryStatus;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A record that an invitation or reminder went (or failed to go) to one contact.
 *
 * @property int $id
 * @property int $invitation_id
 * @property int|null $contact_id
 * @property DeliveryKind $kind
 * @property DeliveryChannel $channel
 * @property DeliveryStatus $status
 * @property string|null $error
 * @property CarbonImmutable|null $created_at
 */
#[Fillable(['contact_id', 'kind', 'channel', 'status', 'error'])]
class Delivery extends Model
{
    public const UPDATED_AT = null;

    protected function casts(): array
    {
        return [
            'kind' => DeliveryKind::class,
            'channel' => DeliveryChannel::class,
            'status' => DeliveryStatus::class,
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
     * @return BelongsTo<Contact, $this>
     */
    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }
}
