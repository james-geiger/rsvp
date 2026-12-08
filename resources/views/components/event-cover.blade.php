@props(['event', 'showTitle' => true])

@php
    // A stable gradient per event when there is no cover photo.
    $gradients = [
        'from-rose-400 via-fuchsia-500 to-indigo-500',
        'from-amber-300 via-orange-400 to-rose-500',
        'from-emerald-300 via-teal-400 to-sky-500',
        'from-sky-400 via-indigo-500 to-violet-600',
        'from-lime-300 via-emerald-400 to-teal-600',
    ];
    $gradient = $gradients[$event->id % count($gradients)];
@endphp

<div {{ $attributes->class(['relative overflow-hidden bg-gradient-to-br', $gradient => ! $event->coverUrl()]) }}>
    @if ($event->coverUrl())
        <img src="{{ $event->coverUrl() }}" alt="" class="absolute inset-0 size-full object-cover" />
    @elseif ($showTitle)
        <div class="absolute inset-0 flex items-center justify-center p-6">
            <span class="line-clamp-2 text-center text-2xl font-semibold tracking-tight text-white/90 drop-shadow">{{ $event->title }}</span>
        </div>
    @endif
    {{ $slot }}
</div>
