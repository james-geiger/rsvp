<?php

namespace App\Models;

use App\Enums\GuestStatus;
use App\Enums\InvitationStatus;
use Carbon\CarbonImmutable;
use Database\Factories\InvitationFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Prunable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Str;

/**
 * The unit a host invites: one household (or individual) with its guests.
 *
 * @property int $id
 * @property int $event_id
 * @property int|null $household_id
 * @property string $name
 * @property string $token
 * @property int|null $extra_guests_allowed null = unlimited (up to MAX_EXTRA_GUESTS)
 * @property bool $self_registered
 * @property CarbonImmutable|null $sent_at
 * @property CarbonImmutable|null $opened_at
 * @property CarbonImmutable|null $last_reminded_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read InvitationStatus $status
 */
#[Fillable(['household_id', 'name', 'extra_guests_allowed', 'self_registered', 'sent_at', 'opened_at', 'last_reminded_at'])]
class Invitation extends Model
{
    /** @use HasFactory<InvitationFactory> */
    use HasFactory, Prunable;

    /**
     * The most extra guests one invitation can add, even when the host allows unlimited.
     */
    public const MAX_EXTRA_GUESTS = 50;

    /**
     * People who signed themselves up for an open event and never sent a reply.
     *
     * @return Builder<self>
     */
    public function prunable(): Builder
    {
        return self::query()
            ->where('self_registered', true)
            ->where('created_at', '<', now()->subDay())
            ->whereDoesntHave('guests', fn (Builder $guests) => $guests->whereNotNull('responded_at'));
    }

    protected static function booted(): void
    {
        static::creating(function (Invitation $invitation): void {
            $invitation->token ??= Str::random(24);

            if (! array_key_exists('extra_guests_allowed', $invitation->getAttributes())) {
                $invitation->extra_guests_allowed = $invitation->event->default_extra_guests;
            }
        });
    }

    protected function casts(): array
    {
        return [
            'extra_guests_allowed' => 'integer',
            'self_registered' => 'boolean',
            'sent_at' => 'datetime',
            'opened_at' => 'datetime',
            'last_reminded_at' => 'datetime',
        ];
    }

    /**
     * Whether the household has responded, judged by its named (non-extra) guests.
     *
     * @return Attribute<InvitationStatus, never>
     */
    protected function status(): Attribute
    {
        return Attribute::get(fn (): InvitationStatus => $this->deriveStatus());
    }

    private function deriveStatus(): InvitationStatus
    {
        $named = $this->guests->where('is_extra', false);
        $pending = $named->where('status', GuestStatus::Pending)->count();

        return match (true) {
            $named->isEmpty(), $pending === $named->count() => InvitationStatus::NotResponded,
            $pending === 0 => InvitationStatus::Complete,
            default => InvitationStatus::Partial,
        };
    }

    /**
     * This household's private RSVP link.
     */
    public function url(): string
    {
        return route('rsvp.invitation', $this);
    }

    public function allowsUnlimitedExtraGuests(): bool
    {
        return $this->extra_guests_allowed === null;
    }

    /**
     * How many extra guests this invitation may have in total.
     */
    public function extraGuestCap(): int
    {
        return $this->extra_guests_allowed ?? self::MAX_EXTRA_GUESTS;
    }

    public function extraGuestsRemaining(): int
    {
        return max(0, $this->extraGuestCap() - $this->guests->where('is_extra', true)->count());
    }

    /**
     * @return BelongsTo<Event, $this>
     */
    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }

    /**
     * @return BelongsTo<Household, $this>
     */
    public function household(): BelongsTo
    {
        return $this->belongsTo(Household::class);
    }

    /**
     * @return HasMany<Guest, $this>
     */
    public function guests(): HasMany
    {
        return $this->hasMany(Guest::class)->orderBy('is_extra')->orderBy('id');
    }

    /**
     * The most recent message the household left for the host.
     *
     * @return HasOne<RsvpActivity, $this>
     */
    public function latestMessage(): HasOne
    {
        return $this->hasOne(RsvpActivity::class)->ofMany(
            ['id' => 'max'],
            fn (Builder $query) => $query->whereNotNull('message')->where('actor', 'guest'),
        );
    }

    /**
     * Invitation and reminder sends, newest first.
     *
     * @return HasMany<Delivery, $this>
     */
    public function deliveries(): HasMany
    {
        return $this->hasMany(Delivery::class)->latest('id');
    }

    /**
     * @return HasMany<RsvpActivity, $this>
     */
    public function activities(): HasMany
    {
        return $this->hasMany(RsvpActivity::class)->latest('id');
    }
}
