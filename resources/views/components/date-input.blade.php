{{-- A native date picker whose empty state is visibly empty. Pass the Livewire property as `model`. --}}
@props(['model'])

<div x-data="dateInput" x-on:input="sync()" x-on:change="sync()" x-on:focusout="sync()" class="grid gap-2">
    <flux:input type="date" wire:model="{{ $model }}" x-ref="input"
                x-bind:data-empty="empty" x-bind:data-partial="partial"
                {{ $attributes }} />
    <p x-show="partial" x-cloak class="text-sm font-medium text-red-500 dark:text-red-400">
        {{ __('Finish entering the date, or clear it.') }}
    </p>
</div>
