<?php

use App\Actions\Rsvp\CreateInvitation;
use App\Enums\EventState;
use App\Enums\GuestStatus;
use App\Models\Event;
use App\Models\User;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

beforeEach(function () {
    $this->seed();
    $this->host = User::firstWhere('email', 'test@example.com');
    $this->event = Event::sole();
    $this->actingAs($this->host);
});

test('duplicating makes a draft copy with the same details, cover and questions', function () {
    Storage::fake('public');
    Storage::disk('public')->put('covers/party.jpg', 'image');
    $this->event->update(['cover_image_path' => 'covers/party.jpg']);

    Livewire::test('pages::events.show', ['event' => $this->event])
        ->set('duplicateWithGuests', false)
        ->call('duplicate')
        ->assertRedirect();

    $copy = Event::latest('id')->first();

    expect($copy->id)->not->toBe($this->event->id)
        ->and($copy->title)->toBe('Summer Garden Party (copy)')
        ->and($copy->state)->toBe(EventState::Draft)
        ->and($copy->ulid)->not->toBe($this->event->ulid)
        ->and($copy->public_token)->not->toBe($this->event->public_token)
        ->and($copy->starts_at->eq($this->event->starts_at))->toBeTrue()
        ->and($copy->location_name)->toBe($this->event->location_name)
        ->and($copy->coverGradient())->toBe($this->event->coverGradient())
        ->and($copy->response_options)->toBe($this->event->response_options)
        ->and($copy->questions->pluck('label')->all())->toBe($this->event->questions->pluck('label')->all())
        ->and($copy->invitations()->count())->toBe(0)
        ->and($copy->cover_image_path)->not->toBe('covers/party.jpg');

    Storage::disk('public')->assertExists($copy->cover_image_path);
});

test('duplicating can invite the same people again, without replies, extras or self sign-ups', function () {
    $this->event->update(['access' => 'open']);
    app(CreateInvitation::class)->handle($this->event, 'Walk-in', ['Walk In'], selfRegistered: true);

    Livewire::test('pages::events.show', ['event' => $this->event])->call('duplicate');

    $copy = Event::latest('id')->first();
    $smiths = $copy->invitations()->firstWhere('name', 'The Smiths');

    expect($copy->invitations()->orderBy('name')->pluck('name')->all())
        ->toBe(['Priya Patel', 'The Chens', 'The Garcias', 'The Smiths'])
        ->and($smiths->guests()->orderBy('name')->pluck('name')->all())->toBe(['Ava Smith', 'Jane Smith', 'John Smith'])
        ->and($smiths->guests()->whereNotNull('contact_id')->count())->toBe(3)
        ->and($smiths->household_id)->toBe($this->event->invitations()->firstWhere('name', 'The Smiths')->household_id)
        ->and($copy->guests()->where('status', '!=', GuestStatus::Pending)->count())->toBe(0)
        ->and($copy->invitations()->whereNotNull('sent_at')->count())->toBe(0)
        ->and($smiths->token)->not->toBe($this->event->invitations()->firstWhere('name', 'The Smiths')->token);
});

test('another host cannot duplicate the event', function () {
    $this->actingAs(User::factory()->create());

    $this->get(route('events.show', $this->event))->assertNotFound();
    expect(Event::count())->toBe(1);
});

test('a new host sees how to get started', function () {
    $this->actingAs(User::factory()->create());

    $this->get(route('events.index'))->assertOk()->assertSee(['Plan your first event', 'Add your guests', 'Send invitations']);
    $this->actingAs($this->host)->get(route('events.index'))->assertDontSee('Plan your first event');
});

test('empty contacts and guest lists offer the next step', function () {
    $newbie = User::factory()->create();
    $this->actingAs($newbie);
    $this->get(route('contacts.index'))->assertSee(['Your guest book is empty', 'Import CSV']);

    $event = $newbie->events()->create(['title' => 'Picnic', 'starts_at' => now()->addWeek(), 'timezone' => 'UTC']);
    $this->get(route('events.show', $event))->assertSee(['No one is invited yet', "You haven't added any households yet."]);
});
