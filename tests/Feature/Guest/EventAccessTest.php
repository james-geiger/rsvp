<?php

use App\Actions\Rsvp\CreateInvitation;
use App\Enums\EventAccess;
use App\Enums\GuestStatus;
use App\Models\Event;
use App\Models\Invitation;
use Livewire\Livewire;

beforeEach(function () {
    $this->seed();
    $this->event = Event::sole();
    $this->event->update([
        'location_name' => 'The Garden Room',
        'description' => 'Bring a picnic blanket.',
    ]);
    $this->priya = Invitation::firstWhere('name', 'Priya Patel');
});

test('invite-only events with public details show them on the shared link', function () {
    $this->get($this->event->publicUrl())
        ->assertOk()
        ->assertSee(['The Garden Room', 'Bring a picnic blanket.', 'Add to calendar']);

    $this->get($this->event->calendarUrl())->assertOk();
});

test('private details are hidden on the shared link, its preview and its calendar file', function () {
    $this->event->update(['details_public' => false]);

    $this->get($this->event->publicUrl())
        ->assertOk()
        ->assertSee(['Summer Garden Party', 'Hosted by Test User', 'Enter your full name to see the details'])
        ->assertDontSee(['The Garden Room', 'Bring a picnic blanket.', 'Add to calendar', $this->event->localStartsAt()->format('F j')]);

    $this->get($this->event->calendarUrl())->assertNotFound();
});

test('invitees still see private details and get a calendar file from their invitation', function () {
    $this->event->update(['details_public' => false]);

    $this->get($this->priya->url())
        ->assertOk()
        ->assertSee(['The Garden Room', 'Bring a picnic blanket.', 'Add to calendar']);

    $ics = $this->get(route('rsvp.invitation.calendar', $this->priya))->assertOk()->getContent();

    expect(str_replace("\r\n ", '', $ics))->toContain('URL:'.$this->priya->url());
});

test('the host can still download the calendar file for a private event', function () {
    $this->event->update(['details_public' => false]);

    $this->actingAs($this->event->host)->get($this->event->calendarUrl())->assertOk();
});

test('on an invite-only event, an unknown name does not create an invitation', function () {
    Livewire::test('pages::rsvp.event', ['event' => $this->event])
        ->set('name', 'Walk In')->call('find')
        ->assertHasErrors('name')->assertNoRedirect();

    expect(Invitation::where('name', 'Walk In')->exists())->toBeFalse();
});

test('on an open event, a new name signs the person up and sends them to their own link', function () {
    $this->event->update(['access' => EventAccess::Open, 'details_public' => false]);

    $this->get($this->event->publicUrl())->assertSee(['no invitation needed', 'The Garden Room']); // open events always show details

    $page = Livewire::test('pages::rsvp.event', ['event' => $this->event])->set('name', ' Walk In ')->call('find');

    $invitation = Invitation::with('guests')->firstWhere('name', 'Walk In');

    $page->assertRedirect($invitation->url());

    expect($invitation->self_registered)->toBeTrue()
        ->and($invitation->extra_guests_allowed)->toBe($this->event->default_extra_guests)
        ->and($invitation->guests->pluck('name')->all())->toBe(['Walk In'])
        ->and($invitation->guests->first()->status)->toBe(GuestStatus::Pending);
});

test('on an open event, invited guests are still sent to their invitation', function () {
    $this->event->update(['access' => EventAccess::Open]);

    Livewire::test('pages::rsvp.event', ['event' => $this->event])
        ->set('name', 'priya patel')->call('find')
        ->assertRedirect($this->priya->url());

    expect(Invitation::where('self_registered', true)->exists())->toBeFalse();
});

test('an open event stops taking sign-ups once replies close', function () {
    $this->event->update(['access' => EventAccess::Open, 'rsvp_deadline' => now()->subDay()]);

    $this->get($this->event->publicUrl())->assertSee('Replies are closed');

    Livewire::test('pages::rsvp.event', ['event' => $this->event])
        ->set('name', 'Walk In')->call('find')->assertNoRedirect();

    expect(Invitation::where('name', 'Walk In')->exists())->toBeFalse();
});

test('sign-ups that never reply are pruned after a day; replies and host invitations are kept', function () {
    $this->event->update(['access' => EventAccess::Open]);
    $create = app(CreateInvitation::class);

    $abandoned = $create->handle($this->event, 'Gone Quiet', ['Gone Quiet'], selfRegistered: true);
    $replied = $create->handle($this->event, 'Said Yes', ['Said Yes'], selfRegistered: true);
    $replied->guests->first()->forceFill(['status' => GuestStatus::Attending, 'responded_at' => now()])->save();
    $fresh = $create->handle($this->event, 'Just Now', ['Just Now'], selfRegistered: true);

    Invitation::whereIn('id', [$abandoned->id, $replied->id])->update(['created_at' => now()->subDays(2)]);
    $this->priya->forceFill(['created_at' => now()->subDays(2)])->save();

    $this->artisan('model:prune', ['--model' => [Invitation::class]])->assertSuccessful();

    expect(Invitation::find($abandoned->id))->toBeNull()
        ->and(Invitation::find($replied->id))->not->toBeNull()
        ->and(Invitation::find($fresh->id))->not->toBeNull()
        ->and(Invitation::find($this->priya->id))->not->toBeNull();
});

test('the host sets who can reply and whether details are public', function () {
    $this->actingAs($this->event->host);

    Livewire::test('pages::events.form', ['event' => $this->event])
        ->assertSet('form.access', 'invite_only')
        ->assertSee('Show event details on the shared link')
        ->set('form.details_public', false)
        ->call('save')->assertHasNoErrors();

    expect($this->event->fresh()->details_public)->toBeFalse();

    Livewire::test('pages::events.form', ['event' => $this->event->fresh()])
        ->set('form.access', 'open')
        ->assertDontSee('Show event details on the shared link')
        ->call('save')->assertHasNoErrors();

    expect($this->event->fresh()->access)->toBe(EventAccess::Open)
        ->and($this->event->fresh()->showsDetailsPublicly())->toBeTrue();

    $this->get(route('events.show', $this->event))->assertSee('Anyone with the shared link can reply');
});
