@props(['event', 'invitation' => null])

@php
    // Invitees always see the details; the shared link shows them only when the host allows it.
    $showDetails = $invitation !== null || $event->showsDetailsPublicly();
    $detailsUrl = $invitation?->url() ?? $event->publicUrl();
    $icsUrl = $invitation ? route('rsvp.invitation.calendar', $invitation) : $event->calendarUrl();
    $start = $event->localStartsAt();
    $end = $event->localEndsAt();
    $isHost = auth()->id() === $event->user_id;
@endphp

<header class="relative">
    <x-event-cover :event="$event" :show-title="false" class="aspect-[4/3] w-full sm:aspect-[21/9]" />
    <div class="pointer-events-none absolute inset-x-0 bottom-0 h-1/2 bg-linear-to-t from-zinc-50 dark:from-zinc-950"></div>
</header>

<div class="relative mx-auto -mt-16 max-w-xl space-y-6 px-5 sm:-mt-24">
    @if ($isHost)
        <flux:callout icon="eye" variant="secondary">
            <flux:callout.text>
                {{ __('You\'re previewing what guests see.') }}
                <flux:callout.link :href="route('events.show', $event)">{{ __('Back to your guest list') }}</flux:callout.link>
            </flux:callout.text>
        </flux:callout>
    @endif

    @if ($event->state === \App\Enums\EventState::Cancelled)
        <flux:callout icon="x-circle" variant="danger" :heading="__('This event has been cancelled.')" />
    @elseif ($event->state === \App\Enums\EventState::Draft)
        <flux:callout icon="pencil-square" variant="warning" :heading="__('Draft — only you can see this page.')" />
    @endif

    <div class="space-y-1">
        <h1 class="text-3xl font-bold tracking-tight text-balance sm:text-4xl">{{ $event->title }}</h1>
        <p class="text-zinc-500 dark:text-zinc-400">{{ __('Hosted by :name', ['name' => $event->host->name]) }}</p>
    </div>

    @if ($showDetails)
        <div class="divide-y divide-zinc-200 rounded-2xl bg-white shadow-sm ring-1 ring-zinc-200 dark:divide-zinc-800 dark:bg-zinc-900 dark:ring-zinc-800">
            <div class="flex gap-4 p-4">
                <div class="flex size-12 shrink-0 flex-col items-center justify-center rounded-xl bg-rose-50 dark:bg-rose-500/10">
                    <span class="text-[10px] font-semibold uppercase tracking-wider text-rose-600 dark:text-rose-400">{{ $start->format('M') }}</span>
                    <span class="text-lg font-bold leading-none">{{ $start->format('j') }}</span>
                </div>
                <div class="min-w-0 flex-1">
                    <div class="font-medium">{{ $start->format('l, F j, Y') }}</div>
                    <div class="text-sm text-zinc-500 dark:text-zinc-400">
                        {{ $start->format('g:i A') }}@if ($end) – {{ $end->isSameDay($start) ? $end->format('g:i A') : $end->format('M j, g:i A') }}@endif
                        {{ $start->format('T') }}
                    </div>
                    <div class="mt-2 flex flex-wrap gap-2">
                        <flux:dropdown position="bottom" align="start">
                            <flux:button size="xs" icon="calendar" icon:trailing="chevron-down">{{ __('Add to calendar') }}</flux:button>

                            <flux:menu>
                                <flux:menu.item icon="arrow-down-tray" :href="$icsUrl">{{ __('Apple Calendar / Outlook') }}</flux:menu.item>
                                <flux:menu.item icon="arrow-top-right-on-square" :href="$event->googleCalendarUrl($detailsUrl)" target="_blank" rel="noopener">{{ __('Google Calendar') }}</flux:menu.item>
                            </flux:menu>
                        </flux:dropdown>
                    </div>
                </div>
            </div>

            @if ($event->location_name || $event->location_address)
                <div class="flex gap-4 p-4">
                    <div class="flex size-12 shrink-0 items-center justify-center rounded-xl bg-sky-50 text-sky-600 dark:bg-sky-500/10 dark:text-sky-400">
                        <flux:icon.map-pin />
                    </div>
                    <div class="min-w-0 flex-1">
                        @if ($event->location_name)
                            <div class="font-medium">{{ $event->location_name }}</div>
                        @endif
                        @if ($event->location_address)
                            <div class="text-sm text-zinc-500 dark:text-zinc-400">{{ $event->location_address }}</div>
                        @endif
                        <flux:button size="xs" icon="map" class="mt-2" :href="$event->mapUrl()" target="_blank" rel="noopener">{{ __('Directions') }}</flux:button>
                    </div>
                </div>
            @endif

            @if ($event->description)
                <div class="whitespace-pre-line break-words p-4 text-[15px] leading-relaxed">{{ $event->description }}</div>
            @endif
        </div>
    @endif
</div>
