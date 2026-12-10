<?php

use App\Actions\Rsvp\ImportContacts;
use App\Models\Contact;
use App\Models\Household;
use App\Rules\PhoneNumber as PhoneRule;
use App\Support\PhoneNumber;
use Flux\Flux;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;

new #[Title('Contacts')] class extends Component {
    use WithFileUploads;

    #[Url(except: '')]
    public string $search = '';

    // Contact modal
    public ?int $contactId = null;

    public string $name = '';

    public string $email = '';

    public string $phone = '';

    public string $notes = '';

    public ?int $contactHouseholdId = null;

    /** True while the contact modal shows a name box for a household to create on save. */
    public bool $creatingHousehold = false;

    public string $newHouseholdName = '';

    // Household modal
    public ?int $householdId = null;

    public string $householdName = '';

    /** @var list<int> */
    public array $memberIds = [];

    public string $memberSearch = '';

    // Import
    public ?TemporaryUploadedFile $file = null;

    /**
     * @return Collection<int, Household>
     */
    #[Computed]
    public function households(): Collection
    {
        return Auth::user()->households()
            ->with(['contacts' => fn ($q) => $q->orderBy('name')])
            ->when($this->search !== '', fn (Builder $q) => $q->where(fn (Builder $q) => $q
                ->where('name', 'like', "%{$this->search}%")
                ->orWhereHas('contacts', fn (Builder $c) => $c->where('name', 'like', "%{$this->search}%"))))
            ->orderBy('name')
            ->get();
    }

    /**
     * @return Collection<int, Contact>
     */
    #[Computed]
    public function contacts(): Collection
    {
        return Auth::user()->contacts()
            ->with('household')
            ->when($this->search !== '', fn (Builder $q) => $q->where(fn (Builder $q) => $q
                ->where('name', 'like', "%{$this->search}%")
                ->orWhere('email', 'like', "%{$this->search}%")))
            ->orderBy('name')
            ->get();
    }

    /**
     * @return Collection<int, Contact>
     */
    #[Computed]
    public function memberChoices(): Collection
    {
        return Auth::user()->contacts()
            ->with('household')
            ->when($this->memberSearch !== '', fn (Builder $q) => $q->where('name', 'like', "%{$this->memberSearch}%"))
            ->orderBy('name')
            ->limit(100)
            ->get();
    }

    public function newContact(): void
    {
        $this->resetContactForm();
        Flux::modal('contact')->show();
    }

    /** Runs when the contact modal closes, however it closes. */
    public function resetContactForm(): void
    {
        $this->reset('contactId', 'name', 'email', 'phone', 'notes', 'contactHouseholdId', 'creatingHousehold', 'newHouseholdName');
        $this->resetValidation();
    }

    /** Switch the contact modal's household field to naming a new one, suggested from the surname. */
    public function startNewHousehold(): void
    {
        $this->creatingHousehold = true;
        $this->contactHouseholdId = null;
        $this->newHouseholdName = $this->suggestHouseholdName($this->name);
        $this->resetValidation(['contactHouseholdId', 'newHouseholdName']);
    }

    public function cancelNewHousehold(): void
    {
        $this->reset('creatingHousehold', 'newHouseholdName');
        $this->resetValidation('newHouseholdName');
    }

    /** "Jane Smith" → "The Smiths", "Tom Jones" → "The Joneses". Empty for a single name. */
    private function suggestHouseholdName(string $name): string
    {
        $parts = preg_split('/\s+/', trim($name)) ?: [];

        if (count($parts) < 2) {
            return '';
        }

        $surname = end($parts);

        return 'The '.$surname.(preg_match('/(s|x|z|ch|sh)$/i', $surname) ? 'es' : 's');
    }

    public function editContact(int $id): void
    {
        $contact = Auth::user()->contacts()->findOrFail($id);
        $this->contactId = $contact->id;
        $this->name = $contact->name;
        $this->email = (string) $contact->email;
        $this->phone = (string) PhoneNumber::display($contact->phone);
        $this->notes = (string) $contact->notes;
        $this->contactHouseholdId = $contact->household_id;
        $this->reset('creatingHousehold', 'newHouseholdName');
        $this->resetValidation();
        Flux::modal('contact')->show();
    }

    /**
     * @param  bool  $addAnother  keep the modal open for the next person, in the same household
     */
    public function saveContact(bool $addAnother = false): void
    {
        $data = $this->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['nullable', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:50', new PhoneRule],
            'notes' => ['nullable', 'string', 'max:2000'],
            'contactHouseholdId' => ['nullable', 'integer', Rule::exists('households', 'id')->where('user_id', Auth::id())],
            'newHouseholdName' => [Rule::requiredIf($this->creatingHousehold), 'nullable', 'string', 'max:255'],
        ], ['newHouseholdName.required' => __('Name the new household, or choose an existing one.')]);

        $contact = $this->contactId
            ? Auth::user()->contacts()->findOrFail($this->contactId)
            : Auth::user()->contacts()->make();

        $contact->fill([
            'name' => trim($data['name']),
            'email' => $data['email'] ?: null,
            'phone' => PhoneNumber::normalize($data['phone']),
            'notes' => $data['notes'] ?: null,
        ]);
        DB::transaction(function () use ($contact): void {
            if ($this->creatingHousehold) {
                $this->contactHouseholdId = Auth::user()->households()->create(['name' => trim($this->newHouseholdName)])->id;
                $this->reset('creatingHousehold', 'newHouseholdName');
            }

            $contact->household_id = $this->contactHouseholdId; // validated as the host's own, or just created
            $contact->save();
        });

        $this->refresh();

        if ($addAnother) {
            // Same household for the next person, which is usually why you'd add another.
            $this->reset('contactId', 'name', 'email', 'phone', 'notes');
            $this->resetValidation();
            $this->dispatch('contact-next');
            Flux::toast(variant: 'success', text: __(':name saved. Add the next person.', ['name' => $contact->name]));

            return;
        }

        Flux::modal('contact')->close();
        Flux::toast(variant: 'success', text: __('Contact saved.'));
    }

    public function deleteContact(int $id): void
    {
        $contact = Auth::user()->contacts()->findOrFail($id);
        $this->authorize('delete', $contact);
        $contact->delete();
        $this->refresh();
        Flux::toast(text: __(':name deleted.', ['name' => $contact->name]));
    }

    public function newHousehold(): void
    {
        $this->resetHouseholdForm();
        Flux::modal('household')->show();
    }

    /** Runs when the household modal closes, however it closes. */
    public function resetHouseholdForm(): void
    {
        $this->reset('householdId', 'householdName', 'memberIds', 'memberSearch');
        $this->resetValidation();
        unset($this->memberChoices);
    }

    /** Runs when the import modal closes, however it closes. */
    public function resetImportForm(): void
    {
        $this->reset('file');
        $this->resetValidation('file');
    }

    public function editHousehold(int $id): void
    {
        $household = Auth::user()->households()->with('contacts')->findOrFail($id);
        $this->householdId = $household->id;
        $this->householdName = $household->name;
        $this->memberIds = $household->contacts->modelKeys();
        $this->memberSearch = '';
        $this->resetValidation();
        Flux::modal('household')->show();
    }

    public function saveHousehold(): void
    {
        $this->validate([
            'householdName' => ['required', 'string', 'max:255'],
            'memberIds' => ['array', 'min:1'],
            'memberIds.*' => ['integer', Rule::exists('contacts', 'id')->where('user_id', Auth::id())],
        ], ['memberIds.min' => __('Pick at least one member.')]);

        $household = $this->householdId
            ? Auth::user()->households()->findOrFail($this->householdId)
            : Auth::user()->households()->make();

        DB::transaction(function () use ($household): void {
            $household->fill(['name' => trim($this->householdName)])->save();

            // Members leaving go to no household; members joining move here from any other.
            $household->contacts()->whereNotIn('id', $this->memberIds)->update(['household_id' => null]);
            Auth::user()->contacts()->whereIn('id', $this->memberIds)->update(['household_id' => $household->id]);
        });

        $this->refresh();
        Flux::modal('household')->close();
        Flux::toast(variant: 'success', text: __('Household saved.'));
    }

    public function deleteHousehold(int $id): void
    {
        $household = Auth::user()->households()->findOrFail($id);
        $this->authorize('delete', $household);
        $household->delete();
        $this->refresh();
        Flux::toast(text: __(':name deleted. Its contacts were kept.', ['name' => $household->name]));
    }

    public function import(ImportContacts $import): void
    {
        $this->validate(['file' => ['required', 'file', 'mimes:csv,txt', 'max:1024']]);

        $stats = $import->handle(Auth::user(), $this->file->getRealPath());

        $this->reset('file');
        $this->refresh();
        Flux::modal('import')->close();
        Flux::toast(variant: 'success', text: __('Imported :c contacts and :h households.', ['c' => $stats['contacts'], 'h' => $stats['households']])
            .($stats['skipped'] ? ' '.__(':n rows without a name were skipped.', ['n' => $stats['skipped']]) : '')
            .($stats['bad_phones'] ? ' '.__(':n phone numbers couldn\'t be read and were left blank.', ['n' => $stats['bad_phones']]) : ''));
    }

    private function refresh(): void
    {
        unset($this->households, $this->contacts, $this->memberChoices);
    }
}; ?>

<div class="mx-auto w-full max-w-6xl space-y-8">
    <div class="flex flex-wrap items-center gap-3">
        <flux:heading size="xl" level="1" class="me-auto">{{ __('Contacts') }}</flux:heading>
        <flux:input wire:model.live.debounce.300ms="search" icon="magnifying-glass" :placeholder="__('Search')" size="sm" class="max-w-56" clearable />
        <flux:modal.trigger name="import">
            <flux:button size="sm" icon="arrow-up-tray">{{ __('Import CSV') }}</flux:button>
        </flux:modal.trigger>
        <flux:button size="sm" icon="user-group" wire:click="newHousehold">{{ __('New household') }}</flux:button>
        <flux:button size="sm" variant="primary" icon="user-plus" wire:click="newContact">{{ __('New contact') }}</flux:button>
    </div>

    <div class="grid grid-cols-1 gap-8 lg:grid-cols-5">
        {{-- Households --}}
        <section class="space-y-3 lg:col-span-2">
            <flux:heading size="lg">{{ __('Households') }}</flux:heading>
            <flux:text size="sm">{{ __('People you usually invite together. Each household gets one invitation and one private link.') }}</flux:text>

            @forelse ($this->households as $household)
                <div wire:key="household-{{ $household->id }}" class="rounded-xl border border-zinc-200 p-4 dark:border-zinc-700">
                    <div class="flex items-center gap-2">
                        <flux:heading class="me-auto">{{ $household->name }}</flux:heading>
                        <flux:button size="xs" variant="ghost" icon="pencil" wire:click="editHousehold({{ $household->id }})" :aria-label="__('Edit')" />
                        <flux:button size="xs" variant="ghost" icon="trash" wire:click="deleteHousehold({{ $household->id }})"
                                     wire:confirm="{{ __('Delete :name? Its contacts and past invitations are kept.', ['name' => $household->name]) }}" :aria-label="__('Delete')" />
                    </div>
                    <div class="mt-2 flex flex-wrap gap-1.5">
                        @forelse ($household->contacts as $member)
                            <x-chip>{{ $member->name }}</x-chip>
                        @empty
                            <flux:text size="sm">{{ __('No members') }}</flux:text>
                        @endforelse
                    </div>
                </div>
            @empty
                <div class="rounded-xl border border-dashed border-zinc-300 p-6 text-center dark:border-zinc-700">
                    <flux:text>{{ $search ? __('No households match.') : __('No households yet. A household is people who reply together, like a couple or a family; they share one invitation.') }}</flux:text>
                </div>
            @endforelse
        </section>

        {{-- Contacts --}}
        <section class="space-y-3 lg:col-span-3">
            <flux:heading size="lg">{{ __('People') }} <span class="text-zinc-400">{{ $this->contacts->count() }}</span></flux:heading>

            @if ($this->contacts->isEmpty())
                <div class="rounded-xl border border-dashed border-zinc-300 px-6 py-12 text-center dark:border-zinc-700">
                    @if ($search)
                        <flux:text>{{ __('No one matches.') }}</flux:text>
                    @else
                        <flux:icon.users class="mx-auto size-8 text-zinc-400" />
                        <flux:heading class="mt-2">{{ __('Your guest book is empty') }}</flux:heading>
                        <flux:text>{{ __('Add people one at a time, or import a spreadsheet with Name, Email, Phone and Household columns.') }}</flux:text>
                        <div class="mt-4 flex justify-center gap-2">
                            <flux:modal.trigger name="import">
                                <flux:button size="sm" icon="arrow-up-tray">{{ __('Import CSV') }}</flux:button>
                            </flux:modal.trigger>
                            <flux:button size="sm" variant="primary" icon="user-plus" wire:click="newContact">{{ __('New contact') }}</flux:button>
                        </div>
                    @endif
                </div>
            @else
                <flux:table>
                    <flux:table.columns>
                        <flux:table.column>{{ __('Name') }}</flux:table.column>
                        <flux:table.column class="max-sm:hidden">{{ __('Email') }}</flux:table.column>
                        <flux:table.column class="max-md:hidden">{{ __('Phone') }}</flux:table.column>
                        <flux:table.column>{{ __('Household') }}</flux:table.column>
                        <flux:table.column></flux:table.column>
                    </flux:table.columns>
                    <flux:table.rows>
                        @foreach ($this->contacts as $contact)
                            <flux:table.row :key="'contact-'.$contact->id">
                                <flux:table.cell variant="strong">{{ $contact->name }}</flux:table.cell>
                                <flux:table.cell class="max-sm:hidden">{{ $contact->email }}</flux:table.cell>
                                <flux:table.cell class="max-md:hidden">
                                    {{ PhoneNumber::display($contact->phone) }}
                                    @if ($contact->phone && $contact->sms_opted_out_at)
                                        <x-chip color="zinc" title="{{ __('Replied STOP to a text. They\'ll get email only until they text START.') }}">{{ __('no texts') }}</x-chip>
                                    @endif
                                </flux:table.cell>
                                <flux:table.cell>{{ $contact->household?->name }}</flux:table.cell>
                                <flux:table.cell align="end">
                                    <flux:button size="xs" variant="ghost" icon="pencil" wire:click="editContact({{ $contact->id }})" :aria-label="__('Edit')" />
                                    <flux:button size="xs" variant="ghost" icon="trash" wire:click="deleteContact({{ $contact->id }})"
                                                 wire:confirm="{{ __('Delete :name from your contacts? Existing invitations keep their name.', ['name' => $contact->name]) }}" :aria-label="__('Delete')" />
                                </flux:table.cell>
                            </flux:table.row>
                        @endforeach
                    </flux:table.rows>
                </flux:table>
            @endif
        </section>
    </div>

    {{-- Contact modal --}}
    <flux:modal name="contact" class="w-full max-w-md" wire:close="resetContactForm">
        <form wire:submit="saveContact" class="space-y-4">
            <flux:heading size="lg">{{ $contactId ? __('Edit contact') : __('New contact') }}</flux:heading>
            <flux:input wire:model="name" :label="__('Name')" x-ref="contactName" x-on:contact-next.window="$el.focus()" />
            <flux:input wire:model="email" type="email" :label="__('Email')" :badge="__('Optional')" />
            <flux:input wire:model="phone" type="tel" :label="__('Phone')" :badge="__('Optional')"
                        :description="__('Used for text invitations. Include the country code for numbers outside :region.', ['region' => config('rsvp.phone_region')])" />
            <flux:textarea wire:model="notes" rows="2" :label="__('Notes')" :badge="__('Optional')" />
            @if ($creatingHousehold)
                <flux:field>
                    <div class="flex items-center justify-between">
                        <flux:label>{{ __('New household') }}</flux:label>
                        @if (Auth::user()->households()->exists())
                            <flux:button size="xs" variant="ghost" wire:click="cancelNewHousehold">{{ __('Choose existing') }}</flux:button>
                        @endif
                    </div>
                    <flux:input wire:model="newHouseholdName" :placeholder="__('The Smiths')" autofocus />
                    <flux:description>{{ __('Created when you save. Add the rest of the household with “Save and add another”.') }}</flux:description>
                    <flux:error name="newHouseholdName" />
                </flux:field>
            @else
                <flux:field>
                    <div class="flex items-center justify-between">
                        <flux:label>{{ __('Household') }}</flux:label>
                        <flux:button size="xs" variant="ghost" icon="plus" wire:click="startNewHousehold">{{ __('New household') }}</flux:button>
                    </div>
                    @if (Auth::user()->households()->exists())
                        <flux:select wire:model="contactHouseholdId">
                            <flux:select.option value="">{{ __('None') }}</flux:select.option>
                            @foreach (Auth::user()->households()->orderBy('name')->get() as $household)
                                <flux:select.option :value="$household->id">{{ $household->name }}</flux:select.option>
                            @endforeach
                        </flux:select>
                        <flux:error name="contactHouseholdId" />
                    @else
                        <flux:text size="sm">{{ __('None yet. People in a household share one invitation.') }}</flux:text>
                    @endif
                </flux:field>
            @endif
            <div class="flex flex-wrap justify-end gap-2">
                <flux:modal.close><flux:button variant="ghost">{{ __('Cancel') }}</flux:button></flux:modal.close>
                @unless ($contactId)
                    <flux:button wire:click="saveContact(true)">{{ __('Save and add another') }}</flux:button>
                @endunless
                <flux:button type="submit" variant="primary">{{ __('Save') }}</flux:button>
            </div>
        </form>
    </flux:modal>

    {{-- Household modal --}}
    <flux:modal name="household" class="w-full max-w-md" wire:close="resetHouseholdForm">
        <form wire:submit="saveHousehold" class="space-y-4">
            <flux:heading size="lg">{{ $householdId ? __('Edit household') : __('New household') }}</flux:heading>
            <flux:input wire:model="householdName" :label="__('Name')" :placeholder="__('The Smiths')" required />
            <div class="space-y-2">
                <flux:label>{{ __('Members') }}</flux:label>
                <flux:input wire:model.live.debounce.300ms="memberSearch" size="sm" icon="magnifying-glass" :placeholder="__('Search contacts')" />
                {{-- One group for the array, so its error shows once below rather than under every checkbox. --}}
                <flux:checkbox.group wire:model="memberIds" class="max-h-56 space-y-1 overflow-y-auto rounded-lg border border-zinc-200 p-2 dark:border-zinc-700">
                    @forelse ($this->memberChoices as $contact)
                        <flux:checkbox :value="$contact->id" wire:key="member-{{ $contact->id }}"
                                       :label="$contact->name"
                                       :description="$contact->household_id && $contact->household_id !== $householdId
                                           ? __('In :household — choosing moves them here', ['household' => $contact->household->name])
                                           : null" />
                    @empty
                        <flux:text size="sm" class="p-1">{{ __('Add contacts first.') }}</flux:text>
                    @endforelse
                </flux:checkbox.group>
                <flux:error name="memberIds" />
            </div>
            <div class="flex justify-end gap-2">
                <flux:modal.close><flux:button variant="ghost">{{ __('Cancel') }}</flux:button></flux:modal.close>
                <flux:button type="submit" variant="primary">{{ __('Save') }}</flux:button>
            </div>
        </form>
    </flux:modal>

    {{-- Import modal --}}
    <flux:modal name="import" class="w-full max-w-md" wire:close="resetImportForm">
        <form wire:submit="import" class="space-y-4">
            <flux:heading size="lg">{{ __('Import contacts') }}</flux:heading>
            <flux:text>
                {{ __('Upload a CSV whose first row has a name column, and optionally email, phone and household. People with the same household are grouped together.') }}
            </flux:text>
            <pre class="rounded-lg bg-zinc-100 p-3 text-xs dark:bg-zinc-800">name,email,household
Jane Smith,jane@example.com,The Smiths
John Smith,,The Smiths
Priya Patel,priya@example.com,</pre>
            <input type="file" wire:model="file" accept=".csv,text/csv" class="block w-full text-sm" />
            <flux:error name="file" />
            <div class="flex justify-end gap-2">
                <flux:modal.close><flux:button variant="ghost">{{ __('Cancel') }}</flux:button></flux:modal.close>
                <flux:button type="submit" variant="primary" wire:loading.attr="disabled" wire:target="file">{{ __('Import') }}</flux:button>
            </div>
        </form>
    </flux:modal>
</div>
