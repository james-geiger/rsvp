<?php

use App\Enums\EventState;
use App\Models\Event;
use App\Models\Guest;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

new #[Title('Events')] class extends Component {
    #[Url]
    public string $show = 'upcoming';

    /**
     * @return Collection<int, Event>
     */
    #[Computed]
    public function events(): Collection
    {
        $query = Auth::user()->events()->withCount('invitations');

        return match ($this->show) {
            'past' => $query->where('starts_at', '<', now())->where('state', '!=', EventState::Draft)->latest('starts_at')->get(),
            'drafts' => $query->where('state', EventState::Draft)->oldest('starts_at')->get(),
            default => $query->where('starts_at', '>=', now()->startOfDay())->where('state', '!=', EventState::Draft)->oldest('starts_at')->get(),
        };
    }

    /**
     * Guest counts per event and status, from one grouped query.
     *
     * @return array<int, array<string, int>>
     */
    #[Computed]
    public function counts(): array
    {
        $counts = [];

        Guest::query()
            ->join('invitations', 'invitations.id', '=', 'guests.invitation_id')
            ->whereIn('invitations.event_id', $this->events->modelKeys())
            ->toBase()
            ->selectRaw('invitations.event_id as event_id, guests.status as status, count(*) as aggregate')
            ->groupBy('invitations.event_id', 'guests.status')
            ->get()
            ->each(function (object $row) use (&$counts): void {
                $counts[(int) $row->event_id][(string) $row->status] = (int) $row->aggregate;
            });

        return $counts;
    }
}; ?>

<div class="mx-auto w-full max-w-6xl space-y-6">
    <div class="flex flex-wrap items-center justify-between gap-4">
        <flux:heading size="xl" level="1">{{ __('Events') }}</flux:heading>

        <div class="flex items-center gap-3">
            <flux:radio.group wire:model.live="show" variant="segmented" size="sm">
                <flux:radio value="upcoming" :label="__('Upcoming')" />
                <flux:radio value="past" :label="__('Past')" />
                <flux:radio value="drafts" :label="__('Drafts')" />
            </flux:radio.group>

            <flux:button variant="primary" icon="plus" :href="route('events.create')" wire:navigate>
                {{ __('New event') }}
            </flux:button>
        </div>
    </div>

    @if ($this->events->isEmpty())
        <div class="flex flex-col items-center gap-3 rounded-xl border border-dashed border-zinc-300 px-6 py-16 text-center dark:border-zinc-700">
            <flux:icon.calendar-days class="size-10 text-zinc-400" />
            <flux:heading size="lg">
                {{ match ($show) { 'past' => __('No past events'), 'drafts' => __('No drafts'), default => __('Nothing planned yet') } }}
            </flux:heading>
            <flux:text>{{ __('Create an event, invite your households, and watch the replies come in.') }}</flux:text>
            <flux:button variant="primary" icon="plus" :href="route('events.create')" wire:navigate class="mt-2">
                {{ __('New event') }}
            </flux:button>
        </div>
    @else
        <div class="grid gap-6 sm:grid-cols-2 lg:grid-cols-3">
            @foreach ($this->events as $event)
                @php
                    $c = $this->counts[$event->id] ?? [];
                    $total = array_sum($c);
                    $start = $event->localStartsAt();
                @endphp

                <a href="{{ route('events.show', $event) }}" wire:navigate wire:key="event-{{ $event->id }}"
                   class="group overflow-hidden rounded-xl border border-zinc-200 bg-white transition hover:shadow-lg dark:border-zinc-700 dark:bg-zinc-900">
                    <x-event-cover :event="$event" class="aspect-[16/9]">
                        <div class="absolute start-3 top-3 rounded-lg bg-white/90 px-2.5 py-1 text-center shadow-sm backdrop-blur dark:bg-zinc-900/80">
                            <div class="text-[10px] font-semibold uppercase tracking-wider text-rose-600">{{ $start->format('M') }}</div>
                            <div class="text-lg font-bold leading-none text-zinc-900 dark:text-white">{{ $start->format('j') }}</div>
                        </div>
                        @if ($event->state !== EventState::Published)
                            <x-chip class="absolute end-3 top-3 bg-white/90 backdrop-blur dark:bg-zinc-900/80" :color="$event->state === EventState::Cancelled ? 'red' : 'zinc'">
                                {{ ucfirst($event->state->value) }}
                            </x-chip>
                        @endif
                    </x-event-cover>

                    <div class="space-y-3 p-4">
                        <div>
                            <flux:heading size="lg" class="truncate group-hover:underline">{{ $event->title }}</flux:heading>
                            <flux:text class="truncate">
                                {{ $start->format('D, M j · g:i A') }}@if ($event->location_name) · {{ $event->location_name }}@endif
                            </flux:text>
                        </div>

                        @if ($total > 0)
                            <div class="flex h-2 overflow-hidden rounded-full bg-zinc-100 dark:bg-zinc-800">
                                @foreach ([['attending', 'bg-lime-500'], ['maybe', 'bg-amber-400'], ['declined', 'bg-rose-400']] as [$status, $color])
                                    @if (($c[$status] ?? 0) > 0)
                                        <div class="{{ $color }}" style="width: {{ 100 * $c[$status] / $total }}%"></div>
                                    @endif
                                @endforeach
                            </div>
                            <flux:text size="sm">
                                {{ trans_choice(':count going|:count going', $c['attending'] ?? 0) }}
                                · {{ $c['pending'] ?? 0 }} {{ __('awaiting reply') }}
                                · {{ trans_choice(':count household|:count households', $event->invitations_count) }}
                            </flux:text>
                        @else
                            <flux:text size="sm">{{ __('No one invited yet') }}</flux:text>
                        @endif
                    </div>
                </a>
            @endforeach
        </div>
    @endif
</div>
