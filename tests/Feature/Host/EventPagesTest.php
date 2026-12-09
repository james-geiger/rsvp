<?php

use App\Actions\Rsvp\CreateInvitation;
use App\Enums\EventState;
use App\Enums\GuestStatus;
use App\Enums\InvitationStatus;
use App\Enums\RsvpActor;
use App\Models\Event;
use App\Models\Guest;
use App\Models\Household;
use App\Models\Invitation;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

beforeEach(function () {
    $this->seed();
    $this->host = User::firstWhere('email', 'test@example.com');
    $this->event = Event::sole();
    $this->actingAs($this->host);
});

test('host pages render with seeded data', function () {
    $this->get(route('events.index'))->assertOk()->assertSee('Summer Garden Party');
    $this->get(route('events.show', $this->event))->assertOk()
        ->assertSee(['The Smiths', 'Ava Smith', 'Sam Lee', 'Meal choice: Fish', 'Ava has a recital', 'Partly responded']);
    $this->get(route('events.edit', $this->event))->assertOk()->assertSee('Meal choice');
    $this->get(route('events.create'))->assertOk();
});

test('hosts cannot open another host\'s event', function () {
    $this->actingAs(User::factory()->create());

    $this->get(route('events.show', $this->event))->assertNotFound();
    $this->get(route('events.edit', $this->event))->assertNotFound();
    $this->get(route('events.export', $this->event))->assertNotFound();
    $this->get(route('events.index'))->assertDontSee('Summer Garden Party');
});

test('host event pages are addressed by an unguessable ulid, not the numeric id', function () {
    $this->actingAs($this->host);

    expect(route('events.show', $this->event))->toEndWith('/events/'.$this->event->ulid)
        ->and($this->event->ulid)->toMatch('/^[0-9a-z]{26}$/');

    $this->get('/events/'.$this->event->id)->assertNotFound();
    $this->get(route('events.show', $this->event))->assertOk();
});

test('the dashboard lists upcoming, past and draft events separately', function () {
    Event::factory()->for($this->host, 'host')->draft()->create(['title' => 'Secret Plan']);
    Event::factory()->for($this->host, 'host')->create(['title' => 'Old Picnic', 'starts_at' => now()->subMonth()]);

    Livewire::test('pages::events.index')
        ->assertSee('Summer Garden Party')->assertDontSee(['Secret Plan', 'Old Picnic'])
        ->set('show', 'drafts')->assertSee('Secret Plan')->assertDontSee('Summer Garden Party')
        ->set('show', 'past')->assertSee('Old Picnic');
});

test('a host creates an event with custom responses, extra guests and questions', function () {
    Storage::fake('public');

    Livewire::test('pages::events.form')
        ->set('form.title', 'Wedding')
        ->set('form.start_date', '2027-06-12')
        ->set('form.start_time', '16:30')
        ->set('form.timezone', 'America/Chicago')
        ->set('form.state', 'published')
        ->set('form.response_options.attending.label', 'Joyfully accepts')
        ->set('form.response_options.maybe.enabled', false)
        ->set('form.response_options.declined.label', 'Regretfully declines')
        ->set('form.default_extra_guests', 1)
        ->call('addQuestion')
        ->set('form.questions.0.label', 'Meal')
        ->set('form.questions.0.type', 'select')
        ->set('form.questions.0.options', 'Beef, Fish ,  Vegan, Fish')
        ->set('form.questions.0.required', true)
        ->call('addQuestion')
        ->set('form.questions.1.label', 'Song request')
        ->set('cover', UploadedFile::fake()->image('cover.jpg'))
        ->call('save')
        ->assertHasNoErrors()
        ->assertRedirect();

    $event = Event::firstWhere('title', 'Wedding');

    expect($event->user_id)->toBe($this->host->id)
        ->and($event->starts_at->toIso8601String())->toBe('2027-06-12T21:30:00+00:00')
        ->and($event->localStartsAt()->format('H:i'))->toBe('16:30')
        ->and($event->offeredStatuses())->toBe([GuestStatus::Attending, GuestStatus::Declined])
        ->and($event->labelFor(GuestStatus::Attending))->toBe('Joyfully accepts')
        ->and($event->default_extra_guests)->toBe(1)
        ->and($event->questions->pluck('label')->all())->toBe(['Meal', 'Song request'])
        ->and($event->questions[0]->options)->toBe(['Beef', 'Fish', 'Vegan'])
        ->and($event->questions[0]->required)->toBeTrue();

    Storage::disk('public')->assertExists($event->cover_image_path);
});

test('the event form rejects no response options and an end before the start', function () {
    Livewire::test('pages::events.form')
        ->set('form.title', 'Party')
        ->set('form.start_date', '2027-01-01')
        ->set('form.start_time', '20:00')
        ->set('form.end_date', '2027-01-01')
        ->set('form.end_time', '19:00')
        ->set('form.timezone', 'UTC')
        ->set('form.response_options.attending.enabled', false)
        ->set('form.response_options.maybe.enabled', false)
        ->set('form.response_options.declined.enabled', false)
        ->call('save')
        ->assertHasErrors(['form.response_options', 'form.end_time']);
});

test('the event form explains what is wrong and lists it at the top', function () {
    Livewire::test('pages::events.form')
        ->set('form.start_time', 'half past six')
        ->set('form.end_time', '21:00')
        ->set('form.timezone', 'UTC')
        ->call('save')
        ->assertHasErrors([
            'form.title' => 'Give your event a title.',
            'form.start_date' => 'Choose the date of your event.',
            'form.start_time' => 'date_format',
            'form.end_date' => 'Choose an end date to go with the end time, or clear the end time.',
        ])
        ->assertDispatched('event-form-invalid')
        ->assertSee('Fix these 4 things before saving:');
});

test('editing reorders, updates and removes questions', function () {
    [$dietary, $meal] = $this->event->questions->all();

    Livewire::test('pages::events.form', ['event' => $this->event])
        ->assertSet('form.questions.0.label', 'Dietary needs')
        ->call('moveQuestion', 1, -1)
        ->set('form.questions.0.label', 'Main course')
        ->call('removeQuestion', 1)
        ->call('save')
        ->assertHasNoErrors();

    $questions = $this->event->fresh()->questions;

    expect($questions->pluck('id')->all())->toBe([$meal->id])
        ->and($questions[0]->label)->toBe('Main course')
        ->and($questions[0]->position)->toBe(0)
        ->and(Guest::whereHas('answers', fn ($q) => $q->where('event_question_id', $dietary->id))->exists())->toBeFalse();
});

test('a host invites a saved household with an extra-guest allowance', function () {
    $household = Household::factory()->for($this->host, 'owner')->create(['name' => 'The Nguyens']);
    $household->contacts()->save($this->host->contacts()->make(['name' => 'Bao Nguyen']));

    Livewire::test('pages::events.show', ['event' => $this->event])
        ->set('inviteMode', 'household')
        ->set('inviteHouseholdId', $household->id)
        ->assertSet('inviteName', 'The Nguyens')
        ->set('inviteExtraGuests', 2)
        ->call('invite')
        ->assertHasNoErrors()
        ->assertSee('Bao Nguyen');

    $invitation = $this->event->invitations()->firstWhere('household_id', $household->id);
    expect($invitation->extra_guests_allowed)->toBe(2)
        ->and($invitation->guests->pluck('name')->all())->toBe(['Bao Nguyen']);
});

test('people picked individually each get their own invitation', function () {
    $alex = $this->host->contacts()->create(['name' => 'Alex Kim']);
    $before = $this->event->invitations()->count();

    Livewire::test('pages::events.show', ['event' => $this->event])
        ->set('inviteMode', 'people')
        ->set('inviteContactIds', [$alex->id])
        ->set('inviteNewNames', "Jordan Lee\n\n")
        ->call('invite')
        ->assertHasNoErrors();

    $new = $this->event->invitations()->with('guests')->latest('id')->take(2)->get()->sortBy('name')->values();

    expect($this->event->invitations()->count())->toBe($before + 2)
        ->and($new->map(fn ($i) => [$i->name, $i->guests->pluck('name')->all(), $i->household_id])->all())
        ->toBe([['Alex Kim', ['Alex Kim'], null], ['Jordan Lee', ['Jordan Lee'], null]])
        ->and($new->pluck('extra_guests_allowed')->unique()->all())->toBe([1])
        ->and($this->host->contacts()->where('name', 'Jordan Lee')->exists())->toBeTrue();
});

test('hosts cannot invite another host\'s household', function () {
    $foreign = Household::factory()->create();

    Livewire::test('pages::events.show', ['event' => $this->event])
        ->set('inviteHouseholdId', $foreign->id)
        ->call('invite')
        ->assertHasErrors('inviteHouseholdId');
});

test('a host records a reply for a guest, logged as the host', function () {
    $priya = Guest::firstWhere('name', 'Priya Patel');

    Livewire::test('pages::events.show', ['event' => $this->event])
        ->call('setStatus', $priya->id, 'attending')
        ->assertHasNoErrors();

    expect($priya->fresh()->status)->toBe(GuestStatus::Attending)
        ->and($priya->invitation->activities()->first()->actor)->toBe(RsvpActor::Host);
});

test('a host cannot change guests on another event', function () {
    $stranger = Guest::factory()->create();

    Livewire::test('pages::events.show', ['event' => $this->event])
        ->call('setStatus', $stranger->id, 'attending')
        ->assertNotFound();

    expect($stranger->fresh()->status)->toBe(GuestStatus::Pending);
});

test('the guest list filters by household status and searches names', function () {
    $page = Livewire::test('pages::events.show', ['event' => $this->event]);
    $shown = fn () => $page->instance()->invitations->pluck('name')->all();

    $page->set('filter', InvitationStatus::Partial->value);
    expect($shown())->toBe(['The Chens']);

    $page->set('filter', InvitationStatus::NotResponded->value);
    expect($shown())->toBe(['Priya Patel']);

    $page->set('filter', InvitationStatus::Complete->value);
    expect($shown())->toBe(['The Garcias', 'The Smiths']);

    $page->set('filter', 'maybe');
    expect($shown())->toBe(['The Chens']);

    $page->set('filter', 'all')->set('search', 'luis');
    expect($shown())->toBe(['The Garcias']);

    $page->call('clearFilters');
    expect($shown())->toHaveCount(4);
});

test('a host edits an invitation and its guests', function () {
    $chens = $this->event->invitations()->firstWhere('name', 'The Chens');
    $lin = $chens->guests->firstWhere('name', 'Lin Chen');

    $page = Livewire::test('pages::events.show', ['event' => $this->event])
        ->call('editInvitation', $chens->id)
        ->set('editName', 'Chen Family')
        ->set('editExtraGuests', 3)
        ->call('saveInvitation')
        ->set('editNewGuest', 'Mei Chen')
        ->call('addGuestToInvitation')
        ->call('removeGuest', $lin->id)
        ->assertHasNoErrors();

    $chens->refresh();
    expect($chens->name)->toBe('Chen Family')
        ->and($chens->extra_guests_allowed)->toBe(3)
        ->and($chens->guests->pluck('name')->all())->toBe(['Wei Chen', 'Mei Chen'])
        ->and($chens->household->contacts()->where('name', 'Mei Chen')->exists())->toBeTrue();

    // The last named guest can't be removed.
    $priya = $this->event->invitations()->firstWhere('name', 'Priya Patel');
    $page->call('editInvitation', $priya->id)
        ->call('removeGuest', $priya->guests->sole()->id)
        ->assertHasErrors('editNewGuest');
});

test('a host removes an invitation and changes the event state', function () {
    $garcias = $this->event->invitations()->firstWhere('name', 'The Garcias');

    Livewire::test('pages::events.show', ['event' => $this->event])
        ->call('removeInvitation', $garcias->id)
        ->call('setState', 'cancelled')
        ->assertDontSee('Maria Garcia');

    expect($garcias->fresh())->toBeNull()
        ->and($this->event->fresh()->state)->toBe(EventState::Cancelled);
});

test('the guest list exports to CSV with answers and guards against formulas', function () {
    Guest::firstWhere('name', 'Sam Lee')->update(['name' => '=HYPERLINK("x")']);

    $csv = $this->get(route('events.export', $this->event))
        ->assertOk()
        ->assertDownload('summer-garden-party-guests.csv')
        ->streamedContent();

    $rows = collect(explode("\n", trim($csv)))->map(fn ($line) => str_getcsv($line, escape: '\\'));
    $john = $rows->first(fn ($row) => $row[1] === 'John Smith');
    $extra = $rows->first(fn ($row) => $row[2] === 'yes');

    expect($rows->first())->toBe(['Household', 'Guest', 'Extra guest', 'Reply', 'Replied at', 'Dietary needs', 'Meal choice', 'Private link'])
        ->and($rows)->toHaveCount(10)
        ->and(array_slice($john, 0, 4))->toBe(['The Smiths', 'John Smith', 'no', 'Going'])
        ->and(array_slice($john, 5, 2))->toBe(['No nuts', 'Chicken'])
        ->and($john[7])->toStartWith(url('/i/'))
        ->and($extra[1])->toBe("'=HYPERLINK(\"x\")");
});

test('the host can allow unlimited extra guests by default and per invitation', function () {
    $this->actingAs($this->event->host);

    Livewire::test('pages::events.form', ['event' => $this->event])
        ->set('form.unlimited_extra_guests', true)
        ->call('save')->assertHasNoErrors();

    expect($this->event->fresh()->default_extra_guests)->toBeNull();

    Livewire::test('pages::events.form', ['event' => $this->event->fresh()])
        ->assertSet('form.unlimited_extra_guests', true);

    $page = Livewire::test('pages::events.show', ['event' => $this->event->fresh()])
        ->assertSet('inviteUnlimited', true)
        ->set('inviteMode', 'people')
        ->set('inviteNewNames', 'Ola Nordmann')
        ->call('invite')->assertHasNoErrors();

    $ola = Invitation::firstWhere('name', 'Ola Nordmann');
    expect($ola->extra_guests_allowed)->toBeNull();

    $page->call('editInvitation', $ola->id)
        ->assertSet('editUnlimited', true)
        ->set('editUnlimited', false)
        ->set('editExtraGuests', 3)
        ->call('saveInvitation')->assertHasNoErrors();

    expect($ola->fresh()->extra_guests_allowed)->toBe(3);
});

test('new invitations follow the event default unless given an allowance', function () {
    $create = app(CreateInvitation::class);
    $this->event->update(['default_extra_guests' => 2]);

    expect($create->handle($this->event, 'A', ['A'])->extra_guests_allowed)->toBe(2)
        ->and($create->handle($this->event, 'B', ['B'], null)->extra_guests_allowed)->toBeNull()
        ->and($create->handle($this->event, 'C', ['C'], 0)->extra_guests_allowed)->toBe(0);
});

test('a one-person invitation is a single row; a household keeps its header', function () {
    $priya = Invitation::firstWhere('name', 'Priya Patel');
    $page = fn () => $this->actingAs($this->host)->get(route('events.show', $this->event));

    $page()->assertSee(['The Chens', '2 guests'])
        ->assertSee('may bring 1 more')
        ->assertDontSee('1 guest ·')
        ->assertSeeInOrder(['Priya Patel', 'may bring 1 more', 'Copy private link']);

    $priya->update(['name' => 'The Patels']);

    $page()->assertSee(['The Patels', '1 guest · may bring 1 more']);
});

test('closing the invite modal clears what was entered', function () {
    $this->event->update(['default_extra_guests' => 2]);

    Livewire::test('pages::events.show', ['event' => $this->event])
        ->set('inviteMode', 'people')
        ->set('inviteNewNames', "Ann Lee\nBo Kim")
        ->set('inviteName', 'Somebody')
        ->set('inviteExtraGuests', 7)
        ->call('resetInviteForm')
        ->assertSet('inviteMode', 'people')
        ->assertSet('inviteNewNames', '')
        ->assertSet('inviteName', '')
        ->assertSet('inviteExtraGuests', 2);
});
