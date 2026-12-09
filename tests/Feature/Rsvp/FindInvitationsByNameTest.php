<?php

use App\Actions\Rsvp\FindInvitationsByName;
use App\Models\Event;
use App\Models\Guest;
use App\Models\Invitation;

function lookup(Event $event, string $name)
{
    return app(FindInvitationsByName::class)->handle($event, $name);
}

test('matches a guest name exactly, ignoring case and spacing', function () {
    $event = Event::factory()->create();
    $invitation = Invitation::factory()->for($event)->create(['name' => 'The Smiths']);
    Guest::factory()->for($invitation)->create(['name' => 'Jane Smith']);

    expect(lookup($event, '  jane   SMITH ')->sole()->id)->toBe($invitation->id)
        ->and(lookup($event, 'the smiths')->sole()->id)->toBe($invitation->id)
        ->and(lookup($event, 'Jane'))->toBeEmpty()
        ->and(lookup($event, 'Ja'))->toBeEmpty();
});

test('never returns invitations from another event', function () {
    $event = Event::factory()->create();
    Guest::factory()->for(Invitation::factory())->create(['name' => 'Jane Smith']);

    expect(lookup($event, 'Jane Smith'))->toBeEmpty();
});

test('ignores extra guests and reports ambiguity', function () {
    $event = Event::factory()->create();
    Guest::factory()->for(Invitation::factory()->for($event))->extra()->create(['name' => 'Sam Lee']);
    Guest::factory()->for(Invitation::factory()->for($event))->create(['name' => 'Alex Kim']);
    Guest::factory()->for(Invitation::factory()->for($event))->create(['name' => 'Alex Kim']);

    expect(lookup($event, 'Sam Lee'))->toBeEmpty()
        ->and(lookup($event, 'Alex Kim'))->toHaveCount(2);
});
