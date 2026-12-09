@props(['invitation', 'showCount' => true])

@php
    $parts = array_filter([
        $showCount ? trans_choice(':count guest|:count guests', $invitation->guests->count()) : null,
        match (true) {
            $invitation->allowsUnlimitedExtraGuests() => __('may bring guests'),
            $invitation->extraGuestsRemaining() > 0 => __('may bring :n more', ['n' => $invitation->extraGuestsRemaining()]),
            default => null,
        },
        $invitation->opened_at ? __('opened :time', ['time' => $invitation->opened_at->diffForHumans()]) : null,
    ]);
@endphp

@if ($parts)
    <flux:text {{ $attributes->class('text-xs') }}>{{ implode(' · ', $parts) }}</flux:text>
@endif
