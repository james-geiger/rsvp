<?php

use App\Actions\Rsvp\CreateInvitation;
use App\Actions\Rsvp\FindInvitationsByName;
use App\Models\Event;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Attributes\Locked;
use Livewire\Component;

new class extends Component {
    public const ATTEMPTS_PER_MINUTE = 10;

    #[Locked]
    public Event $event;

    public string $name = '';

    public function mount(Event $event): void
    {
        abort_unless($event->isVisibleTo(Auth::user()), 404);
        $this->event = $event->load('host');
    }

    public function render()
    {
        return $this->view()
            ->title(__(':name — you\'re invited', ['name' => $this->event->title]))
            ->layout('layouts::rsvp', ['event' => $this->event]);
    }

    /**
     * Invite-only: find the guest's invitation by name. Open: the same, and anyone not on the
     * list gets an invitation of their own so they can reply.
     */
    public function find(FindInvitationsByName $finder, CreateInvitation $create): void
    {
        $this->validate(['name' => ['required', 'string', 'min:3', 'max:255']], [
            'name.required' => __('Enter your name to continue.'),
            'name.min' => $this->event->isOpen()
                ? __('Enter your first and last name.')
                : __('Enter your full name as the host would have written it.'),
        ]);

        $key = 'rsvp-lookup:'.$this->event->id.':'.request()->ip();

        if (RateLimiter::tooManyAttempts($key, self::ATTEMPTS_PER_MINUTE)) {
            $this->addError('name', __('Too many tries. Please wait :s seconds and try again.', ['s' => RateLimiter::availableIn($key)]));

            return;
        }

        RateLimiter::hit($key, 60);

        $matches = $finder->handle($this->event, $this->name);

        if ($matches->count() === 1) {
            $this->redirect($matches->first()->url(), navigate: true);

            return;
        }

        if ($matches->isEmpty() && $this->event->isOpen() && $this->event->isAcceptingResponses()) {
            $invitation = $create->handle($this->event, trim($this->name), [$this->name], selfRegistered: true);
            $this->redirect($invitation->url(), navigate: true);

            return;
        }

        $host = ['host' => $this->event->host->name];

        $this->addError('name', match (true) {
            $matches->isEmpty() => __('We couldn\'t find that name on the guest list. Try your full name as :host would have written it.', $host),
            $this->event->isOpen() => __('More than one guest goes by that name. Please ask :host for your personal link so your reply goes to the right place.', $host),
            default => __('More than one invitation matches that name. Please ask :host for your personal link.', $host),
        });
    }
}; ?>

<div>
    <x-rsvp.event-header :event="$event" />

    <main class="mx-auto mt-8 max-w-xl space-y-6 px-5">
        @if ($event->state === \App\Enums\EventState::Cancelled)
            {{-- The header already says it's cancelled; nothing to reply to. --}}
        @elseif (! $event->isAcceptingResponses())
            <p class="text-center text-sm text-zinc-500">{{ __('Replies are closed. Contact :host if your plans change.', ['host' => $event->host->name]) }}</p>
        @else
            <form wire:submit="find" class="space-y-4 rounded-2xl bg-white p-5 shadow-sm ring-1 ring-zinc-200 dark:bg-zinc-900 dark:ring-zinc-800">
                <div>
                    @if ($event->isOpen())
                        <h2 class="text-lg font-semibold">{{ __('RSVP') }}</h2>
                        <p class="text-sm text-zinc-500 dark:text-zinc-400">{{ __('Everyone\'s welcome — no invitation needed. Enter your name to reply.') }}</p>
                    @else
                        <h2 class="text-lg font-semibold">{{ __('Find your invitation') }}</h2>
                        <p class="text-sm text-zinc-500 dark:text-zinc-400">
                            {{ $event->showsDetailsPublicly()
                                ? __('Enter your full name to reply for yourself and your household.')
                                : __('Enter your full name to see the details and reply.') }}
                        </p>
                    @endif
                </div>
                <flux:input wire:model="name" :placeholder="__('Your full name')" :aria-label="__('Your full name')" autocomplete="name" autofocus />
                <flux:error name="name" />
                <flux:button type="submit" variant="primary" class="w-full">{{ __('Continue') }}</flux:button>
            </form>
        @endif
    </main>
</div>
