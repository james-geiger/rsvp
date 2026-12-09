<?php

namespace App\Actions\Rsvp;

use App\Models\Event;
use App\Models\Invitation;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * Fallback for guests who only have the shared event link.
 *
 * Matches an exact (case- and whitespace-insensitive) full name of a named guest, or the
 * invitation's own name, within one event only. Callers should proceed only when exactly
 * one invitation comes back.
 */
class FindInvitationsByName
{
    /**
     * @return Collection<int, Invitation>
     */
    public function handle(Event $event, string $name): Collection
    {
        $needle = mb_strtolower((string) preg_replace('/\s+/u', ' ', trim($name)));

        if (mb_strlen($needle) < 3) {
            return new Collection;
        }

        return $event->invitations()
            ->where(function (Builder $query) use ($needle): void {
                $query->whereRaw('lower(trim(name)) = ?', [$needle])
                    ->orWhereHas('guests', fn (Builder $guests) => $guests
                        ->where('is_extra', false)
                        ->whereRaw('lower(trim(name)) = ?', [$needle]));
            })
            ->limit(2)
            ->get();
    }
}
