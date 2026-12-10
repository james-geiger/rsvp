<?php

use App\Actions\Events\DuplicateEvent;
use App\Actions\Notify\SendInvitation;
use App\Actions\Rsvp\CreateInvitation;
use App\Actions\Rsvp\RecordRsvp;
use App\Enums\DeliveryKind;
use App\Enums\EventState;
use App\Enums\GuestStatus;
use App\Enums\InvitationStatus;
use App\Enums\RsvpActor;
use App\Models\Contact;
use App\Models\Event;
use App\Models\Household;
use App\Models\Invitation;
use App\Models\RsvpActivity;
use Flux\Flux;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;

new class extends Component {
    #[Locked]
    public Event $event;

    #[Url(except: '')]
    public string $search = '';

    #[Url(except: 'all')]
    public string $filter = 'all';

    // "Invite" modal
    public string $inviteMode = 'household';

    public ?int $inviteHouseholdId = null;

    /** @var list<int> */
    public array $inviteContactIds = [];

    public string $inviteNewNames = '';

    public string $inviteName = '';

    public string $inviteContactSearch = '';

    public int $inviteExtraGuests = 0;

    public bool $inviteUnlimited = false;

    // "Edit invitation" modal
    public ?int $editingId = null;

    public string $editName = '';

    public int $editExtraGuests = 0;

    public bool $editUnlimited = false;

    public string $editNewGuest = '';

    public function mount(Event $event): void
    {
        $this->authorize('view', $event);
        $this->event = $event->load('questions');
        $this->resetInviteAllowance();
    }

    private function resetInviteAllowance(): void
    {
        $this->inviteExtraGuests = $this->event->default_extra_guests ?? 1;
        $this->inviteUnlimited = $this->event->default_extra_guests === null;
    }

    public function render()
    {
        return $this->view()->title($this->event->title);
    }

    /**
     * @return Collection<int, Invitation>
     */
    #[Computed]
    public function invitations(): Collection
    {
        $named = fn (Builder $q) => $q->where('is_extra', false);

        return $this->event->invitations()
            ->with(['guests.answers', 'guests.contact', 'latestMessage', 'deliveries.contact'])
            ->when($this->search !== '', function (Builder $query): void {
                $term = '%'.str_replace(['%', '_'], ['\%', '\_'], $this->search).'%';
                $query->where(fn (Builder $q) => $q
                    ->where('name', 'like', $term)
                    ->orWhereHas('guests', fn (Builder $g) => $g->where('name', 'like', $term)));
            })
            ->when($this->filter === 'not_responded', fn (Builder $q) => $q
                ->whereDoesntHave('guests', fn (Builder $g) => $named($g)->where('status', '!=', GuestStatus::Pending)))
            ->when($this->filter === 'complete', fn (Builder $q) => $q
                ->whereDoesntHave('guests', fn (Builder $g) => $named($g)->where('status', GuestStatus::Pending)))
            ->when($this->filter === 'partial', fn (Builder $q) => $q
                ->whereHas('guests', fn (Builder $g) => $named($g)->where('status', GuestStatus::Pending))
                ->whereHas('guests', fn (Builder $g) => $named($g)->where('status', '!=', GuestStatus::Pending)))
            ->when(GuestStatus::tryFrom($this->filter), fn (Builder $q, GuestStatus $status) => $q
                ->whereHas('guests', fn (Builder $g) => $g->where('status', $status)))
            ->orderBy('name')
            ->get();
    }

    /**
     * @return array<string, int>
     */
    #[Computed]
    public function counts(): array
    {
        return $this->event->statusCounts();
    }

    /**
     * @return array{responded: int, total: int}
     */
    #[Computed]
    public function householdProgress(): array
    {
        $total = $this->event->invitations()->count();
        $waiting = $this->event->invitations()
            ->whereHas('guests', fn (Builder $g) => $g->where('is_extra', false)->where('status', GuestStatus::Pending))
            ->count();

        return ['responded' => $total - $waiting, 'total' => $total];
    }

    /**
     * @return Collection<int, RsvpActivity>
     */
    #[Computed]
    public function activities(): Collection
    {
        return RsvpActivity::query()
            ->whereIn('invitation_id', $this->event->invitations()->select('id'))
            ->with(['guest', 'invitation'])
            ->latest('id')
            ->limit(25)
            ->get();
    }

    /**
     * @return Collection<int, Household>
     */
    #[Computed]
    public function availableHouseholds(): Collection
    {
        return Auth::user()->households()
            ->whereNotIn('id', $this->event->invitations()->whereNotNull('household_id')->select('household_id'))
            ->withCount('contacts')
            ->orderBy('name')
            ->get();
    }

    /**
     * @return Collection<int, Contact>
     */
    #[Computed]
    public function availableContacts(): Collection
    {
        $invited = DB::table('guests')
            ->join('invitations', 'invitations.id', '=', 'guests.invitation_id')
            ->where('invitations.event_id', $this->event->id)
            ->whereNotNull('guests.contact_id')
            ->select('guests.contact_id');

        return Auth::user()->contacts()
            ->whereNotIn('id', $invited)
            ->when($this->inviteContactSearch !== '', fn (Builder $q) => $q->where('name', 'like', '%'.$this->inviteContactSearch.'%'))
            ->orderBy('name')
            ->limit(50)
            ->get();
    }

    public function updatedInviteHouseholdId(): void
    {
        $this->inviteName = (string) $this->availableHouseholds->firstWhere('id', $this->inviteHouseholdId)?->name;
    }

    public function invite(CreateInvitation $create): void
    {
        $this->authorize('update', $this->event);

        $this->validate([
            'inviteMode' => ['required', Rule::in(['household', 'people'])],
            'inviteExtraGuests' => ['integer', 'min:0', 'max:20'],
            'inviteUnlimited' => ['boolean'],
            'inviteName' => ['nullable', 'string', 'max:255'],
            'inviteHouseholdId' => ['required_if:inviteMode,household', 'nullable', Rule::in($this->availableHouseholds->modelKeys())],
            'inviteContactIds.*' => ['integer', Rule::in($this->availableContacts->modelKeys())],
            'inviteNewNames' => ['nullable', 'string', 'max:2000'],
        ], ['inviteHouseholdId.required_if' => __('Choose a household.')]);

        if ($this->inviteMode === 'household') {
            $household = Auth::user()->households()->findOrFail($this->inviteHouseholdId);

            if ($household->contacts()->doesntExist()) {
                $this->addError('inviteHouseholdId', __('This household has no members yet.'));

                return;
            }

            $invitation = $create->forHousehold($this->event, $household, $this->inviteAllowance());

            if (trim($this->inviteName) !== '' && $this->inviteName !== $household->name) {
                $invitation->update(['name' => trim($this->inviteName)]);
            }

            $invited = $invitation->name;
        } else {
            $guests = Auth::user()->contacts()->whereIn('id', $this->inviteContactIds)->orderBy('name')->get()->all();

            foreach (preg_split('/[\r\n]+/', $this->inviteNewNames) ?: [] as $name) {
                if (trim($name) !== '') {
                    $guests[] = Auth::user()->contacts()->create(['name' => trim($name)]);
                }
            }

            if ($guests === []) {
                $this->addError('inviteContactIds', __('Pick at least one person, or type a name.'));

                return;
            }

            // People picked one by one each get their own invitation; households group people.
            DB::transaction(function () use ($create, $guests): void {
                foreach ($guests as $guest) {
                    $create->handle($this->event, $guest->name, [$guest], $this->inviteAllowance());
                }
            });

            $invited = count($guests) === 1 ? $guests[0]->name : trans_choice(':count person|:count people', count($guests));
        }

        $this->resetInviteForm();
        $this->refresh();
        Flux::modal('invite')->close();
        Flux::toast(variant: 'success', text: __(':name invited.', ['name' => $invited]));
    }

    /** Runs when the invite modal closes, however it closes. Keeps the household/people choice. */
    public function resetInviteForm(): void
    {
        $this->reset('inviteHouseholdId', 'inviteContactIds', 'inviteNewNames', 'inviteName', 'inviteContactSearch');
        $this->resetInviteAllowance();
        $this->resetValidation();
    }

    /**
     * Runs when the edit-invitation modal closes, however it closes. Keeps editingId so the
     * dialog doesn't empty out while it animates closed.
     */
    public function resetEditInvitationForm(): void
    {
        $this->reset('editName', 'editExtraGuests', 'editUnlimited', 'editNewGuest');
        $this->resetValidation();
    }

    /** Runs when the duplicate modal closes, however it closes. */
    public function resetDuplicateForm(): void
    {
        $this->reset('duplicateWithGuests');
    }

    private function inviteAllowance(): ?int
    {
        return $this->inviteUnlimited ? null : $this->inviteExtraGuests;
    }

    public function setStatus(int $guestId, string $status, RecordRsvp $rsvp): void
    {
        $this->authorize('update', $this->event);
        $invitation = $this->event->invitations()->whereHas('guests', fn (Builder $q) => $q->whereKey($guestId))->firstOrFail();

        $rsvp->handle($invitation, ['guests' => [$guestId => ['status' => $status]]], RsvpActor::Host);
        $this->refresh();
    }

    public function editInvitation(int $id): void
    {
        $invitation = $this->event->invitations()->findOrFail($id);
        $this->editingId = $invitation->id;
        $this->editName = $invitation->name;
        $this->editExtraGuests = $invitation->extra_guests_allowed ?? 1;
        $this->editUnlimited = $invitation->allowsUnlimitedExtraGuests();
        $this->editNewGuest = '';
        $this->resetValidation();
        Flux::modal('edit-invitation')->show();
    }

    #[Computed]
    public function editing(): ?Invitation
    {
        return $this->editingId ? $this->event->invitations()->with('guests')->find($this->editingId) : null;
    }

    public function saveInvitation(): void
    {
        $this->authorize('update', $this->event);
        $invitation = $this->event->invitations()->findOrFail($this->editingId);

        $this->validate([
            'editName' => ['required', 'string', 'max:255'],
            'editExtraGuests' => ['integer', 'min:0', 'max:20'],
            'editUnlimited' => ['boolean'],
        ]);

        $invitation->update([
            'name' => trim($this->editName),
            'extra_guests_allowed' => $this->editUnlimited ? null : $this->editExtraGuests,
        ]);
        $this->refresh();
        Flux::modal('edit-invitation')->close();
        Flux::toast(variant: 'success', text: __('Invitation updated.'));
    }

    public function addGuestToInvitation(): void
    {
        $this->authorize('update', $this->event);
        $invitation = $this->event->invitations()->findOrFail($this->editingId);
        $this->validate(['editNewGuest' => ['required', 'string', 'max:255']]);

        $contact = Auth::user()->contacts()->make(['name' => trim($this->editNewGuest)]);
        $contact->household_id = $invitation->household_id; // joins the invited household, if any
        $contact->save();
        $invitation->guests()->create(['contact_id' => $contact->id, 'name' => $contact->name]);

        $this->editNewGuest = '';
        $this->refresh();
    }

    public function removeGuest(int $guestId): void
    {
        $this->authorize('update', $this->event);
        $invitation = $this->event->invitations()->findOrFail($this->editingId);

        if ($invitation->guests()->where('is_extra', false)->count() <= 1 && $invitation->guests()->whereKey($guestId)->where('is_extra', false)->exists()) {
            $this->addError('editNewGuest', __('An invitation needs at least one named guest. Remove the invitation instead.'));

            return;
        }

        $invitation->guests()->whereKey($guestId)->delete();
        $this->refresh();
    }

    public function removeInvitation(int $id): void
    {
        $this->authorize('update', $this->event);
        $invitation = $this->event->invitations()->findOrFail($id);
        $invitation->delete();

        if ($this->editingId === $id) {
            $this->editingId = null;
            Flux::modal('edit-invitation')->close();
        }

        $this->refresh();
        Flux::toast(text: __(':name removed.', ['name' => $invitation->name]));
    }

    public function clearFilters(): void
    {
        $this->search = '';
        $this->filter = 'all';
    }

    public bool $duplicateWithGuests = true;

    public function duplicate(DuplicateEvent $duplicate): void
    {
        $this->authorize('update', $this->event);
        $copy = $duplicate->handle($this->event, $this->duplicateWithGuests);

        Flux::toast(variant: 'success', text: __('Copied as a draft. Set the new date, then publish.'));
        $this->redirectRoute('events.edit', $copy, navigate: true);
    }

    public function setState(string $state): void
    {
        $this->authorize('update', $this->event);
        $this->event->update(['state' => EventState::from($state)]);
    }

    /**
     * Invitations not sent yet.
     *
     * @return Collection<int, Invitation>
     */
    private function unsentInvitations(): Collection
    {
        return $this->event->invitations()->with('guests.contact')->whereNull('sent_at')->get();
    }

    /**
     * Sent invitations where someone named hasn't replied.
     *
     * @return Collection<int, Invitation>
     */
    private function unansweredInvitations(): Collection
    {
        return $this->event->invitations()->with('guests.contact')
            ->whereNotNull('sent_at')
            ->whereHas('guests', fn (Builder $g) => $g->where('is_extra', false)->where('status', GuestStatus::Pending))
            ->get();
    }

    /**
     * What "Send invitations" and "Send reminders" would send, for the confirmation dialog.
     *
     * @return array{invite: array{invitations: int, emails: int, texts: int, unreachable: int}, remind: array{invitations: int, emails: int, texts: int, unreachable: int}}
     */
    #[Computed]
    public function sendPreview(): array
    {
        $send = app(SendInvitation::class);

        return [
            'invite' => $send->preview($this->unsentInvitations(), DeliveryKind::Invitation),
            'remind' => $send->preview($this->unansweredInvitations(), DeliveryKind::Reminder),
        ];
    }

    public function sendAll(string $kind, SendInvitation $send): void
    {
        $this->authorize('update', $this->event);
        $kind = DeliveryKind::from($kind);

        if ($this->event->state !== EventState::Published) {
            Flux::toast(variant: 'warning', text: __('Publish the event before sending.'));

            return;
        }

        $invitations = $kind === DeliveryKind::Invitation ? $this->unsentInvitations() : $this->unansweredInvitations();
        $sent = $invitations->filter(fn (Invitation $i) => $send->handle($i->setRelation('event', $this->event), $kind) > 0)->count();

        unset($this->sendPreview);
        $this->refresh();
        Flux::modal('send')->close();
        Flux::toast(variant: 'success', text: $kind === DeliveryKind::Reminder
            ? trans_choice('Reminder sent to :count household.|Reminders sent to :count households.', $sent)
            : trans_choice('Invitation sent to :count household.|Invitations sent to :count households.', $sent));
    }

    public function sendOne(int $id, string $kind, SendInvitation $send): void
    {
        $this->authorize('update', $this->event);
        $invitation = $this->event->invitations()->findOrFail($id)->setRelation('event', $this->event);

        if ($this->event->state !== EventState::Published) {
            Flux::toast(variant: 'warning', text: __('Publish the event before sending.'));

            return;
        }

        $count = $send->handle($invitation, DeliveryKind::from($kind));

        unset($this->sendPreview);
        $this->refresh();
        Flux::toast(
            variant: $count > 0 ? 'success' : 'warning',
            text: $count > 0
                ? __('Sent to :name.', ['name' => $invitation->name])
                : __(':name has no email or phone number to send to. Copy their link instead.', ['name' => $invitation->name]),
        );
    }

    private function refresh(): void
    {
        unset($this->invitations, $this->counts, $this->householdProgress, $this->activities,
            $this->availableHouseholds, $this->availableContacts, $this->editing);
    }
}; ?>

@php
    $start = $event->localStartsAt();
    $end = $event->localEndsAt();
    $questions = $event->questions->keyBy('id');
    $statusChoices = [...$event->offeredStatuses(), \App\Enums\GuestStatus::Pending];
@endphp

<div class="mx-auto w-full max-w-6xl space-y-8">
    {{-- Header --}}
    <div class="flex flex-col gap-6 md:flex-row md:items-start">
        <x-event-cover :event="$event" class="aspect-[16/9] w-full shrink-0 rounded-xl md:w-64" />

        <div class="min-w-0 flex-1 space-y-2">
            <div class="flex flex-wrap items-center gap-2">
                <flux:heading size="xl" level="1" class="truncate">{{ $event->title }}</flux:heading>
                <flux:dropdown>
                    <button type="button" class="cursor-pointer" aria-label="{{ __('Change status') }}">
                    <x-chip chevron :color="match ($event->state) { \App\Enums\EventState::Published => 'lime', \App\Enums\EventState::Cancelled => 'red', default => 'zinc' }">
                        {{ ucfirst($event->state->value) }}
                    </x-chip>
                    </button>
                    <flux:menu>
                        <flux:menu.item wire:click="setState('published')" icon="globe-alt">{{ __('Published — guests can reply') }}</flux:menu.item>
                        <flux:menu.item wire:click="setState('draft')" icon="pencil-square">{{ __('Draft — hidden from guests') }}</flux:menu.item>
                        <flux:menu.item wire:click="setState('cancelled')" icon="x-circle" variant="danger">{{ __('Cancelled') }}</flux:menu.item>
                    </flux:menu>
                </flux:dropdown>
            </div>
            <flux:text class="flex items-center gap-2">
                <flux:icon.calendar variant="micro" />
                {{ $start->format('l, F j, Y · g:i A') }}@if ($end) – {{ $end->isSameDay($start) ? $end->format('g:i A') : $end->format('M j, g:i A') }}@endif
                <span class="text-zinc-400">{{ $start->format('T') }}</span>
            </flux:text>
            @if ($event->location_name || $event->location_address)
                <flux:text class="flex items-center gap-2">
                    <flux:icon.map-pin variant="micro" />
                    {{ collect([$event->location_name, $event->location_address])->filter()->join(' · ') }}
                </flux:text>
            @endif
            @if ($event->rsvp_deadline)
                <flux:text class="flex items-center gap-2">
                    <flux:icon.clock variant="micro" />
                    {{ __('Reply by :date', ['date' => $event->rsvp_deadline->setTimezone($event->timezone)->format('M j')]) }}
                </flux:text>
            @endif

            <flux:text class="flex items-center gap-2">
                @if ($event->isOpen())
                    <flux:icon.globe-alt variant="micro" />
                    {{ __('Anyone with the shared link can reply') }}
                @else
                    <flux:icon.lock-closed variant="micro" />
                    {{ $event->details_public ? __('Invite only') : __('Invite only · details hidden on the shared link') }}
                @endif
            </flux:text>

            <div class="flex flex-wrap gap-2 pt-2">
                <flux:button size="sm" icon="link" x-data
                             x-on:click="navigator.clipboard.writeText(@js($event->publicUrl())); $flux.toast(@js(__('Shared link copied')))">
                    {{ __('Copy shared link') }}
                </flux:button>
                @if ($event->state === EventState::Published)
                    <flux:modal.trigger name="send">
                        <flux:button size="sm" icon="paper-airplane" variant="primary">{{ __('Send invitations') }}</flux:button>
                    </flux:modal.trigger>
                @else
                    <flux:tooltip :content="__('Publish the event to send invitations')">
                        <flux:button size="sm" icon="paper-airplane" disabled>{{ __('Send invitations') }}</flux:button>
                    </flux:tooltip>
                @endif
                <flux:button size="sm" icon="pencil" :href="route('events.edit', $event)" wire:navigate>{{ __('Edit') }}</flux:button>
                <flux:dropdown>
                    <flux:button size="sm" icon="ellipsis-horizontal" :aria-label="__('More')" />
                    <flux:menu>
                        <flux:modal.trigger name="duplicate">
                            <flux:menu.item icon="document-duplicate">{{ __('Duplicate…') }}</flux:menu.item>
                        </flux:modal.trigger>
                        <flux:menu.item icon="arrow-down-tray" :href="route('events.export', $event)">{{ __('Export guest list (CSV)') }}</flux:menu.item>
                    </flux:menu>
                </flux:dropdown>
            </div>
        </div>
    </div>

    {{-- Totals --}}
    <div class="grid grid-cols-2 gap-3 sm:grid-cols-5 [&>*]:min-w-0">
        @foreach ($event->reportedStatuses($this->counts) as $status)
            <button type="button" wire:click="$set('filter', '{{ $status->value }}')"
                    class="rounded-xl border p-4 text-start transition hover:border-zinc-400 {{ $filter === $status->value ? 'border-zinc-900 dark:border-white' : 'border-zinc-200 dark:border-zinc-700' }}">
                <div class="text-3xl font-semibold tabular-nums">{{ $this->counts[$status->value] }}</div>
                <x-guest-status :event="$event" :status="$status" class="mt-1" />
            </button>
        @endforeach
        <div class="col-span-2 rounded-xl border border-zinc-200 p-4 sm:col-span-1 dark:border-zinc-700">
            <div class="text-3xl font-semibold tabular-nums">{{ $this->householdProgress['responded'] }}<span class="text-lg text-zinc-400">/{{ $this->householdProgress['total'] }}</span></div>
            <flux:text size="sm" class="mt-1">{{ __('households replied') }}</flux:text>
        </div>
    </div>

    <div class="grid grid-cols-1 gap-8 lg:grid-cols-3">
        {{-- Guest list --}}
        <section class="min-w-0 space-y-4 lg:col-span-2" x-data="{ expandAll: false }">
            <div class="flex flex-wrap items-center gap-3">
                <flux:heading size="lg" class="me-auto">{{ __('Guest list') }}</flux:heading>
                <flux:modal.trigger name="invite">
                    <flux:button variant="primary" size="sm" icon="user-plus">{{ __('Invite') }}</flux:button>
                </flux:modal.trigger>
            </div>

            <div class="flex flex-wrap items-center gap-3">
                <flux:input wire:model.live.debounce.300ms="search" icon="magnifying-glass" :placeholder="__('Search guests')" size="sm" class="w-full sm:max-w-56" clearable />
                <flux:select wire:model.live="filter" size="sm" class="w-full sm:max-w-56">
                    <flux:select.option value="all">{{ __('All households') }}</flux:select.option>
                    @foreach (\App\Enums\InvitationStatus::cases() as $s)
                        <flux:select.option :value="$s->value">{{ $s->label() }}</flux:select.option>
                    @endforeach
                    @foreach ($event->reportedStatuses($this->counts) as $s)
                        <flux:select.option :value="$s->value">
                            {{ $s === \App\Enums\GuestStatus::Pending ? __('Anyone not replied') : __('Anyone :label', ['label' => mb_strtolower($event->labelFor($s))]) }}
                        </flux:select.option>
                    @endforeach
                </flux:select>
                @if ($questions->isNotEmpty())
                    <flux:button size="sm" variant="ghost" class="ms-auto" x-on:click="expandAll = ! expandAll"
                                 x-bind:aria-pressed="expandAll.toString()">
                        <flux:icon.bars-arrow-down variant="micro" x-show="! expandAll" />
                        <flux:icon.bars-arrow-up variant="micro" x-show="expandAll" x-cloak />
                        <span x-text="expandAll ? @js(__('Hide answers')) : @js(__('Show all answers'))">{{ __('Show all answers') }}</span>
                    </flux:button>
                @endif
            </div>

            @forelse ($this->invitations as $invitation)
                @php
                    // One person invited under their own name: a single row, no household header.
                    $solo = $invitation->guests->count() === 1
                        && ! $invitation->guests->first()->is_extra
                        && $invitation->guests->first()->name === $invitation->name;
                @endphp
                <div wire:key="invitation-{{ $invitation->id }}" class="rounded-xl border border-zinc-200 dark:border-zinc-700">
                    @unless ($solo)
                    <div class="flex items-center gap-3 border-b border-zinc-100 px-4 py-3 dark:border-zinc-800">
                        <div class="min-w-0 flex-1">
                            <div class="flex flex-wrap items-center gap-2">
                                <flux:heading class="min-w-0 truncate">{{ $invitation->name }}</flux:heading>
                                <x-chip :color="$invitation->status->color()">{{ $invitation->status->label() }}</x-chip>
                                @if ($invitation->self_registered)
                                    <x-chip color="sky">{{ __('Signed up') }}</x-chip>
                                @endif
                            </div>
                            <x-invitation.meta :invitation="$invitation" class="mt-0.5" />
                        </div>
                        <x-invitation.actions :invitation="$invitation" :can-send="$event->state === EventState::Published" />
                    </div>
                    @endunless

                    <ul class="divide-y divide-zinc-100 dark:divide-zinc-800">
                        @foreach ($invitation->guests as $guest)
                            @php
                                $answerFor = $guest->answers->keyBy('event_question_id');
                                $formatAnswer = function ($question) use ($answerFor) {
                                    $value = $answerFor->get($question->id)?->value;

                                    if (blank($value)) {
                                        return null;
                                    }

                                    return $question->type === \App\Enums\QuestionType::Checkbox
                                        ? ($value === '1' ? __('Yes') : __('No'))
                                        : $value;
                                };
                                $summary = $questions
                                    ->map(fn ($q) => ($a = $formatAnswer($q)) !== null ? $q->label.': '.$a : null)
                                    ->filter();
                                $hasDetails = $questions->isNotEmpty() || $guest->responded_at;
                            @endphp
                            <li wire:key="guest-{{ $guest->id }}" x-data="{ open: false }" class="px-4">
                                <div class="flex items-start gap-3 py-2.5">
                                    <flux:avatar size="xs" :name="$guest->name ?: '+'" :initials="$guest->name ? null : '+'" />

                                    @if ($hasDetails)
                                        <button type="button" class="group min-w-0 flex-1 cursor-pointer text-start"
                                                x-on:click="open = ! open" x-bind:aria-expanded="(open || expandAll).toString()"
                                                aria-controls="guest-details-{{ $guest->id }}">
                                    @else
                                        <div class="min-w-0 flex-1">
                                    @endif
                                        <div class="flex h-6 min-w-0 items-center gap-1.5">
                                            <span class="min-w-0 truncate text-sm font-medium group-hover:underline">{{ $guest->displayName() }}</span>
                                            @if ($guest->is_extra)
                                                <x-chip color="sky">{{ __('extra') }}</x-chip>
                                            @endif
                                            @if ($solo && $invitation->self_registered)
                                                <x-chip color="sky">{{ __('Signed up') }}</x-chip>
                                            @endif
                                            @if ($hasDetails)
                                                <flux:icon.chevron-down variant="micro" class="size-4 shrink-0 text-zinc-400 transition-transform"
                                                                        x-bind:class="(open || expandAll) && 'rotate-180'" />
                                            @endif
                                        </div>
                                        @if ($solo)
                                            <x-invitation.meta :invitation="$invitation" :show-count="false" />
                                        @endif
                                        @if ($summary->isNotEmpty())
                                            <div x-show="! (open || expandAll)" x-collapse>
                                                <div class="truncate text-xs text-zinc-500">{{ $summary->join(' · ') }}</div>
                                            </div>
                                        @endif
                                    @if ($hasDetails)
                                        </button>
                                    @else
                                        </div>
                                    @endif

                                    <flux:dropdown align="end" class="flex h-6 items-center">
                                        <button type="button" class="cursor-pointer" aria-label="{{ __('Change reply for :name', ['name' => $guest->displayName()]) }}">
                                            <x-guest-status :event="$event" :status="$guest->status" chevron />
                                        </button>
                                        <flux:menu>
                                            <flux:menu.heading>{{ __('Record a reply') }}</flux:menu.heading>
                                            @foreach ($statusChoices as $choice)
                                                <flux:menu.item wire:click="setStatus({{ $guest->id }}, '{{ $choice->value }}')"
                                                                :icon="$guest->status === $choice ? 'check' : null">
                                                    {{ $event->labelFor($choice) }}
                                                </flux:menu.item>
                                            @endforeach
                                        </flux:menu>
                                    </flux:dropdown>
                                    @if ($solo)
                                        <div class="-my-1 flex items-center">
                                            <x-invitation.actions :invitation="$invitation" :can-send="$event->state === EventState::Published" />
                                        </div>
                                    @endif
                                </div>

                                @if ($hasDetails)
                                    <div id="guest-details-{{ $guest->id }}" x-show="open || expandAll" x-collapse x-cloak>
                                        <dl class="mb-3 ms-9 grid grid-cols-1 gap-x-6 gap-y-2 rounded-lg bg-zinc-50 p-3 text-sm sm:grid-cols-[minmax(7rem,max-content)_1fr] dark:bg-white/5">
                                            @foreach ($questions as $question)
                                                @php $answer = $formatAnswer($question); @endphp
                                                <dt class="text-zinc-500 dark:text-zinc-400">{{ $question->label }}</dt>
                                                <dd class="whitespace-pre-line break-words {{ $answer === null ? 'italic text-zinc-400 dark:text-zinc-500' : 'text-zinc-900 dark:text-zinc-100' }} max-sm:mb-1">{{ $answer ?? __('No answer') }}</dd>
                                            @endforeach
                                            <dt class="text-zinc-500 dark:text-zinc-400">{{ __('Replied') }}</dt>
                                            <dd class="text-zinc-900 dark:text-zinc-100">
                                                @if ($guest->responded_at)
                                                    <span title="{{ $guest->responded_at->setTimezone($event->timezone)->format('M j, Y g:i A T') }}">{{ $guest->responded_at->diffForHumans() }}</span>
                                                @else
                                                    <span class="italic text-zinc-400 dark:text-zinc-500">{{ __('Not yet') }}</span>
                                                @endif
                                            </dd>
                                        </dl>
                                    </div>
                                @endif
                            </li>
                        @endforeach
                    </ul>

                    @if ($invitation->latestMessage)
                        <div class="flex gap-2 border-t border-zinc-100 px-4 py-3 text-sm italic text-zinc-600 dark:border-zinc-800 dark:text-zinc-300">
                            <flux:icon.chat-bubble-left variant="micro" class="mt-0.5 shrink-0 text-zinc-400" />
                            “{{ $invitation->latestMessage->message }}”
                        </div>
                    @endif
                </div>
            @empty
                <div class="rounded-xl border border-dashed border-zinc-300 px-6 py-12 text-center dark:border-zinc-700">
                    @if ($search !== '' || $filter !== 'all')
                        <flux:text>{{ __('No households match.') }}</flux:text>
                        <flux:button size="sm" variant="ghost" wire:click="clearFilters" class="mt-2">{{ __('Clear filters') }}</flux:button>
                    @else
                        <flux:icon.user-group class="mx-auto size-8 text-zinc-400" />
                        <flux:heading class="mt-2">{{ __('No one is invited yet') }}</flux:heading>
                        <flux:text>
                            {{ $event->isOpen()
                                ? __('Anyone with the shared link can sign up, or invite households and people yourself.')
                                : __('Invite a household or a few people to get started.') }}
                        </flux:text>
                        <flux:modal.trigger name="invite">
                            <flux:button size="sm" variant="primary" icon="user-plus" class="mt-4">{{ __('Invite') }}</flux:button>
                        </flux:modal.trigger>
                    @endif
                </div>
            @endforelse
        </section>

        {{-- Activity --}}
        <aside class="min-w-0 space-y-4">
            <flux:heading size="lg">{{ __('Activity') }}</flux:heading>
            @forelse ($this->activities as $activity)
                <div wire:key="activity-{{ $activity->id }}" class="flex gap-3 text-sm">
                    <div class="mt-1.5 size-2 shrink-0 rounded-full {{ match ($activity->to_status) { \App\Enums\GuestStatus::Attending => 'bg-lime-500', \App\Enums\GuestStatus::Maybe => 'bg-amber-400', \App\Enums\GuestStatus::Declined => 'bg-rose-400', default => 'bg-zinc-300' } }}"></div>
                    <div class="min-w-0">
                        @if ($activity->to_status)
                            <span class="font-medium">{{ $activity->guest?->displayName() ?? $activity->invitation->name }}</span>
                            <span class="text-zinc-500">→</span> {{ $event->labelFor($activity->to_status) }}
                        @elseif ($activity->message)
                            <span class="font-medium">{{ $activity->invitation->name }}</span>:
                            <span class="italic">{{ $activity->message }}</span>
                        @endif
                        <div class="text-xs text-zinc-500">
                            {{ $activity->created_at?->diffForHumans() }}@if ($activity->actor === \App\Enums\RsvpActor::Host) · {{ __('by you') }}@endif
                        </div>
                    </div>
                </div>
            @empty
                <flux:text size="sm">{{ __('Replies will show up here.') }}</flux:text>
            @endforelse
        </aside>
    </div>

    {{-- Invite modal --}}
    <flux:modal name="invite" class="w-full max-w-lg" wire:close="resetInviteForm">
        <form wire:submit="invite" class="space-y-6">
            <div>
                <flux:heading size="lg">{{ __('Invite') }}</flux:heading>
                <flux:text>{{ __('Each invitation gets its own private link, and every person on it replies individually.') }}</flux:text>
            </div>

            <flux:radio.group wire:model.live="inviteMode" variant="segmented">
                <flux:radio value="household" :label="__('A household')" />
                <flux:radio value="people" :label="__('People')" />
            </flux:radio.group>

            @if ($inviteMode === 'household')
                @if ($this->availableHouseholds->isEmpty())
                    <flux:callout icon="information-circle">
                        <flux:callout.text>
                            {{ Auth::user()->households()->exists() ? __('All your households are invited.') : __('You haven\'t added any households yet. Group people who reply together in Contacts, or invite people one by one.') }}
                            <flux:callout.link :href="route('contacts.index')" wire:navigate>{{ __('Manage contacts') }}</flux:callout.link>
                        </flux:callout.text>
                    </flux:callout>
                @else
                    <flux:select wire:model.live="inviteHouseholdId" :label="__('Household')">
                            <flux:select.option value="">{{ __('Choose a household…') }}</flux:select.option>
                        @foreach ($this->availableHouseholds as $household)
                            <flux:select.option :value="$household->id">{{ $household->name }} ({{ $household->contacts_count }})</flux:select.option>
                        @endforeach
                    </flux:select>
                @endif
            @else
                <div class="space-y-2">
                    <flux:input wire:model.live.debounce.300ms="inviteContactSearch" icon="magnifying-glass" size="sm" :placeholder="__('Search contacts')" />
                    <flux:checkbox.group wire:model="inviteContactIds" class="max-h-48 space-y-1 overflow-y-auto rounded-lg border border-zinc-200 p-2 dark:border-zinc-700">
                        @forelse ($this->availableContacts as $contact)
                            <flux:checkbox :value="$contact->id" :label="$contact->name" wire:key="pick-{{ $contact->id }}" />
                        @empty
                            <flux:text size="sm" class="p-1">
                                {{ $inviteContactSearch !== '' ? __('No one matches. Add them as new people below.') : (Auth::user()->contacts()->exists() ? __('Everyone in your contacts is invited. Add new people below.') : __('No contacts yet. Add new people below.')) }}
                            </flux:text>
                        @endforelse
                    </flux:checkbox.group>
                    <flux:error name="inviteContactIds" />
                </div>
                <flux:textarea wire:model="inviteNewNames" rows="2" :label="__('New people')" :description="__('One name per line. They\'ll be added to your contacts.')" />
            @endif

            @if ($inviteMode === 'household')
                <flux:input wire:model="inviteName" :label="__('Invitation name')" :placeholder="__('Household name')" :badge="__('Optional')" />
            @else
                <flux:text size="sm">{{ __('Each person gets their own invitation. To invite people together, add them to a household in Contacts.') }}</flux:text>
            @endif
            <x-extra-guests-input model="inviteExtraGuests" unlimited-model="inviteUnlimited" :unlimited="$inviteUnlimited" />

            <div class="flex justify-end gap-2">
                <flux:modal.close><flux:button variant="ghost">{{ __('Cancel') }}</flux:button></flux:modal.close>
                <flux:button type="submit" variant="primary">{{ __('Invite') }}</flux:button>
            </div>
        </form>
    </flux:modal>

    {{-- Duplicate --}}
    <flux:modal name="duplicate" class="w-full max-w-md" wire:close="resetDuplicateForm">
        <form wire:submit="duplicate" class="space-y-6">
            <div>
                <flux:heading size="lg">{{ __('Duplicate event') }}</flux:heading>
                <flux:text>{{ __('Makes a draft with the same details, cover, reply options and questions. You can change the date before publishing.') }}</flux:text>
            </div>
            <flux:checkbox wire:model="duplicateWithGuests" :label="__('Invite the same people')"
                           :description="__('Each invitation gets a new private link. Replies, extra guests and self sign-ups aren\'t copied, and nothing is sent.')" />
            <div class="flex justify-end gap-2">
                <flux:modal.close><flux:button variant="ghost">{{ __('Cancel') }}</flux:button></flux:modal.close>
                <flux:button type="submit" variant="primary" icon="document-duplicate">{{ __('Duplicate') }}</flux:button>
            </div>
        </form>
    </flux:modal>

    {{-- Send invitations / reminders --}}
    <flux:modal name="send" class="w-full max-w-md">
        @php
            $describe = fn (array $p) => collect([
                $p['emails'] ? trans_choice(':count email|:count emails', $p['emails']) : null,
                $p['texts'] ? trans_choice(':count text|:count texts', $p['texts']) : null,
            ])->filter()->join(' and ');
        @endphp
        <div class="space-y-6">
            <div>
                <flux:heading size="lg">{{ __('Send invitations') }}</flux:heading>
                <flux:text>{{ __('Each household gets its private link by email and, where you have a phone number, by text.') }}</flux:text>
            </div>

            @php $invite = $this->sendPreview['invite']; @endphp
            <div class="space-y-3 rounded-lg border border-zinc-200 p-4 dark:border-zinc-700">
                @if ($invite['invitations'] > 0)
                    <flux:text>
                        {{ trans_choice(':count household hasn\'t been sent an invitation yet.|:count households haven\'t been sent an invitation yet.', $invite['invitations']) }}
                        {{ __('This sends :what.', ['what' => $describe($invite)]) }}
                    </flux:text>
                    <flux:button variant="primary" icon="paper-airplane" wire:click="sendAll('invitation')">{{ __('Send invitations') }}</flux:button>
                @else
                    <flux:text>{{ __('Everyone you can reach has been sent an invitation.') }}</flux:text>
                @endif
                @if ($invite['unreachable'] > 0)
                    <flux:text size="sm" class="text-amber-600 dark:text-amber-400">
                        {{ trans_choice(':count unsent household has no email or phone number. Copy its private link and send it yourself.|:count unsent households have no email or phone number. Copy their private links and send them yourself.', $invite['unreachable']) }}
                    </flux:text>
                @endif
            </div>

            @php $remind = $this->sendPreview['remind']; @endphp
            @if ($remind['invitations'] > 0)
                <div class="space-y-3 rounded-lg border border-zinc-200 p-4 dark:border-zinc-700">
                    <flux:text>
                        {{ trans_choice(':count household hasn\'t replied.|:count households haven\'t replied.', $remind['invitations']) }}
                        {{ __('A reminder goes only to the people who haven\'t answered: :what.', ['what' => $describe($remind)]) }}
                    </flux:text>
                    <flux:button icon="bell" wire:click="sendAll('reminder')">{{ __('Send reminders') }}</flux:button>
                </div>
            @endif

            @unless (\App\Notifications\Channels\TwilioChannel::enabled())
                <flux:text size="sm">{{ __('Text messages are off: add Twilio settings to turn them on. Until then, invitations go by email only.') }}</flux:text>
            @endunless
        </div>
    </flux:modal>

    {{-- Edit invitation modal --}}
    <flux:modal name="edit-invitation" class="w-full max-w-lg" wire:close="resetEditInvitationForm">
        @if ($this->editing)
            <div class="space-y-6">
                <flux:heading size="lg">{{ __('Edit invitation') }}</flux:heading>

                <form wire:submit="saveInvitation" class="space-y-4">
                    <flux:input wire:model="editName" :label="__('Name')" />
                    <x-extra-guests-input model="editExtraGuests" unlimited-model="editUnlimited" :unlimited="$editUnlimited" />
                    <div class="flex justify-end">
                        <flux:button type="submit" variant="primary" size="sm">{{ __('Save') }}</flux:button>
                    </div>
                </form>

                <flux:separator />

                <div class="space-y-2">
                    <flux:heading>{{ __('Guests') }}</flux:heading>
                    @foreach ($this->editing->guests as $guest)
                        <div class="flex items-center gap-3" wire:key="edit-guest-{{ $guest->id }}">
                            <span class="flex-1 text-sm">{{ $guest->displayName() }}</span>
                            <x-guest-status :event="$event" :status="$guest->status" />
                            <flux:button size="xs" variant="ghost" icon="x-mark" wire:click="removeGuest({{ $guest->id }})"
                                         wire:confirm="{{ __('Remove :name from this invitation?', ['name' => $guest->displayName()]) }}" :aria-label="__('Remove')" />
                        </div>
                    @endforeach
                    <form wire:submit="addGuestToInvitation" class="flex gap-2 pt-2">
                        <flux:input wire:model="editNewGuest" size="sm" :placeholder="__('Add a person by name')" class="flex-1" />
                        <flux:button type="submit" size="sm" icon="plus">{{ __('Add') }}</flux:button>
                    </form>
                    <flux:error name="editNewGuest" />
                </div>
            </div>
        @endif
    </flux:modal>
</div>
