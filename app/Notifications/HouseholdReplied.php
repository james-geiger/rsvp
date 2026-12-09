<?php

namespace App\Notifications;

use App\Models\Invitation;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Tells the host, by email, that a household sent or changed its reply.
 */
class HouseholdReplied extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public Invitation $invitation, public ?string $message = null) {}

    /**
     * @return list<string>
     */
    public function via(User $host): array
    {
        return ['mail'];
    }

    public function toMail(User $host): MailMessage
    {
        $invitation = $this->invitation->load('guests');
        $event = $invitation->event;

        $mail = (new MailMessage)
            ->subject(__(':name replied to :title', ['name' => $invitation->name, 'title' => $event->title]))
            ->greeting(__(':name replied', ['name' => self::plain($invitation->name)]))
            ->line(__('Here\'s where they stand for **:title**:', ['title' => $event->title]));

        foreach ($invitation->guests as $guest) {
            $mail->line('- '.self::plain($guest->displayName()).' — **'.$event->labelFor($guest->status).'**');
        }

        if (filled($this->message)) {
            $mail->line(__('They wrote:'))->line('*“'.self::plain((string) $this->message).'”*');
        }

        return $mail
            ->action(__('See your guest list'), route('events.show', $event))
            ->salutation(' ');
    }

    /**
     * Guest-typed text, with Markdown syntax escaped so it can't add links or formatting.
     */
    private static function plain(string $text): string
    {
        return (string) preg_replace('/([\\\\`*_{}\[\]()#+\-.!>|~<])/', '\\\\$1', $text);
    }
}
