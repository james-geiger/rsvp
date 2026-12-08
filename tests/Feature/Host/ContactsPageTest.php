<?php

use App\Models\Contact;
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
        ->set('contactHouseholdIds', [$household->id])
        ->call('saveContact')
        ->assertHasNoErrors();

    $jane = $this->host->contacts()->sole();
    expect($jane->name)->toBe('Jane Smith')
        ->and($jane->households->modelKeys())->toBe([$household->id]);

    Livewire::test('pages::contacts.index')
        ->call('editContact', $jane->id)
        ->assertSet('email', 'jane@example.com')
        ->set('email', 'not-an-email')
        ->call('saveContact')
        ->assertHasErrors('email')
        ->set('email', '')
        ->set('contactHouseholdIds', [])
        ->call('saveContact')
        ->assertHasNoErrors();

    expect($jane->fresh()->email)->toBeNull()
        ->and($jane->households()->count())->toBe(0);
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
    $household->contacts()->attach(Contact::factory()->for($this->host, 'owner')->create());

    Livewire::test('pages::contacts.index')->call('deleteHousehold', $household->id);

    expect($household->fresh())->toBeNull()
        ->and($this->host->contacts()->count())->toBe(1);
});

test('a CSV import creates contacts and groups them into households', function () {
    $this->host->contacts()->create(['name' => 'Jane Smith', 'email' => 'jane@example.com']);

    $csv = "\u{FEFF}Name,Email,Phone,Household\n"
        ."Jane Smith,jane@example.com,,The Smiths\n"
        ."John Smith,,555-1234,The Smiths\n"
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
        ->and($this->host->contacts()->firstWhere('name', 'John Smith')->phone)->toBe('555-1234');
});

test('a CSV without a name column is rejected', function () {
    Livewire::test('pages::contacts.index')
        ->set('file', UploadedFile::fake()->createWithContent('bad.csv', "email\nx@example.com\n"))
        ->call('import')
        ->assertHasErrors('file');

    expect($this->host->contacts()->count())->toBe(0);
});
