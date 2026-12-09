@props(['event', 'title' => null])

@php
    $start = $event->localStartsAt();
    // Link previews follow the shared page: no date or place when the host keeps details private.
    $summary = $event->showsDetailsPublicly()
        ? collect([$start->format('l, F j · g:i A'), $event->location_name])->filter()->join(' · ')
        : __('Hosted by :name', ['name' => $event->host->name]);
@endphp
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        @include('partials.head', ['title' => $title ?? $event->title])
        <meta name="robots" content="noindex, nofollow" />
        <meta name="theme-color" media="(prefers-color-scheme: light)" content="#fafafa" />
        <meta name="theme-color" media="(prefers-color-scheme: dark)" content="#09090b" />
        <meta name="description" content="{{ $summary }}" />
        <meta property="og:type" content="website" />
        <meta property="og:title" content="{{ $event->title }}" />
        <meta property="og:description" content="{{ $summary }}" />
        <meta property="og:url" content="{{ url()->current() }}" />
        @if ($event->coverUrl())
            <meta property="og:image" content="{{ url($event->coverUrl()) }}" />
            <meta name="twitter:card" content="summary_large_image" />
        @endif
    </head>
    <body class="min-h-screen bg-zinc-50 text-zinc-900 antialiased dark:bg-zinc-950 dark:text-zinc-100">
        {{ $slot }}

        <footer class="py-10 text-center text-xs text-zinc-400">
            {{ __('Sent with :app', ['app' => config('app.name')]) }}
        </footer>

        @persist('toast')
            <flux:toast.group>
                <flux:toast />
            </flux:toast.group>
        @endpersist

        @fluxScripts
    </body>
</html>
