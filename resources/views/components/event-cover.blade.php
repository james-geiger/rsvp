@props(['event', 'showTitle' => true])

@php
    $gradient = $event->coverGradient();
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
