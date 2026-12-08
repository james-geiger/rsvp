<?php

use App\Models\Contact;
use App\Models\Event;
use App\Models\Household;
use App\Models\Invitation;
use App\Models\User;

test('hosts can only manage their own records', function () {
    $host = User::factory()->create();
    $other = User::factory()->create();
    $event = Event::factory()->for($host, 'host')->create();
    $invitation = Invitation::factory()->for($event)->create();
    $contact = Contact::factory()->for($host, 'owner')->create();
    $household = Household::factory()->for($host, 'owner')->create();

    foreach ([$event, $invitation, $contact, $household] as $model) {
        expect($host->can('update', $model))->toBeTrue()
            ->and($other->can('view', $model))->toBeFalse()
            ->and($other->can('update', $model))->toBeFalse()
            ->and($other->can('delete', $model))->toBeFalse();
    }
});

test('the demo seeder runs', function () {
    $this->seed();

    $event = Event::sole();
    expect($event->invitations)->toHaveCount(4)
        ->and($event->statusCounts()['attending'])->toBe(3);
});
