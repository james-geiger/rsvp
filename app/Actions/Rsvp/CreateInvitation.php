<?php

namespace App\Actions\Rsvp;

use App\Models\Contact;
use App\Models\Event;
use App\Models\Household;
use App\Models\Invitation;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class CreateInvitation
{
    /**
     * Invite a saved household: one guest per contact in it.
     */
    public function forHousehold(Event $event, Household $household, int|null|false $extraGuestsAllowed = false): Invitation
    {
        return $this->handle(
            $event,
            $household->name,
            $household->contacts()->orderBy('name')->get()->all(),
            $extraGuestsAllowed,
            $household,
        );
    }

    /**
     * @param  array<int, Contact|string>  $guests  Address-book contacts, or plain names for one-off guests.
     * @param  int|null|false  $extraGuestsAllowed  a number, null for unlimited, or false for the event's default
     */
    public function handle(
        Event $event,
        string $name,
        array $guests,
        int|null|false $extraGuestsAllowed = false,
        ?Household $household = null,
        bool $selfRegistered = false,
    ): Invitation {
        if ($guests === []) {
            throw new InvalidArgumentException('An invitation needs at least one guest.');
        }

        foreach ($guests as $guest) {
            if ($guest instanceof Contact && $guest->user_id !== $event->user_id) {
                throw new InvalidArgumentException('Contacts must belong to the event host.');
            }
        }

        if ($household !== null && $household->user_id !== $event->user_id) {
            throw new InvalidArgumentException('Household must belong to the event host.');
        }

        return DB::transaction(function () use ($event, $name, $guests, $extraGuestsAllowed, $household, $selfRegistered): Invitation {
            $attributes = ['name' => $name, 'household_id' => $household?->id, 'self_registered' => $selfRegistered];

            if ($extraGuestsAllowed !== false) {
                $attributes['extra_guests_allowed'] = $extraGuestsAllowed;
            }

            $invitation = $event->invitations()->make($attributes);
            $invitation->setRelation('event', $event);
            $invitation->save();

            foreach ($guests as $guest) {
                $invitation->guests()->create($guest instanceof Contact
                    ? ['contact_id' => $guest->id, 'name' => $guest->name]
                    : ['name' => trim($guest)]);
            }

            return $invitation->load('guests');
        });
    }
}
