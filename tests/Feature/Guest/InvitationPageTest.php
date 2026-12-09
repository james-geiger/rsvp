<?php

use App\Enums\EventState;
use App\Enums\GuestStatus;
use App\Enums\RsvpActor;
use App\Models\Event;
use App\Models\Invitation;
use Livewire\Livewire;

beforeEach(function () {
    $this->seed();
    $this->event = Event::sole();
    $this->chens = Invitation::firstWhere('name', 'The Chens');
    $this->priya = Invitation::firstWhere('name', 'Priya Patel');
    [$this->dietary, $this->meal] = $this->event->questions->all();
});

test('the private link shows the event and the household, and records the first visit', function () {
    $this->get($this->priya->url())
        ->assertOk()
        ->assertSee(['Summer Garden Party', 'Hosted by Test User', 'Hi, Priya Patel', 'Going', "Can't go", 'Bring a guest (1 spot left)'])
        ->assertSee('<meta name="robots" content="noindex, nofollow" />', false)
        ->assertSee('<meta property="og:title" content="Summer Garden Party" />', false);

    expect($this->priya->fresh()->opened_at)->not->toBeNull();
});

test('the host previewing a link does not mark it opened', function () {
    $this->actingAs($this->event->host)->get($this->priya->url())->assertOk()->assertSee('previewing what guests see');

    expect($this->priya->fresh()->opened_at)->toBeNull();
});

test('unknown tokens and draft events are not found by guests', function () {
    $this->get('/i/not-a-real-token')->assertNotFound();

    $this->event->update(['state' => EventState::Draft]);
    $this->get($this->priya->url())->assertNotFound();
    $this->get($this->event->publicUrl())->assertNotFound();
    $this->get($this->event->calendarUrl())->assertNotFound();

    $this->actingAs($this->event->host)->get($this->priya->url())->assertOk()->assertSee('only you can see this page');
});

test('a household replies per person, answers questions, brings a guest and leaves a note', function () {
    $priya = $this->priya->guests->sole();

    Livewire::test('pages::rsvp.invitation', ['invitation' => $this->priya])
        ->assertSet('editing', true)
        ->set("guests.{$priya->id}.status", 'attending')
        ->set("guests.{$priya->id}.answers.{$this->meal->id}", 'Fish')
        ->set("guests.{$priya->id}.answers.{$this->dietary->id}", 'Vegetarian')
        ->call('addExtraGuest')
        ->call('addExtraGuest') // only one spot; ignored
        ->assertCount('extra_guests', 1)
        ->set('extra_guests.0.name', 'Dev Shah')
        ->set('extra_guests.0.answers.'.$this->meal->id, 'Chicken')
        ->set('message', 'So excited!')
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('editing', false)
        ->assertSet('saved', true)
        ->assertSee(['Thanks — your reply is saved.', 'Dev Shah', 'Fish']);

    $guests = $this->priya->fresh()->guests;

    expect($guests->map(fn ($g) => [$g->name, $g->status, $g->is_extra])->all())->toBe([
        ['Priya Patel', GuestStatus::Attending, false],
        ['Dev Shah', GuestStatus::Attending, true],
    ])
        ->and($guests[0]->answers->pluck('value', 'event_question_id')->all())->toBe([$this->dietary->id => 'Vegetarian', $this->meal->id => 'Fish'])
        ->and($this->priya->activities()->first())->actor->toBe(RsvpActor::Guest)->message->toBe('So excited!');
});

test('people left blank stay unanswered, so the household is partly responded', function () {
    $lin = $this->chens->guests->firstWhere('name', 'Lin Chen');

    Livewire::test('pages::rsvp.invitation', ['invitation' => $this->chens])
        ->set("guests.{$lin->id}.status", 'declined')
        ->call('save')
        ->assertHasNoErrors();

    expect($lin->fresh()->status)->toBe(GuestStatus::Declined)
        ->and($this->chens->guests()->firstWhere('name', 'Wei Chen')->status)->toBe(GuestStatus::Maybe);
});

test('a reply needs at least one answer', function () {
    Livewire::test('pages::rsvp.invitation', ['invitation' => $this->priya])
        ->call('save')
        ->assertHasErrors('form');
});

test('required questions are enforced for attending guests, on the right field', function () {
    $priya = $this->priya->guests->sole();

    Livewire::test('pages::rsvp.invitation', ['invitation' => $this->priya])
        ->set("guests.{$priya->id}.status", 'attending')
        ->call('save')
        ->assertHasErrors("guests.{$priya->id}.answers.{$this->meal->id}")
        ->assertSet('editing', true)
        ->set("guests.{$priya->id}.status", 'declined')
        ->call('save')
        ->assertHasNoErrors();
});

test('only the event\'s response options are offered and accepted', function () {
    $this->event->update(['response_options' => [['status' => 'attending', 'label' => 'Count me in'], ['status' => 'declined', 'label' => 'Sadly no']]]);
    $priya = $this->priya->guests->sole();

    Livewire::test('pages::rsvp.invitation', ['invitation' => $this->priya->fresh()])
        ->assertSee(['Count me in', 'Sadly no'])
        ->assertDontSee('Maybe')
        ->set("guests.{$priya->id}.status", 'maybe')
        ->call('save')
        ->assertHasErrors("guests.{$priya->id}.status");
});

test('a household that already replied sees a summary and can change it', function () {
    $smiths = Invitation::firstWhere('name', 'The Smiths');
    $sam = $smiths->guests->firstWhere('name', 'Sam Lee');

    Livewire::test('pages::rsvp.invitation', ['invitation' => $smiths])
        ->assertSet('editing', false)
        ->assertSee(['Sam Lee', 'Vegetarian', 'Change reply'])
        ->call('edit')
        ->assertSet('editing', true)
        ->call('toggleRemove', $sam->id)
        ->call('save')
        ->assertHasNoErrors();

    expect($sam->fresh())->toBeNull();
});

test('replies are read-only after the deadline or when cancelled', function (array $attributes, string $notice) {
    $this->event->update($attributes);

    Livewire::test('pages::rsvp.invitation', ['invitation' => $this->priya])
        ->assertSet('editing', false)
        ->assertDontSee('Send reply')
        ->assertSee($notice)
        ->call('edit')
        ->assertSet('editing', false);
})->with([
    'past deadline' => [['rsvp_deadline' => now()->subDay()], 'Replies closed'],
    'cancelled' => [['state' => EventState::Cancelled], 'This event has been cancelled.'],
]);

test('the guest list is shown only when the host allows it', function () {
    $this->get($this->priya->url())->assertDontSee("Who's going");

    $this->event->update(['show_guest_list' => true]);

    $this->get($this->priya->url())
        ->assertSee(["Who's going", 'Jane Smith', '+ 1 guest'])
        ->assertDontSee('Ava Smith'); // declined
});

test('the bring-a-guest button disappears once the allowance is used', function () {
    Livewire::test('pages::rsvp.invitation', ['invitation' => $this->priya])
        ->assertSee('Bring a guest (1 spot left)')
        ->call('addExtraGuest')
        ->assertDontSee('Bring a guest')
        ->assertSet('extra_guests.0.answers', [$this->dietary->id => '', $this->meal->id => ''])
        ->call('removeExtraGuest', 0)
        ->assertSee('Bring a guest (1 spot left)');
});

test('with unlimited extra guests the button shows no count and stays after adding', function () {
    $this->priya->update(['extra_guests_allowed' => null]);

    Livewire::test('pages::rsvp.invitation', ['invitation' => $this->priya->fresh()])
        ->assertSee('Bring a guest')
        ->assertDontSee('spot left')
        ->call('addExtraGuest')
        ->call('addExtraGuest')
        ->assertSee('Bring a guest')
        ->assertCount('extra_guests', 2);
});

test('a guest must name the person they bring', function () {
    Livewire::test('pages::rsvp.invitation', ['invitation' => $this->priya])
        ->set('guests.'.$this->priya->guests->first()->id.'.status', 'declined')
        ->call('addExtraGuest')
        ->set('extra_guests.0.status', 'declined')
        ->call('save')
        ->assertHasErrors('extra_guests.0.name')
        ->assertSeeHtml('Enter this guest&#039;s name.')
        ->assertDontSee('optional)');
});
