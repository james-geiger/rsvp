<?php

namespace App\Http\Controllers;

use App\Models\Event;
use App\Models\Invitation;
use Carbon\CarbonImmutable;
use DateTimeZone;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;

class EventCalendarController extends Controller
{
    /**
     * From the shared link: only when the event's details are public (or for the host).
     */
    public function event(Request $request, Event $event): Response
    {
        abort_unless($event->isVisibleTo($request->user()), 404);
        abort_unless($event->showsDetailsPublicly() || $request->user()?->id === $event->user_id, 404);

        return $this->calendar($request, $event, $event->publicUrl());
    }

    /**
     * From a private invitation, which always shows the details.
     */
    public function invitation(Request $request, Invitation $invitation): Response
    {
        $event = $invitation->event;
        abort_unless($event->isVisibleTo($request->user()), 404);

        return $this->calendar($request, $event, $invitation->url());
    }

    private function calendar(Request $request, Event $event, string $url): Response
    {
        $stamp = fn (CarbonImmutable $time) => $time->utc()->format('Ymd\THis\Z');
        $local = fn (CarbonImmutable $time) => $time->setTimezone($event->timezone)->format('Ymd\THis');
        $tzid = 'TZID='.$event->timezone;
        $location = collect([$event->location_name, $event->location_address])->filter()->join(', ');

        $lines = [
            'BEGIN:VCALENDAR',
            'VERSION:2.0',
            'PRODID:-//'.self::escape(config('app.name')).'//RSVP//EN',
            'CALSCALE:GREGORIAN',
            'METHOD:PUBLISH',
            ...self::timezone($event->timezone, $event->starts_at, $event->effectiveEndsAt()),
            'BEGIN:VEVENT',
            'UID:event-'.$event->public_token.'@'.$request->getHost(),
            'DTSTAMP:'.$stamp(CarbonImmutable::now()),
            'DTSTART;'.$tzid.':'.$local($event->starts_at),
            'DTEND;'.$tzid.':'.$local($event->effectiveEndsAt()),
            'SUMMARY:'.self::escape($event->title),
            'URL:'.$url,
        ];

        if ($location !== '') {
            $lines[] = 'LOCATION:'.self::escape($location);
        }

        if ($event->description) {
            $lines[] = 'DESCRIPTION:'.self::escape($event->description);
        }

        $lines[] = 'STATUS:'.($event->state->value === 'cancelled' ? 'CANCELLED' : 'CONFIRMED');
        $lines[] = 'END:VEVENT';
        $lines[] = 'END:VCALENDAR';

        $body = implode("\r\n", array_map(self::fold(...), $lines))."\r\n";

        return response($body, 200, [
            'Content-Type' => 'text/calendar; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="'.(Str::slug($event->title) ?: 'event').'.ics"',
        ]);
    }

    /**
     * A VTIMEZONE (RFC 5545 §3.6.5) for the event's zone, so calendars show the event in the
     * host's stated zone. Lists the zone's actual offset changes around the event, from PHP's
     * tz database, rather than a recurrence rule.
     *
     * @return list<string>
     */
    private static function timezone(string $name, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $transitions = (new DateTimeZone($name))->getTransitions(
            $from->subYear()->getTimestamp(),
            $to->addYear()->getTimestamp(),
        );

        // The first entry is the zone's state at the start of the range, not a change.
        $initial = array_shift($transitions);
        $offset = fn (int $seconds) => ($seconds < 0 ? '-' : '+').gmdate('Hi', abs($seconds));
        $lines = ['BEGIN:VTIMEZONE', 'TZID:'.$name];

        if ($transitions === []) {
            return [
                ...$lines,
                'BEGIN:STANDARD',
                'DTSTART:19700101T000000',
                'TZOFFSETFROM:'.$offset($initial['offset']),
                'TZOFFSETTO:'.$offset($initial['offset']),
                'TZNAME:'.$initial['abbr'],
                'END:STANDARD',
                'END:VTIMEZONE',
            ];
        }

        $previous = $initial['offset'];

        foreach ($transitions as $transition) {
            $kind = $transition['isdst'] ? 'DAYLIGHT' : 'STANDARD';
            array_push(
                $lines,
                'BEGIN:'.$kind,
                // The onset is written in the local time in effect just before the change.
                'DTSTART:'.gmdate('Ymd\THis', $transition['ts'] + $previous),
                'TZOFFSETFROM:'.$offset($previous),
                'TZOFFSETTO:'.$offset($transition['offset']),
                'TZNAME:'.$transition['abbr'],
                'END:'.$kind,
            );
            $previous = $transition['offset'];
        }

        $lines[] = 'END:VTIMEZONE';

        return $lines;
    }

    /**
     * Escape text values per RFC 5545 §3.3.11.
     */
    private static function escape(string $value): string
    {
        return str_replace(['\\', ';', ',', "\r\n", "\n", "\r"], ['\\\\', '\;', '\,', '\n', '\n', '\n'], $value);
    }

    /**
     * Fold lines longer than 75 octets (RFC 5545 §3.1) without splitting UTF-8 characters.
     */
    private static function fold(string $line): string
    {
        $out = '';
        $current = '';

        foreach (mb_str_split($line) as $char) {
            if (strlen($current.$char) > 75) {
                $out .= $current."\r\n";
                $current = ' ';
            }

            $current .= $char;
        }

        return $out.$current;
    }
}
