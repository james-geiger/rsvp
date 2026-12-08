<?php

use App\Actions\Rsvp\CreateInvitation;
use App\Enums\GuestStatus;
use App\Enums\InvitationStatus;
use App\Models\Contact;
use App\Models\Event;
use App\Models\Guest;
use App\Models\Household;
use App\Models\Invitation;
use App\Models\User;

test('new events get a public token and the default response options', function () {
    $event = Event::factory()->create();

    expect($event->public_token)->toHaveLength(24)
        ->and($event->offeredStatuses())->toBe([GuestStatus::Attending, GuestStatus::Maybe, GuestStatus::Declined])
        ->and($event->labelFor(GuestStatus::Declined))->toBe("Can't go");
});

test('hosts can limit and relabel response options', function () {
    $event = Event::factory()->responseOptions([
        'attending' => 'Count me in',
        'declined' => 'Sadly no',
    ])->create();

    expect($event->offeredStatuses())->toBe([GuestStatus::Attending, GuestStatus::Declined])
        ->and($event->offers(GuestStatus::Maybe))->toBeFalse()
        ->and($event->labelFor(GuestStatus::Attending))->toBe('Count me in')
        ->and($event->labelFor(GuestStatus::Pending))->toBe('No response');
});

test('invitations inherit the event default for extra guests unless overridden', function () {
    $event = Event::factory()->create(['default_extra_guests' => 2]);

    expect(Invitation::factory()->for($event)->create()->extra_guests_allowed)->toBe(2)
        ->and(Invitation::factory()->for($event)->create(['extra_guests_allowed' => 0])->extra_guests_allowed)->toBe(0);
});

test('invitation status is derived from its named guests', function (array $statuses, InvitationStatus $expected) {
    $invitation = Invitation::factory()->create();

    foreach ($statuses as $status) {
        Guest::factory()->for($invitation)->status($status)->create();
    }

    // An extra guest's answer never changes the household's status.
    Guest::factory()->for($invitation)->extra()->status(GuestStatus::Attending)->create();

    expect($invitation->fresh()->status)->toBe($expected);
})->with([
    'nobody answered' => [[GuestStatus::Pending, GuestStatus::Pending], InvitationStatus::NotResponded],
    'some answered' => [[GuestStatus::Attending, GuestStatus::Pending], InvitationStatus::Partial],
    'everyone answered' => [[GuestStatus::Attending, GuestStatus::Declined], InvitationStatus::Complete],
]);

test('status counts include every status and count extra guests', function () {
    $event = Event::factory()->create();
    $invitation = Invitation::factory()->for($event)->create();
    Guest::factory()->for($invitation)->status(GuestStatus::Attending)->count(2)->create();
    Guest::factory()->for($invitation)->extra()->status(GuestStatus::Attending)->create();
    Guest::factory()->for(Invitation::factory()->for($event))->create();
    Guest::factory()->status(GuestStatus::Attending)->create(); // another event

    expect($event->statusCounts())->toBe([
        'pending' => 1,
        'attending' => 3,
        'maybe' => 0,
        'declined' => 0,
    ]);
});

test('a household invitation creates one guest per contact', function () {
    $host = User::factory()->create();
    $event = Event::factory()->for($host, 'host')->create();
    $household = Household::factory()->for($host, 'owner')->create(['name' => 'The Smiths']);
    $household->contacts()->attach(Contact::factory()->for($host, 'owner')->count(3)->create());

    $invitation = app(CreateInvitation::class)->forHousehold($event, $household, extraGuestsAllowed: 1);

    expect($invitation->name)->toBe('The Smiths')
        ->and($invitation->household_id)->toBe($household->id)
        ->and($invitation->extra_guests_allowed)->toBe(1)
        ->and($invitation->guests)->toHaveCount(3)
        ->and($invitation->guests->pluck('contact_id')->sort()->values()->all())
        ->toBe($household->contacts->pluck('id')->sort()->values()->all());
});

test('one-off guests can be invited by name', function () {
    $event = Event::factory()->create();

    $invitation = app(CreateInvitation::class)->handle($event, 'Priya Patel', ['  Priya Patel ']);

    expect($invitation->guests->sole()->name)->toBe('Priya Patel');
});

test('hosts cannot invite another host\'s contacts', function () {
    $event = Event::factory()->create();
    $stranger = Contact::factory()->create();

    app(CreateInvitation::class)->handle($event, 'Nope', [$stranger]);
})->throws(InvalidArgumentException::class);

test('statuses turned off after guests chose them are still reported to the host', function () {
    $event = Event::factory()->responseOptions(['attending' => 'Yes', 'declined' => 'No'])->create();

    expect($event->reportedStatuses(['maybe' => 0]))->toBe([GuestStatus::Attending, GuestStatus::Declined, GuestStatus::Pending])
        ->and($event->reportedStatuses(['maybe' => 2]))->toBe([GuestStatus::Attending, GuestStatus::Maybe, GuestStatus::Declined, GuestStatus::Pending]);
});
