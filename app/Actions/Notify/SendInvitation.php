<?php

namespace App\Actions\Notify;

use App\Enums\DeliveryKind;
use App\Enums\EventState;
use App\Enums\GuestStatus;
use App\Models\Contact;
use App\Models\Invitation;
use App\Notifications\Channels\TwilioChannel;
use App\Notifications\GuestInvitation;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Notification;
use InvalidArgumentException;

/**
 * Sends an invitation, or a reminder, to the people on it who can be reached: each named
 * guest's contact, by email if they have one and by text if they have a phone number.
 */
class SendInvitation
{
    /**
     * The contacts this would go to. Reminders skip anyone who has already replied.
     *
     * @return Collection<int, Contact>
     */
    public function recipients(Invitation $invitation, DeliveryKind $kind): Collection
    {
        $invitation->loadMissing('guests.contact');
        $contacts = [];

        foreach ($invitation->guests as $guest) {
            $contact = $guest->contact;

            if ($guest->is_extra || $contact === null) {
                continue;
            }

            if ($kind === DeliveryKind::Reminder && $guest->status !== GuestStatus::Pending) {
                continue;
            }

            if ($contact->canReceiveEmail() || ($contact->canReceiveSms() && TwilioChannel::enabled())) {
                $contacts[$contact->id] = $contact;
            }
        }

        return collect(array_values($contacts));
    }

    /**
     * How many emails and texts sending to these invitations would use.
     *
     * @param  iterable<Invitation>  $invitations
     * @return array{invitations: int, emails: int, texts: int, unreachable: int}
     */
    public function preview(iterable $invitations, DeliveryKind $kind): array
    {
        $totals = ['invitations' => 0, 'emails' => 0, 'texts' => 0, 'unreachable' => 0];

        foreach ($invitations as $invitation) {
            $recipients = $this->recipients($invitation, $kind);

            if ($recipients->isEmpty()) {
                $totals['unreachable']++;

                continue;
            }

            $totals['invitations']++;
            $totals['emails'] += $recipients->filter->canReceiveEmail()->count();
            $totals['texts'] += TwilioChannel::enabled() ? $recipients->filter->canReceiveSms()->count() : 0;
        }

        return $totals;
    }

    /**
     * Queue the notification and stamp the invitation. Returns how many people it went to.
     */
    public function handle(Invitation $invitation, DeliveryKind $kind = DeliveryKind::Invitation): int
    {
        if ($invitation->event->state !== EventState::Published) {
            throw new InvalidArgumentException('Only published events can send invitations.');
        }

        $recipients = $this->recipients($invitation, $kind);

        if ($recipients->isEmpty()) {
            return 0;
        }

        Notification::send($recipients, new GuestInvitation($invitation, $kind));

        $invitation->forceFill($kind === DeliveryKind::Reminder
            ? ['last_reminded_at' => now()]
            : ['sent_at' => now()])->save();

        return $recipients->count();
    }
}
