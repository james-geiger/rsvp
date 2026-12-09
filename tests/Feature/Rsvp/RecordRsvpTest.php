<?php

use App\Actions\Rsvp\RecordRsvp;
use App\Enums\EventState;
use App\Enums\GuestStatus;
use App\Enums\RsvpActor;
use App\Models\Event;
use App\Models\EventQuestion;
use App\Models\Guest;
use App\Models\Invitation;
use Illuminate\Validation\ValidationException;

function household(array $eventAttributes = [], int $guests = 2, ?int $extras = 0): Invitation
{
    $event = Event::factory()->create($eventAttributes);
    $invitation = Invitation::factory()->for($event)->create(['extra_guests_allowed' => $extras]);
    Guest::factory()->for($invitation)->count($guests)->create();

    return $invitation->load('guests');
}

function rsvp(Invitation $invitation, array $input, RsvpActor $actor = RsvpActor::Guest): Invitation
{
    return app(RecordRsvp::class)->handle($invitation, $input, $actor);
}

function rsvpErrors(Closure $callback): array
{
    try {
        $callback();
    } catch (ValidationException $e) {
        return $e->errors();
    }

    throw new RuntimeException('Expected a validation error.');
}

test('a household answers for each member individually, with an extra guest and a message', function () {
    $invitation = household(extras: 1);
    [$a, $b] = $invitation->guests->all();

    $invitation = rsvp($invitation, [
        'guests' => [
            $a->id => ['status' => 'attending'],
            $b->id => ['status' => 'declined'],
        ],
        'extra_guests' => [['name' => ' Sam Lee ', 'status' => 'attending']],
        'message' => 'See you there!',
    ]);

    expect($invitation->guests->map(fn ($g) => [$g->name, $g->status, $g->is_extra])->all())->toBe([
        [$a->name, GuestStatus::Attending, false],
        [$b->name, GuestStatus::Declined, false],
        ['Sam Lee', GuestStatus::Attending, true],
    ]);
    expect($invitation->guests->every(fn ($g) => $g->responded_at !== null))->toBeTrue();

    $activities = $invitation->activities()->get();
    expect($activities)->toHaveCount(4)
        ->and($activities->first()->message)->toBe('See you there!')
        ->and($activities->whereNotNull('to_status')->pluck('to_status')->all())
        ->toEqualCanonicalizing([GuestStatus::Attending, GuestStatus::Declined, GuestStatus::Attending]);
});

test('unchanged statuses are not logged again', function () {
    $invitation = household(guests: 1);
    $guest = $invitation->guests->sole();

    rsvp($invitation, ['guests' => [$guest->id => ['status' => 'attending']]]);
    rsvp($invitation, ['guests' => [$guest->id => ['status' => 'attending']]]);

    expect($invitation->activities()->count())->toBe(1);
});

test('statuses the event does not offer are rejected', function () {
    $invitation = household(guests: 1);
    $invitation->event->update(['response_options' => [
        ['status' => 'attending', 'label' => 'Yes'],
        ['status' => 'declined', 'label' => 'No'],
    ]]);
    $guest = $invitation->guests->sole();

    $errors = rsvpErrors(fn () => rsvp($invitation->fresh(), ['guests' => [$guest->id => ['status' => 'maybe']]]));

    expect($errors)->toHaveKey("guests.{$guest->id}.status")
        ->and($guest->fresh()->status)->toBe(GuestStatus::Pending);
});

test('only the host can reset a guest to pending', function () {
    $invitation = household(guests: 1);
    $guest = $invitation->guests->sole();
    rsvp($invitation, ['guests' => [$guest->id => ['status' => 'attending']]]);

    expect(rsvpErrors(fn () => rsvp($invitation, ['guests' => [$guest->id => ['status' => 'pending']]])))
        ->toHaveKey("guests.{$guest->id}.status");

    rsvp($invitation, ['guests' => [$guest->id => ['status' => 'pending']]], RsvpActor::Host);

    expect($guest->fresh())
        ->status->toBe(GuestStatus::Pending)
        ->responded_at->toBeNull()
        ->and($invitation->activities()->first()->actor)->toBe(RsvpActor::Host);
});

test('extra guests are capped by the invitation allowance', function () {
    $invitation = household(extras: 1);

    $errors = rsvpErrors(fn () => rsvp($invitation, ['extra_guests' => [
        ['status' => 'attending'],
        ['status' => 'attending'],
    ]]));

    expect($errors)->toHaveKey('extra_guests')
        ->and($invitation->guests()->where('is_extra', true)->count())->toBe(0);
});

test('invitations without an allowance cannot add guests', function () {
    $invitation = household(extras: 0);

    expect(rsvpErrors(fn () => rsvp($invitation, ['extra_guests' => [['status' => 'attending']]])))
        ->toHaveKey('extra_guests');
});

test('an extra guest can be renamed or removed, freeing the slot', function () {
    $invitation = household(guests: 1, extras: 1);
    $invitation = rsvp($invitation, ['extra_guests' => [['name' => 'Sam Lee', 'status' => 'attending']]]);
    $extra = $invitation->guests->firstWhere('is_extra', true);

    $invitation = rsvp($invitation, ['guests' => [$extra->id => ['status' => 'attending', 'name' => 'Sam']]]);
    expect($invitation->guests->firstWhere('is_extra', true)->name)->toBe('Sam');

    $invitation = rsvp($invitation, [
        'guests' => [$extra->id => ['remove' => true]],
        'extra_guests' => [['name' => 'Alex', 'status' => 'maybe']],
    ]);

    expect($invitation->guests->where('is_extra', true)->pluck('name')->all())->toBe(['Alex']);
});

test('named guests cannot be removed and foreign guests are rejected', function () {
    $invitation = household(guests: 1);
    $named = $invitation->guests->sole();
    $foreign = Guest::factory()->create();

    $errors = rsvpErrors(fn () => rsvp($invitation, ['guests' => [
        $named->id => ['remove' => true],
        $foreign->id => ['status' => 'attending'],
    ]]));

    expect($errors)->toHaveKeys(["guests.{$named->id}.remove", "guests.{$foreign->id}"])
        ->and($foreign->fresh()->status)->toBe(GuestStatus::Pending);
});

test('required questions apply only to attending guests', function () {
    $invitation = household();
    $meal = EventQuestion::factory()->for($invitation->event)->select(['Fish', 'Chicken'])->required()->create(['label' => 'Meal']);
    [$a, $b] = $invitation->guests->all();
    $invitation = $invitation->fresh();

    $errors = rsvpErrors(fn () => rsvp($invitation, ['guests' => [
        $a->id => ['status' => 'attending'],
        $b->id => ['status' => 'declined'],
    ]]));
    expect($errors)->toHaveKey("guests.{$a->id}.answers.{$meal->id}")
        ->not->toHaveKey("guests.{$b->id}.answers.{$meal->id}");

    rsvp($invitation, ['guests' => [
        $a->id => ['status' => 'attending', 'answers' => [$meal->id => 'Fish']],
        $b->id => ['status' => 'declined'],
    ]]);

    expect($a->answers()->sole()->value)->toBe('Fish');
});

test('answers are validated against the question type', function () {
    $invitation = household(guests: 1, extras: 1);
    $event = $invitation->event;
    $meal = EventQuestion::factory()->for($event)->select(['Fish'])->create();
    $shuttle = EventQuestion::factory()->for($event)->create(['type' => 'checkbox', 'label' => 'Shuttle?']);
    $guest = $invitation->guests->sole();
    $invitation = $invitation->fresh();

    $errors = rsvpErrors(fn () => rsvp($invitation, ['guests' => [
        $guest->id => ['status' => 'attending', 'answers' => [$meal->id => 'Steak', 999 => 'x']],
    ]]));
    expect($errors)->toHaveKeys(["guests.{$guest->id}.answers.{$meal->id}", "guests.{$guest->id}.answers.999"]);

    $invitation = rsvp($invitation, [
        'guests' => [$guest->id => ['status' => 'attending', 'answers' => [$shuttle->id => 'on']]],
        'extra_guests' => [['name' => 'Sam Lee', 'status' => 'attending', 'answers' => [$meal->id => 'Fish']]],
    ]);

    expect($guest->answers()->sole()->value)->toBe('1')
        ->and($invitation->guests->firstWhere('is_extra', true)->answers->sole()->value)->toBe('Fish');
});

test('guests cannot respond to draft events or after the deadline, but hosts can', function (array $attributes) {
    $invitation = household($attributes, guests: 1);
    $guest = $invitation->guests->sole();

    expect(rsvpErrors(fn () => rsvp($invitation, ['guests' => [$guest->id => ['status' => 'attending']]])))
        ->toHaveKey('event');

    rsvp($invitation, ['guests' => [$guest->id => ['status' => 'attending']]], RsvpActor::Host);
    expect($guest->fresh()->status)->toBe(GuestStatus::Attending);
})->with([
    'draft' => [['state' => EventState::Draft]],
    'cancelled' => [['state' => EventState::Cancelled]],
    'past deadline' => [['rsvp_deadline' => now()->subDay()]],
]);

test('an unlimited allowance takes any number of extra guests, up to the safety cap', function () {
    $invitation = household(extras: null);
    $extras = fn (int $n) => ['extra_guests' => array_fill(0, $n, ['name' => 'Plus One', 'status' => 'attending'])];

    rsvp($invitation, $extras(8));
    expect($invitation->guests()->where('is_extra', true)->count())->toBe(8);

    $errors = rsvpErrors(fn () => rsvp($invitation->fresh('guests'), $extras(Invitation::MAX_EXTRA_GUESTS - 7)));

    expect($errors['extra_guests'][0])->toContain('up to '.Invitation::MAX_EXTRA_GUESTS);
});

test('extra guests must be named, when added and when renamed', function () {
    $invitation = household(extras: 2);

    $errors = rsvpErrors(fn () => rsvp($invitation, ['extra_guests' => [
        ['name' => 'Sam Lee', 'status' => 'attending'],
        ['name' => '   ', 'status' => 'attending'],
    ]]));

    expect(array_keys($errors))->toBe(['extra_guests.1.name'])
        ->and($invitation->guests()->where('is_extra', true)->count())->toBe(0);

    rsvp($invitation, ['extra_guests' => [['name' => 'Sam Lee', 'status' => 'attending']]]);
    $sam = $invitation->guests()->firstWhere('is_extra', true);

    $errors = rsvpErrors(fn () => rsvp($invitation->fresh('guests'), ['guests' => [$sam->id => ['status' => 'attending', 'name' => '']]]));

    expect(array_keys($errors))->toBe(["guests.{$sam->id}.name"])
        ->and($sam->fresh()->name)->toBe('Sam Lee');
});
