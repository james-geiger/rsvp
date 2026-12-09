@props(['color' => 'zinc', 'chevron' => false])

@php
    // Literal class strings so Tailwind can see them.
    $colors = [
        'zinc' => 'bg-zinc-500/10 text-zinc-700 ring-zinc-500/20 dark:bg-zinc-400/10 dark:text-zinc-300 dark:ring-zinc-400/20',
        'lime' => 'bg-lime-500/10 text-lime-800 ring-lime-600/20 dark:bg-lime-400/10 dark:text-lime-300 dark:ring-lime-400/25',
        'amber' => 'bg-amber-500/10 text-amber-800 ring-amber-600/20 dark:bg-amber-400/10 dark:text-amber-300 dark:ring-amber-400/25',
        'rose' => 'bg-rose-500/10 text-rose-700 ring-rose-600/20 dark:bg-rose-400/10 dark:text-rose-300 dark:ring-rose-400/25',
        'red' => 'bg-red-500/10 text-red-700 ring-red-600/20 dark:bg-red-400/10 dark:text-red-300 dark:ring-red-400/25',
        'sky' => 'bg-sky-500/10 text-sky-700 ring-sky-600/20 dark:bg-sky-400/10 dark:text-sky-300 dark:ring-sky-400/25',
    ];
@endphp

<span {{ $attributes->class(['inline-flex shrink-0 items-center gap-0.5 whitespace-nowrap rounded-full px-1.5 py-px text-[11px] font-medium leading-4 ring-1 ring-inset', $colors[$color] ?? $colors['zinc']]) }}>
    {{ $slot }}
    @if ($chevron)
        <flux:icon.chevron-down variant="micro" class="-me-0.5 size-3 opacity-60" />
    @endif
</span>
