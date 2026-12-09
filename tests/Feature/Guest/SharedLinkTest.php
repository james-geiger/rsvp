<?php

use App\Models\Event;
use App\Models\Guest;
use App\Models\Invitation;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Livewire;

beforeEach(function () {
    $this->seed();
    $this->event = Event::sole();
});

test('the shared link shows the event and asks for a name', function () {
    $this->get($this->event->publicUrl())
        ->assertOk()
        ->assertSee(['Summer Garden Party', 'Find your invitation'])
        ->assertDontSee('Jane Smith'); // no guest names leak
});

test('an exact name sends the guest to their private invitation', function () {
    Livewire::test('pages::rsvp.event', ['event' => $this->event])
        ->set('name', '  jane   smith ')
        ->call('find')
        ->assertRedirect(Invitation::firstWhere('name', 'The Smiths')->url());
});

test('unknown and ambiguous names are not resolved', function () {
    Guest::factory()->for(Invitation::factory()->for($this->event)->create(['name' => 'Other Janes']))->create(['name' => 'Jane Smith']);

    Livewire::test('pages::rsvp.event', ['event' => $this->event])
        ->set('name', 'Nobody Here')->call('find')->assertHasErrors('name')->assertNoRedirect()
        ->set('name', 'Jane Smith')->call('find')->assertHasErrors('name')->assertSee('More than one invitation')->assertNoRedirect();
});

test('name lookups are rate limited', function () {
    $page = Livewire::test('pages::rsvp.event', ['event' => $this->event]);

    foreach (range(1, 10) as $i) {
        $page->set('name', "Wrong Name $i")->call('find');
    }

    $page->set('name', 'Jane Smith')->call('find')->assertHasErrors('name')->assertSee('Too many tries')->assertNoRedirect();

    RateLimiter::clear('rsvp-lookup:'.$this->event->id.':127.0.0.1');
});

test('the calendar file is valid, escaped and folded', function () {
    $this->event->update([
        'title' => 'Dinner; drinks, and dessert',
        'description' => str_repeat('A long line about the evening. ', 6)."\nSecond line",
    ]);

    $ics = $this->get($this->event->calendarUrl())
        ->assertOk()
        ->assertHeader('Content-Type', 'text/calendar; charset=utf-8')
        ->getContent();

    $lines = explode("\r\n", rtrim($ics, "\r\n"));
    $unfolded = str_replace("\r\n ", '', $ics);

    expect($lines[0])->toBe('BEGIN:VCALENDAR')
        ->and(end($lines))->toBe('END:VCALENDAR')
        ->and(collect($lines)->every(fn ($l) => strlen($l) <= 75))->toBeTrue()
        ->and($unfolded)->toContain('SUMMARY:Dinner\; drinks\, and dessert')
        ->and($unfolded)->toContain('\nSecond line')
        ->and($unfolded)->toContain('DTSTART;TZID=America/Chicago:'.$this->event->localStartsAt()->format('Ymd\THis'))
        ->and($unfolded)->toContain("BEGIN:VTIMEZONE\r\nTZID:America/Chicago")
        ->and($unfolded)->toContain('TZOFFSETTO:-0500')
        ->and($unfolded)->toContain('TZOFFSETTO:-0600');
});

test('google calendar links use the event\'s own time zone', function () {
    $url = $this->event->googleCalendarUrl($this->event->publicUrl());
    parse_str(parse_url($url, PHP_URL_QUERY), $query);

    expect($query['ctz'])->toBe('America/Chicago')
        ->and($query['dates'])->toStartWith($this->event->localStartsAt()->format('Ymd\THis').'/')
        ->and($query['dates'])->not->toContain('Z');
});
