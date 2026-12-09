<?php

namespace App\Notifications;

use App\Enums\DeliveryChannel;
use App\Enums\DeliveryKind;
use App\Enums\DeliveryStatus;
use App\Enums\EventState;
use App\Enums\GuestStatus;
use App\Models\Contact;
use App\Models\Invitation;
use App\Notifications\Channels\TwilioChannel;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Str;

/**
 * An invitation, or a reminder to reply, sent to one contact on the invitation by email,
 * text, or both, depending on what the contact has.
 */
class GuestInvitation extends Notification implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [60, 300];

    public function __construct(public Invitation $invitation, public DeliveryKind $kind) {}

    /**
     * @return list<string>
     */
    public function via(Contact $contact): array
    {
        return array_values(array_filter([
            $contact->canReceiveEmail() ? 'mail' : null,
            $contact->canReceiveSms() && TwilioChannel::enabled() ? TwilioChannel::class : null,
        ]));
    }

    /**
     * Checked again when the queued job runs: the host may have cancelled the event, or the
     * guest may have replied, since this was sent.
     */
    public function shouldSend(Contact $contact, string $channel): bool
    {
        $event = $this->invitation->event;

        if ($event->state !== EventState::Published) {
            return false;
        }

        return $this->kind === DeliveryKind::Invitation
            || $this->invitation->guests()->where('contact_id', $contact->id)->where('status', GuestStatus::Pending)->exists();
    }

    public function toMail(Contact $contact): MailMessage
    {
        $event = $this->invitation->event;
        $host = $event->host;
        $start = $event->localStartsAt();
        $place = collect([$event->location_name, $event->location_address])->filter()->join(', ');

        $mail = (new MailMessage)
            ->subject($this->kind === DeliveryKind::Reminder
                ? __('Reminder: please reply to :title', ['title' => $event->title])
                : __('You\'re invited: :title', ['title' => $event->title]))
            ->replyTo($host->email, $host->name)
            ->greeting(__('Hi :name,', ['name' => $this->firstName($contact)]))
            ->line($this->kind === DeliveryKind::Reminder
                ? __(':host is still waiting to hear whether you can make it to **:title**.', ['host' => $host->name, 'title' => $event->title])
                : __(':host has invited you to **:title**.', ['host' => $host->name, 'title' => $event->title]))
            ->line('**'.__('When').':** '.$start->format('l, F j, Y \a\t g:i A T'));

        if ($place !== '') {
            $mail->line('**'.__('Where').':** '.$place);
        }

        if ($this->kind === DeliveryKind::Invitation && $event->description) {
            $mail->line(Str::limit($event->description, 400));
        }

        $mail->action(__('Reply'), $this->invitation->url());

        if ($event->rsvp_deadline) {
            $mail->line(__('Please reply by :date.', ['date' => $event->rsvp_deadline->setTimezone($event->timezone)->format('l, F j')]));
        }

        return $mail
            ->line(__('This link is just for :name — anyone with it can reply for you.', ['name' => $this->invitation->name]))
            ->salutation(__('— :host', ['host' => $host->name]));
    }

    public function toTwilio(Contact $contact): string
    {
        $event = $this->invitation->event;
        $when = $event->localStartsAt()->format('D, M j \a\t g:i A');

        if ($this->kind === DeliveryKind::Reminder) {
            $by = $event->rsvp_deadline ? ' by '.$event->rsvp_deadline->setTimezone($event->timezone)->format('M j') : '';

            return "Reminder from {$event->host->name}: please reply to {$event->title} ({$when}){$by}: {$this->invitation->url()}";
        }

        return "{$this->firstName($contact)}, {$event->host->name} invited you to {$event->title} on {$when}. "
            ."Details & reply: {$this->invitation->url()} Reply STOP to opt out.";
    }

    /**
     * Called by TwilioChannel when Twilio refuses a text for good (bad number, opted out).
     */
    public function smsFailed(Contact $contact, int $code, string $message): void
    {
        $this->record($contact, DeliveryChannel::Sms, DeliveryStatus::Failed, $code === TwilioChannel::ERROR_OPTED_OUT
            ? 'They replied STOP to an earlier text.'
            : Str::limit($message, 250));
    }

    /**
     * Called for each channel that sent successfully (see RecordDelivery).
     */
    public function delivered(Contact $contact, string $channel): void
    {
        $this->record($contact, $channel === 'mail' ? DeliveryChannel::Email : DeliveryChannel::Sms, DeliveryStatus::Sent);
    }

    private function record(Contact $contact, DeliveryChannel $channel, DeliveryStatus $status, ?string $error = null): void
    {
        $this->invitation->deliveries()->create([
            'contact_id' => $contact->id,
            'kind' => $this->kind,
            'channel' => $channel,
            'status' => $status,
            'error' => $error,
        ]);
    }

    private function firstName(Contact $contact): string
    {
        return Str::before(trim($contact->name), ' ') ?: $contact->name;
    }
}
