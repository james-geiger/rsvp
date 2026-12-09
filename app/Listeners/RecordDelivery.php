<?php

namespace App\Listeners;

use App\Models\Contact;
use App\Notifications\GuestInvitation;
use Illuminate\Notifications\Events\NotificationSent;

/**
 * Logs each invitation or reminder that a channel actually sent. Permanent text failures
 * are logged by the notification itself (TwilioChannel returns false for those).
 */
class RecordDelivery
{
    public function handle(NotificationSent $event): void
    {
        if ($event->notification instanceof GuestInvitation
            && $event->notifiable instanceof Contact
            && $event->response !== false
            && $event->response !== null) {
            $event->notification->delivered($event->notifiable, $event->channel);
        }
    }
}
