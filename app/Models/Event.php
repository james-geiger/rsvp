<?php

namespace App\Models;

use App\Enums\EventAccess;
use App\Enums\EventState;
use App\Enums\GuestStatus;
use Carbon\CarbonImmutable;
use Database\Factories\EventFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * @property int $id
 * @property string $ulid
 * @property int $user_id
 * @property string $title
 * @property string|null $description
 * @property CarbonImmutable $starts_at
 * @property CarbonImmutable|null $ends_at
 * @property string $timezone
 * @property string|null $location_name
 * @property string|null $location_address
 * @property string|null $cover_image_path
 * @property string|null $theme
 * @property EventState $state
 * @property EventAccess $access
 * @property bool $details_public
 * @property CarbonImmutable|null $rsvp_deadline
 * @property list<array{status: string, label: string}> $response_options
 * @property int|null $default_extra_guests null = unlimited
 * @property bool $show_guest_list
 * @property string $public_token
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
#[Fillable([
    'title', 'description', 'starts_at', 'ends_at', 'timezone', 'location_name',
    'location_address', 'cover_image_path', 'theme', 'state', 'access', 'details_public', 'rsvp_deadline',
    'response_options', 'default_extra_guests', 'show_guest_list',
])]
class Event extends Model
{
    /** @use HasFactory<EventFactory> */
    use HasFactory, HasUlids;

    /**
     * The ulid column is generated on create; the numeric id stays the primary key.
     *
     * @return list<string>
     */
    public function uniqueIds(): array
    {
        return ['ulid'];
    }

    /**
     * Host pages are addressed by ulid, never by the sequential id.
     */
    public function getRouteKeyName(): string
    {
        return 'ulid';
    }

    protected $attributes = [
        'state' => 'draft',
        'access' => 'invite_only',
        'details_public' => true,
        'timezone' => 'UTC',
        'default_extra_guests' => 0,
        'show_guest_list' => false,
    ];

    protected static function booted(): void
    {
        static::creating(function (Event $event): void {
            $event->public_token ??= Str::random(24);

            if (empty($event->response_options)) {
                $event->response_options = self::defaultResponseOptions();
            }
        });
    }

    protected function casts(): array
    {
        return [
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'rsvp_deadline' => 'datetime',
            'state' => EventState::class,
            'access' => EventAccess::class,
            'details_public' => 'boolean',
            'response_options' => 'array',
            'default_extra_guests' => 'integer',
            'show_guest_list' => 'boolean',
        ];
    }

    /**
     * @return list<array{status: string, label: string}>
     */
    public static function defaultResponseOptions(): array
    {
        return array_map(
            fn (GuestStatus $status) => ['status' => $status->value, 'label' => $status->defaultLabel()],
            GuestStatus::offerable(),
        );
    }

    /**
     * The statuses guests may choose for this event, in display order.
     *
     * @return list<GuestStatus>
     */
    public function offeredStatuses(): array
    {
        return array_values(array_filter(array_map(
            fn (array $option) => GuestStatus::tryFrom($option['status']),
            $this->response_options,
        )));
    }

    /**
     * Statuses to report to the host: everything offered, any status guests chose before an
     * option was turned off, and "no response" last.
     *
     * @param  array<string, int>  $counts  as returned by statusCounts()
     * @return list<GuestStatus>
     */
    public function reportedStatuses(array $counts): array
    {
        return array_values(array_filter(
            [...GuestStatus::offerable(), GuestStatus::Pending],
            fn (GuestStatus $status) => $status === GuestStatus::Pending
                || $this->offers($status)
                || ($counts[$status->value] ?? 0) > 0,
        ));
    }

    public function offers(GuestStatus $status): bool
    {
        return in_array($status, $this->offeredStatuses(), true);
    }

    public function labelFor(GuestStatus $status): string
    {
        foreach ($this->response_options as $option) {
            if ($option['status'] === $status->value && $option['label'] !== '') {
                return $option['label'];
            }
        }

        return $status->defaultLabel();
    }

    public function localStartsAt(): CarbonImmutable
    {
        return $this->starts_at->setTimezone($this->timezone);
    }

    public function localEndsAt(): ?CarbonImmutable
    {
        return $this->ends_at?->setTimezone($this->timezone);
    }

    /**
     * The end time used for calendars: the set end, or two hours after the start.
     */
    public function effectiveEndsAt(): CarbonImmutable
    {
        return $this->ends_at ?? $this->starts_at->addHours(2);
    }

    public function mapUrl(): ?string
    {
        $query = collect([$this->location_name, $this->location_address])->filter()->join(', ');

        return $query === '' ? null : 'https://www.google.com/maps/search/?api=1&query='.rawurlencode($query);
    }

    public function googleCalendarUrl(string $detailsUrl): string
    {
        // Local times plus ctz, so Google shows the event in the host's stated zone.
        $format = fn (CarbonImmutable $time) => $time->setTimezone($this->timezone)->format('Ymd\THis');

        return 'https://calendar.google.com/calendar/render?'.http_build_query([
            'action' => 'TEMPLATE',
            'text' => $this->title,
            'dates' => $format($this->starts_at).'/'.$format($this->effectiveEndsAt()),
            'location' => collect([$this->location_name, $this->location_address])->filter()->join(', '),
            'details' => trim(($this->description ? $this->description."\n\n" : '').$detailsUrl),
            'ctz' => $this->timezone,
        ]);
    }

    public function calendarUrl(): string
    {
        return route('rsvp.calendar', $this);
    }

    /**
     * Guests can see published and cancelled events; only the host can see a draft.
     */
    public function isVisibleTo(?User $user): bool
    {
        return $this->state->isVisibleToGuests() || $user?->id === $this->user_id;
    }

    public function isOpen(): bool
    {
        return $this->access === EventAccess::Open;
    }

    /**
     * Whether the shared link shows the date, place and description. Open events always do;
     * invite-only events can keep them for invitees, who see them on their own invitation.
     */
    public function showsDetailsPublicly(): bool
    {
        return $this->isOpen() || $this->details_public;
    }

    /**
     * Tailwind classes for the placeholder shown when there's no cover photo. Stable per
     * event: the theme column holds the choice, falling back to one picked by id.
     */
    public function coverGradient(): string
    {
        $gradients = [
            'from-rose-400 via-fuchsia-500 to-indigo-500',
            'from-amber-300 via-orange-400 to-rose-500',
            'from-emerald-300 via-teal-400 to-sky-500',
            'from-sky-400 via-indigo-500 to-violet-600',
            'from-lime-300 via-emerald-400 to-teal-600',
        ];

        $index = $this->theme !== null && ctype_digit($this->theme) ? (int) $this->theme : (int) $this->id;

        return $gradients[$index % count($gradients)];
    }

    public function coverUrl(): ?string
    {
        return $this->cover_image_path ? Storage::disk('public')->url($this->cover_image_path) : null;
    }

    /**
     * The shared link anyone can use; guests find their invitation by name.
     */
    public function publicUrl(): string
    {
        return route('rsvp.event', $this);
    }

    public function isAcceptingResponses(): bool
    {
        return $this->state->acceptsResponses()
            && ($this->rsvp_deadline === null || $this->rsvp_deadline->isFuture());
    }

    /**
     * Guest counts for every status, including zeros, from a single grouped query.
     *
     * @return array<string, int>
     */
    public function statusCounts(): array
    {
        $counts = array_fill_keys(array_map(fn (GuestStatus $s) => $s->value, GuestStatus::cases()), 0);

        $rows = $this->guests()
            ->toBase()
            ->reorder()
            ->selectRaw('guests.status as status, count(*) as aggregate')
            ->groupBy('guests.status')
            ->pluck('aggregate', 'status');

        foreach ($rows as $status => $aggregate) {
            $counts[(string) $status] = (int) $aggregate;
        }

        return $counts;
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function host(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * @return HasMany<Invitation, $this>
     */
    public function invitations(): HasMany
    {
        return $this->hasMany(Invitation::class);
    }

    /**
     * @return HasManyThrough<Guest, Invitation, $this>
     */
    public function guests(): HasManyThrough
    {
        return $this->hasManyThrough(Guest::class, Invitation::class);
    }

    /**
     * @return HasMany<EventQuestion, $this>
     */
    public function questions(): HasMany
    {
        return $this->hasMany(EventQuestion::class)->orderBy('position');
    }
}
