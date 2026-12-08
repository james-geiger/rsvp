<?php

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

    public function find(FindInvitationsByName $finder): void
    {
        $this->validate(['name' => ['required', 'string', 'min:3', 'max:255']], [
            'name.min' => __('Enter your full name as the host would have written it.'),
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

        $this->addError('name', $matches->isEmpty()
            ? __('We couldn\'t find that name on the guest list. Try your full name as :host would have written it.', ['host' => $this->event->host->name])
            : __('More than one invitation matches that name. Please ask :host for your personal link.', ['host' => $this->event->host->name]));
    }
}; ?>

<div>
    <x-rsvp.event-header :event="$event" :calendar-details-url="$event->publicUrl()" />

    <main class="mx-auto mt-8 max-w-xl space-y-6 px-5">
        @if ($event->state === \App\Enums\EventState::Cancelled)
            {{-- The header already says it's cancelled; nothing to reply to. --}}
        @elseif (! $event->isAcceptingResponses())
            <p class="text-center text-sm text-zinc-500">{{ __('Replies are closed. Contact :host if your plans change.', ['host' => $event->host->name]) }}</p>
        @else
            <form wire:submit="find" class="space-y-4 rounded-2xl bg-white p-5 shadow-sm ring-1 ring-zinc-200 dark:bg-zinc-900 dark:ring-zinc-800">
                <div>
                    <h2 class="text-lg font-semibold">{{ __('Find your invitation') }}</h2>
                    <p class="text-sm text-zinc-500 dark:text-zinc-400">{{ __('Enter your full name to reply for yourself and your household.') }}</p>
                </div>
                <flux:input wire:model="name" :placeholder="__('Your full name')" :aria-label="__('Your full name')" autocomplete="name" autofocus />
                <flux:error name="name" />
                <flux:button type="submit" variant="primary" class="w-full">{{ __('Continue') }}</flux:button>
            </form>
        @endif
    </main>
</div>
