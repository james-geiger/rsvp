<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\ContactFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Notifications\Notifiable;

/**
 * An entry in a host's address book.
 *
 * @property int $id
 * @property int $user_id
 * @property int|null $household_id
 * @property string $name
 * @property string|null $email
 * @property string|null $phone E.164
 * @property CarbonImmutable|null $sms_opted_out_at
 * @property string|null $notes
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
#[Fillable(['name', 'email', 'phone', 'notes'])]
class Contact extends Model
{
    /** @use HasFactory<ContactFactory> */
    use HasFactory, Notifiable;

    protected function casts(): array
    {
        return ['sms_opted_out_at' => 'datetime'];
    }

    public function canReceiveEmail(): bool
    {
        return filled($this->email);
    }

    public function canReceiveSms(): bool
    {
        return filled($this->phone) && $this->sms_opted_out_at === null;
    }

    public function routeNotificationForMail(): ?string
    {
        return $this->email;
    }

    public function routeNotificationForTwilio(): ?string
    {
        return $this->canReceiveSms() ? $this->phone : null;
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * The one household this contact belongs to, if any. Set household_id directly, after
     * checking the household belongs to the same host; it is not mass assignable.
     *
     * @return BelongsTo<Household, $this>
     */
    public function household(): BelongsTo
    {
        return $this->belongsTo(Household::class);
    }
}
