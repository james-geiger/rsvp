<?php

namespace App\Notifications\Channels;

use App\Models\Contact;
use Illuminate\Http\Client\RequestException;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Http;

/**
 * Sends a text through Twilio's Messages API.
 *
 * The notification provides toTwilio($notifiable): string. Returns the message SID on
 * success and false on a permanent failure (which the notification is told about through
 * smsFailed()). Rate limits and Twilio outages throw, so the queued job retries.
 */
class TwilioChannel
{
    /** Twilio: the recipient replied STOP. */
    public const ERROR_OPTED_OUT = 21610;

    public static function enabled(): bool
    {
        $config = config('services.twilio');

        return filled($config['sid'] ?? null)
            && filled($config['token'] ?? null)
            && (filled($config['from'] ?? null) || filled($config['messaging_service_sid'] ?? null));
    }

    /**
     * @throws RequestException
     */
    public function send(object $notifiable, Notification $notification): string|false|null
    {
        $to = method_exists($notifiable, 'routeNotificationFor') ? $notifiable->routeNotificationFor('twilio', $notification) : null;

        if (! self::enabled() || blank($to) || ! method_exists($notification, 'toTwilio')) {
            return null;
        }

        $config = config('services.twilio');

        $response = Http::asForm()
            ->withBasicAuth($config['sid'], $config['token'])
            ->timeout(15)
            ->post("https://api.twilio.com/2010-04-01/Accounts/{$config['sid']}/Messages.json", array_filter([
                'To' => $to,
                'Body' => $notification->toTwilio($notifiable),
                'MessagingServiceSid' => $config['messaging_service_sid'] ?? null,
                'From' => filled($config['messaging_service_sid'] ?? null) ? null : $config['from'],
            ]));

        if ($response->successful()) {
            return (string) $response->json('sid');
        }

        if ($response->serverError() || $response->status() === 429) {
            $response->throw();
        }

        $code = (int) $response->json('code');

        if ($code === self::ERROR_OPTED_OUT && $notifiable instanceof Contact) {
            $notifiable->forceFill(['sms_opted_out_at' => now()])->save();
        }

        if (method_exists($notification, 'smsFailed')) {
            $notification->smsFailed($notifiable, $code, (string) ($response->json('message') ?? 'Twilio error '.$response->status()));
        }

        return false;
    }
}
