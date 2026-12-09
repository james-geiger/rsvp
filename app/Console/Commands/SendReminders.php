<?php

namespace App\Console\Commands;

use App\Actions\Notify\SendInvitation;
use App\Enums\DeliveryKind;
use App\Enums\EventState;
use App\Enums\GuestStatus;
use App\Models\Event;
use App\Models\Invitation;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;

/**
 * Once per invitation, reminds people who haven't replied when an event's reply-by date is
 * close. Invitations sent less than a day ago, and ones already reminded (automatically or
 * by the host), are skipped.
 */
#[Signature('rsvp:send-reminders')]
#[Description('Remind households that haven\'t replied, a few days before the reply-by date')]
class SendReminders extends Command
{
    public function handle(SendInvitation $send): int
    {
        $days = (int) config('rsvp.reminder_days_before');
        $households = 0;

        Event::query()
            ->where('state', EventState::Published)
            ->whereNotNull('rsvp_deadline')
            ->whereBetween('rsvp_deadline', [now(), now()->addDays($days)])
            ->each(function (Event $event) use ($send, &$households): void {
                $event->invitations()
                    ->with('guests.contact')
                    ->whereNotNull('sent_at')
                    ->where('sent_at', '<', now()->subDay())
                    ->whereNull('last_reminded_at')
                    ->whereHas('guests', fn (Builder $g) => $g->where('is_extra', false)->where('status', GuestStatus::Pending))
                    ->each(function (Invitation $invitation) use ($send, $event, &$households): void {
                        $households += $send->handle($invitation->setRelation('event', $event), DeliveryKind::Reminder) > 0 ? 1 : 0;
                    });
            });

        $this->info("Reminded {$households} ".str('household')->plural($households).'.');

        return self::SUCCESS;
    }
}
