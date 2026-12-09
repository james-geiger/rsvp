<?php

use App\Actions\Rsvp\RecordRsvp;
use App\Enums\GuestStatus;
use App\Enums\InvitationStatus;
use App\Enums\QuestionType;
use App\Enums\RsvpActor;
use App\Models\Guest;
use App\Models\Invitation;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;

new class extends Component {
    #[Locked]
    public Invitation $invitation;

    /** @var array<int, array{status: string, answers: array<int, mixed>, name: string, remove: bool}> */
    public array $guests = [];

    /** @var array<int, array{name: string, status: string, answers: array<int, mixed>}> */
    public array $extra_guests = [];

    public string $message = '';

    public bool $editing = true;

    public bool $saved = false;

    public function mount(Invitation $invitation): void
    {
        $event = $invitation->event;
        abort_unless($event->isVisibleTo(Auth::user()), 404);

        $this->invitation = $invitation;

        if ($invitation->opened_at === null && Auth::id() !== $event->user_id) {
            $invitation->forceFill(['opened_at' => now()])->save();
        }

        $this->loadReplies();
        $this->editing = $this->invitation->status === InvitationStatus::NotResponded && $event->isAcceptingResponses();
    }

    public function render()
    {
        $event = $this->invitation->event;

        return $this->view()
            ->title(__(':name — you\'re invited', ['name' => $event->title]))
            ->layout('layouts::rsvp', ['event' => $event]);
    }

    private function loadReplies(): void
    {
        $this->invitation->unsetRelation('guests')->load(['guests.answers', 'event.questions', 'event.host']);

        $this->guests = $this->invitation->guests->mapWithKeys(fn (Guest $guest) => [$guest->id => [
            'status' => $guest->status === GuestStatus::Pending ? '' : $guest->status->value,
            'answers' => $this->answerDefaults($guest),
            'name' => (string) $guest->name,
            'remove' => false,
        ]])->all();

        $this->extra_guests = [];
        $this->message = '';
    }

    /**
     * Every question gets a key, so selects show "Choose…" rather than the browser's first option.
     *
     * @return array<int, string|bool>
     */
    private function answerDefaults(?Guest $guest = null): array
    {
        return $this->questions->mapWithKeys(function ($question) use ($guest) {
            $value = $guest?->answers->firstWhere('event_question_id', $question->id)?->value;

            return [$question->id => $question->type === QuestionType::Checkbox ? $value === '1' : (string) $value];
        })->all();
    }

    /**
     * @return Collection<int, \App\Models\EventQuestion>
     */
    #[Computed]
    public function questions(): Collection
    {
        return $this->invitation->event->questions;
    }

    #[Computed]
    public function extraSlotsLeft(): int
    {
        $kept = $this->invitation->guests->where('is_extra', true)
            ->reject(fn (Guest $g) => $this->guests[$g->id]['remove'] ?? false)
            ->count();

        return max(0, $this->invitation->extraGuestCap() - $kept - count($this->extra_guests));
    }

    /**
     * Attending guests across the whole event, for events that share the guest list.
     *
     * @return array{names: list<string>, extras: int}
     */
    #[Computed]
    public function whoIsGoing(): array
    {
        $going = $this->invitation->event->guests()->where('status', GuestStatus::Attending)->get(['guests.name', 'guests.is_extra']);

        return [
            'names' => $going->where('is_extra', false)->pluck('name')->filter()->sort()->values()->all(),
            'extras' => $going->where('is_extra', true)->count(),
        ];
    }

    public function addExtraGuest(): void
    {
        if ($this->extraSlotsLeft > 0) {
            $this->extra_guests[] = ['name' => '', 'status' => GuestStatus::Attending->value, 'answers' => $this->answerDefaults()];
            unset($this->extraSlotsLeft);
        }
    }

    public function removeExtraGuest(int $index): void
    {
        unset($this->extra_guests[$index]);
        $this->extra_guests = array_values($this->extra_guests);
        unset($this->extraSlotsLeft);
    }

    public function toggleRemove(int $guestId): void
    {
        if (isset($this->guests[$guestId]) && $this->invitation->guests->firstWhere('id', $guestId)?->is_extra) {
            $this->guests[$guestId]['remove'] = ! $this->guests[$guestId]['remove'];
            unset($this->extraSlotsLeft);
        }
    }

    public function edit(): void
    {
        if ($this->invitation->event->isAcceptingResponses()) {
            $this->editing = true;
            $this->saved = false;
        }
    }

    public function save(RecordRsvp $rsvp): void
    {
        $this->resetValidation();
        $input = ['guests' => [], 'extra_guests' => [], 'message' => $this->message];
        $answered = 0;

        foreach ($this->invitation->guests as $guest) {
            $row = $this->guests[$guest->id] ?? null;

            if ($row === null) {
                continue;
            }

            if ($guest->is_extra && $row['remove']) {
                $input['guests'][$guest->id] = ['remove' => true];

                continue;
            }

            if ($row['status'] === '') {
                continue; // Left blank: this person stays "no response".
            }

            $answered++;
            $input['guests'][$guest->id] = array_filter([
                'status' => $row['status'],
                'answers' => $row['status'] === GuestStatus::Attending->value ? $row['answers'] : [],
                'name' => $guest->is_extra ? $row['name'] : null,
            ], fn ($v) => $v !== null);
        }

        foreach ($this->extra_guests as $i => $row) {
            $answered++;
            $input['extra_guests'][$i] = [
                'name' => $row['name'],
                'status' => $row['status'],
                'answers' => $row['status'] === GuestStatus::Attending->value ? $row['answers'] : [],
            ];
        }

        if ($answered === 0) {
            $this->addError('form', __('Choose a reply for at least one person.'));

            return;
        }

        $rsvp->handle($this->invitation, $input, RsvpActor::Guest);

        $this->loadReplies();
        unset($this->extraSlotsLeft, $this->whoIsGoing);
        $this->editing = false;
        $this->saved = true;
    }
}; ?>

@php
    $event = $invitation->event;
    $options = $event->offeredStatuses();
    $accepting = $event->isAcceptingResponses();
    $selected = [
        'attending' => 'bg-lime-600 text-white ring-lime-600 dark:bg-lime-500 dark:text-lime-950 dark:ring-lime-500',
        'maybe' => 'bg-amber-500 text-white ring-amber-500 dark:bg-amber-400 dark:text-amber-950 dark:ring-amber-400',
        'declined' => 'bg-rose-600 text-white ring-rose-600 dark:bg-rose-500 dark:text-white dark:ring-rose-500',
    ];
@endphp

<div>
    <x-rsvp.event-header :event="$event" :invitation="$invitation" />

    <main class="mx-auto mt-8 max-w-xl space-y-6 px-5">
        <div class="space-y-1">
            <h2 class="text-xl font-semibold">{{ __('Hi, :name', ['name' => $invitation->name]) }}</h2>
            @if ($event->rsvp_deadline)
                <p class="text-sm text-zinc-500 dark:text-zinc-400">
                    {{ $event->rsvp_deadline->isFuture()
                        ? __('Please reply by :date.', ['date' => $event->rsvp_deadline->setTimezone($event->timezone)->format('l, F j')])
                        : __('Replies closed on :date.', ['date' => $event->rsvp_deadline->setTimezone($event->timezone)->format('F j')]) }}
                </p>
            @endif
        </div>

        @if ($saved)
            <flux:callout icon="check-circle" variant="success" :heading="__('Thanks — your reply is saved.')">
                <flux:callout.text>
                    {{ $invitation->self_registered
                        ? __(':host will see it right away. Bookmark this page to change your reply later, or enter your name on the event link again.', ['host' => $event->host->name])
                        : __(':host will see it right away. You can come back to this page to change it.', ['host' => $event->host->name]) }}
                </flux:callout.text>
            </flux:callout>
        @endif

        @if ($editing && $accepting)
            <form wire:submit="save" class="space-y-4">
                @foreach ($invitation->guests as $guest)
                    @php $row = $guests[$guest->id]; @endphp
                    <fieldset wire:key="guest-{{ $guest->id }}"
                              class="space-y-4 rounded-2xl bg-white p-4 shadow-sm ring-1 ring-zinc-200 dark:bg-zinc-900 dark:ring-zinc-800 {{ $row['remove'] ? 'opacity-50' : '' }}">
                        <div class="flex items-center gap-3">
                            <flux:avatar size="sm" :name="$guest->name ?: '+'" :initials="$guest->name ? null : '+'" />
                            @if ($guest->is_extra)
                                <flux:input wire:model="guests.{{ $guest->id }}.name" size="sm" :placeholder="__('Guest\'s full name')"
                                            :aria-label="__('Guest\'s name')" class="flex-1" :disabled="$row['remove']" required />
                                <flux:button size="sm" variant="ghost" wire:click="toggleRemove({{ $guest->id }})">
                                    {{ $row['remove'] ? __('Undo') : __('Remove') }}
                                </flux:button>
                            @else
                                <legend class="text-lg font-semibold">{{ $guest->name }}</legend>
                            @endif
                        </div>
                        @if ($guest->is_extra)
                            <flux:error name="guests.{{ $guest->id }}.name" />
                        @endif

                        @unless ($row['remove'])
                            <x-rsvp.reply-picker :event="$event" :options="$options" :selected-classes="$selected"
                                                 :model="'guests.'.$guest->id.'.status'" :value="$row['status']" :name="'reply-'.$guest->id" />
                            <flux:error name="guests.{{ $guest->id }}.status" />

                            @if ($row['status'] === 'attending' && $this->questions->isNotEmpty())
                                <x-rsvp.questions :questions="$this->questions" :prefix="'guests.'.$guest->id.'.answers'" />
                            @endif
                        @endunless
                    </fieldset>
                @endforeach

                @foreach ($extra_guests as $i => $extra)
                    <fieldset wire:key="new-extra-{{ $i }}" class="space-y-4 rounded-2xl bg-white p-4 shadow-sm ring-1 ring-zinc-200 dark:bg-zinc-900 dark:ring-zinc-800">
                        <div class="flex items-center gap-3">
                            <flux:avatar size="sm" initials="+" />
                            <flux:input wire:model="extra_guests.{{ $i }}.name" size="sm" :placeholder="__('Guest\'s full name')"
                                        :aria-label="__('Guest\'s name')" class="flex-1" required />
                            <flux:button size="sm" variant="ghost" icon="x-mark" wire:click="removeExtraGuest({{ $i }})" :aria-label="__('Remove guest')" />
                        </div>
                        <flux:error name="extra_guests.{{ $i }}.name" />
                        <x-rsvp.reply-picker :event="$event" :options="$options" :selected-classes="$selected"
                                             :model="'extra_guests.'.$i.'.status'" :value="$extra['status']" :name="'reply-new-'.$i" />
                        <flux:error name="extra_guests.{{ $i }}.status" />
                        @if ($extra['status'] === 'attending' && $this->questions->isNotEmpty())
                            <x-rsvp.questions :questions="$this->questions" :prefix="'extra_guests.'.$i.'.answers'" />
                        @endif
                    </fieldset>
                @endforeach

                @if ($this->extraSlotsLeft > 0)
                    <button type="button" wire:click="addExtraGuest"
                            class="flex w-full items-center justify-center gap-2 rounded-2xl border-2 border-dashed border-zinc-300 p-4 text-sm font-medium text-zinc-600 hover:border-zinc-400 hover:text-zinc-900 dark:border-zinc-700 dark:text-zinc-400 dark:hover:text-white">
                        <flux:icon.plus variant="micro" />
                        {{ $invitation->allowsUnlimitedExtraGuests()
                            ? __('Bring a guest')
                            : trans_choice('Bring a guest (:count spot left)|Bring a guest (:count spots left)', $this->extraSlotsLeft) }}
                    </button>
                @endif
                <flux:error name="extra_guests" />

                <flux:textarea wire:model="message" rows="3" :label="__('Note to :host', ['host' => $event->host->name])" :badge="__('Optional')" />

                <flux:error name="form" />
                <flux:error name="event" />

                <flux:button type="submit" variant="primary" class="w-full">{{ __('Send reply') }}</flux:button>
            </form>
        @else
            <div class="divide-y divide-zinc-200 rounded-2xl bg-white shadow-sm ring-1 ring-zinc-200 dark:divide-zinc-800 dark:bg-zinc-900 dark:ring-zinc-800">
                @foreach ($invitation->guests as $guest)
                    <div wire:key="summary-{{ $guest->id }}" class="flex items-start gap-3 p-4">
                        <flux:avatar size="sm" :name="$guest->name ?: '+'" :initials="$guest->name ? null : '+'" />
                        <div class="min-w-0 flex-1">
                            <div class="flex h-8 items-center justify-between gap-3">
                                <span class="truncate font-medium">{{ $guest->displayName() }}</span>
                                <x-guest-status :event="$event" :status="$guest->status" />
                            </div>
                            @php
                                $answers = $this->questions
                                    ->map(function ($q) use ($guest) {
                                        $value = $guest->answers->firstWhere('event_question_id', $q->id)?->value;
                                        if (blank($value)) return null;
                                        return [$q->label, $q->type === \App\Enums\QuestionType::Checkbox ? ($value === '1' ? __('Yes') : __('No')) : $value];
                                    })->filter();
                            @endphp
                            @if ($answers->isNotEmpty())
                                <dl class="mt-1 grid grid-cols-[max-content_1fr] gap-x-4 gap-y-1 text-sm">
                                    @foreach ($answers as [$label, $value])
                                        <dt class="text-zinc-500 dark:text-zinc-400">{{ $label }}</dt>
                                        <dd class="break-words">{{ $value }}</dd>
                                    @endforeach
                                </dl>
                            @endif
                        </div>
                    </div>
                @endforeach
            </div>

            @if ($accepting)
                <flux:button wire:click="edit" icon="pencil" class="w-full">{{ __('Change reply') }}</flux:button>
            @elseif ($event->state === \App\Enums\EventState::Published)
                <p class="text-center text-sm text-zinc-500">{{ __('Replies are closed. Contact :host if your plans change.', ['host' => $event->host->name]) }}</p>
            @endif
        @endif

        @if ($event->show_guest_list && $event->state->isVisibleToGuests())
            @php $going = $this->whoIsGoing; @endphp
            <section class="space-y-3 pt-4">
                <h2 class="text-lg font-semibold">{{ __('Who\'s going') }}</h2>
                @if ($going['names'] === [] && $going['extras'] === 0)
                    <p class="text-sm text-zinc-500">{{ __('No one yet — be the first!') }}</p>
                @else
                    <div class="flex flex-wrap gap-2">
                        @foreach ($going['names'] as $name)
                            <span class="inline-flex items-center gap-2 rounded-full bg-white py-1 pe-3 ps-1 text-sm shadow-sm ring-1 ring-zinc-200 dark:bg-zinc-900 dark:ring-zinc-800">
                                <flux:avatar size="xs" circle :name="$name" />{{ $name }}
                            </span>
                        @endforeach
                        @if ($going['extras'] > 0)
                            <span class="inline-flex items-center rounded-full px-3 py-1 text-sm text-zinc-500">
                                {{ trans_choice('+ :count guest|+ :count guests', $going['extras']) }}
                            </span>
                        @endif
                    </div>
                @endif
            </section>
        @endif
    </main>
</div>
