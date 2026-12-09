<?php

use App\Actions\Rsvp\CreateInvitation;
use App\Models\Contact;
use App\Models\Event;
use App\Models\Guest;
use App\Models\Household;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Livewire\Livewire;

beforeEach(function () {
    $this->host = User::factory()->create();
    $this->actingAs($this->host);
});

test('the contacts page lists only the host\'s people and households', function () {
    Contact::factory()->for($this->host, 'owner')->create(['name' => 'Mine Person']);
    Household::factory()->for($this->host, 'owner')->create(['name' => 'My House']);
    Contact::factory()->create(['name' => 'Someone Else']);
    Household::factory()->create(['name' => 'Their House']);

    $this->get(route('contacts.index'))->assertOk()
        ->assertSee(['Mine Person', 'My House'])
        ->assertDontSee(['Someone Else', 'Their House']);
});

test('a host adds a contact to a household and edits it', function () {
    $household = Household::factory()->for($this->host, 'owner')->create();

    Livewire::test('pages::contacts.index')
        ->call('newContact')
        ->set('name', ' Jane Smith ')
        ->set('email', 'jane@example.com')
        ->set('contactHouseholdId', $household->id)
        ->call('saveContact')
        ->assertHasNoErrors();

    $jane = $this->host->contacts()->sole();
    expect($jane->name)->toBe('Jane Smith')
        ->and($jane->household_id)->toBe($household->id);

    Livewire::test('pages::contacts.index')
        ->call('editContact', $jane->id)
        ->assertSet('email', 'jane@example.com')
        ->set('email', 'not-an-email')
        ->call('saveContact')
        ->assertHasErrors('email')
        ->set('email', '')
        ->set('contactHouseholdId', null)
        ->call('saveContact')
        ->assertHasNoErrors();

    expect($jane->fresh()->email)->toBeNull()
        ->and($jane->fresh()->household_id)->toBeNull();
});

test('a contact can only be put in one of the host\'s own households', function () {
    $foreign = Household::factory()->create();

    Livewire::test('pages::contacts.index')
        ->call('newContact')
        ->set('name', 'Jane Smith')
        ->set('contactHouseholdId', $foreign->id)
        ->call('saveContact')
        ->assertHasErrors('contactHouseholdId');

    expect($this->host->contacts()->exists())->toBeFalse();
});

test('adding someone to a household moves them out of their old one', function () {
    $smiths = Household::factory()->for($this->host, 'owner')->create(['name' => 'The Smiths']);
    $jones = Household::factory()->for($this->host, 'owner')->create(['name' => 'The Joneses']);
    $ava = $smiths->contacts()->save(Contact::factory()->for($this->host, 'owner')->make(['name' => 'Ava']));
    $ben = $smiths->contacts()->save(Contact::factory()->for($this->host, 'owner')->make(['name' => 'Ben']));

    Livewire::test('pages::contacts.index')
        ->call('editHousehold', $jones->id)
        ->assertSee('In The Smiths — choosing moves them here')
        ->set('memberIds', [$ava->id])
        ->call('saveHousehold')
        ->assertHasNoErrors();

    expect($ava->fresh()->household_id)->toBe($jones->id)
        ->and($ben->fresh()->household_id)->toBe($smiths->id);

    // Unticking a member leaves them in no household.
    Livewire::test('pages::contacts.index')
        ->call('editHousehold', $smiths->id)
        ->set('memberIds', [])->call('saveHousehold')->assertHasErrors('memberIds')
        ->set('memberIds', [$ava->id])->call('saveHousehold')->assertHasNoErrors();

    expect($ava->fresh()->household_id)->toBe($smiths->id)
        ->and($ben->fresh()->household_id)->toBeNull();
});

test('a host builds a household from contacts', function () {
    [$a, $b] = Contact::factory()->for($this->host, 'owner')->count(2)->create()->all();
    $foreign = Contact::factory()->create();

    Livewire::test('pages::contacts.index')
        ->call('newHousehold')
        ->set('householdName', 'The Pairs')
        ->set('memberIds', [$a->id, $foreign->id])
        ->call('saveHousehold')
        ->assertHasErrors('memberIds.1')
        ->set('memberIds', [])
        ->call('saveHousehold')
        ->assertHasErrors('memberIds')
        ->set('memberIds', [$a->id, $b->id])
        ->call('saveHousehold')
        ->assertHasNoErrors();

    $household = $this->host->households()->sole();
    expect($household->name)->toBe('The Pairs')
        ->and($household->contacts()->count())->toBe(2);
});

test('hosts cannot edit or delete another host\'s records', function () {
    $contact = Contact::factory()->create();
    $household = Household::factory()->create();

    Livewire::test('pages::contacts.index')->call('editContact', $contact->id)->assertNotFound();
    Livewire::test('pages::contacts.index')->call('deleteContact', $contact->id)->assertNotFound();
    Livewire::test('pages::contacts.index')->call('deleteHousehold', $household->id)->assertNotFound();

    expect($contact->fresh())->not->toBeNull()->and($household->fresh())->not->toBeNull();
});

test('deleting a household keeps its contacts', function () {
    $household = Household::factory()->for($this->host, 'owner')->create();
    $household->contacts()->save(Contact::factory()->for($this->host, 'owner')->make());

    Livewire::test('pages::contacts.index')->call('deleteHousehold', $household->id);

    expect($household->fresh())->toBeNull()
        ->and($this->host->contacts()->count())->toBe(1);
});

test('a CSV import creates contacts and groups them into households', function () {
    $this->host->contacts()->create(['name' => 'Jane Smith', 'email' => 'jane@example.com']);

    $csv = "\u{FEFF}Name,Email,Phone,Household\n"
        ."Jane Smith,jane@example.com,,The Smiths\n"
        ."John Smith,,(202) 555-0143,The Smiths\n"
        ."Priya Patel,priya@example.com,,\n"
        .",nobody@example.com,,\n";

    Livewire::test('pages::contacts.index')
        ->set('file', UploadedFile::fake()->createWithContent('guests.csv', $csv))
        ->call('import')
        ->assertHasNoErrors();

    $smiths = $this->host->households()->sole();

    expect($this->host->contacts()->orderBy('name')->pluck('name')->all())->toBe(['Jane Smith', 'John Smith', 'Priya Patel'])
        ->and($smiths->name)->toBe('The Smiths')
        ->and($smiths->contacts()->orderBy('name')->pluck('name')->all())->toBe(['Jane Smith', 'John Smith'])
        ->and($this->host->contacts()->firstWhere('name', 'John Smith')->phone)->toBe('+12025550143');
});

test('a CSV without a name column is rejected', function () {
    Livewire::test('pages::contacts.index')
        ->set('file', UploadedFile::fake()->createWithContent('bad.csv', "email\nx@example.com\n"))
        ->call('import')
        ->assertHasErrors('file');

    expect($this->host->contacts()->count())->toBe(0);
});

test('closing the contact modal clears it, so the next one starts blank', function () {
    $contact = Contact::factory()->for($this->host, 'owner')->create(['name' => 'Jane Smith', 'email' => 'jane@example.com']);

    Livewire::test('pages::contacts.index')
        ->call('newContact')
        ->set('name', 'Half Typed')
        ->set('email', 'not-an-email')
        ->call('saveContact')
        ->assertHasErrors('email')
        ->call('resetContactForm')
        ->assertHasNoErrors()
        ->assertSet('name', '')
        ->assertSet('email', '')
        ->call('editContact', $contact->id)
        ->assertSet('name', 'Jane Smith')
        ->call('resetContactForm')
        ->assertSet('contactId', null)
        ->assertSet('name', '');
});

test('a host starts a household from the first contact and adds the rest to it', function () {
    $page = Livewire::test('pages::contacts.index')
        ->call('newContact')
        ->set('name', 'Tom Jones')
        ->call('startNewHousehold')
        ->assertSet('newHouseholdName', 'The Joneses')
        ->call('saveContact', true)
        ->assertHasNoErrors()
        ->assertDispatched('contact-next')
        ->assertSet('name', '')
        ->assertSet('creatingHousehold', false);

    $household = Household::sole();
    expect($household->name)->toBe('The Joneses')
        ->and($household->user_id)->toBe($this->host->id)
        ->and($page->get('contactHouseholdId'))->toBe($household->id);

    $page->set('name', 'Mary Jones')->call('saveContact');

    expect($household->contacts()->orderBy('name')->pluck('name')->all())->toBe(['Mary Jones', 'Tom Jones']);
});

test('a new household needs a name', function () {
    Livewire::test('pages::contacts.index')
        ->call('newContact')
        ->set('name', 'Cher')
        ->call('startNewHousehold')
        ->assertSet('newHouseholdName', '')
        ->call('saveContact')
        ->assertHasErrors(['newHouseholdName' => 'required']);

    expect(Contact::count())->toBe(0)->and(Household::count())->toBe(0);
});

test('renaming a contact renames them on their invitations', function () {
    $event = Event::factory()->for($this->host, 'host')->create();
    $household = Household::factory()->for($this->host, 'owner')->create(['name' => 'The Smiths']);
    $jane = Contact::factory()->for($this->host, 'owner')->create(['name' => 'Jane Smith', 'household_id' => $household->id]);
    $create = app(CreateInvitation::class);

    $own = $create->handle($event, 'Jane Smith', [$jane]);
    $custom = $create->handle($event, 'Jane and friends', [$jane]);
    $family = $create->forHousehold($event, $household);

    Livewire::test('pages::contacts.index')
        ->call('editContact', $jane->id)
        ->set('name', 'Jane Doe')
        ->call('saveContact')
        ->assertHasNoErrors();

    expect(Guest::where('contact_id', $jane->id)->pluck('name')->unique()->all())->toBe(['Jane Doe'])
        ->and($own->fresh()->name)->toBe('Jane Doe')
        ->and($custom->fresh()->name)->toBe('Jane and friends')
        ->and($family->fresh()->name)->toBe('The Smiths');

    $household->update(['name' => 'The Does']);

    expect($family->fresh()->name)->toBe('The Does');
});
