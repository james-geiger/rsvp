{{--
    A time field people can type into ("6pm", "6:30 PM", "18:30") instead of the native
    segmented picker, which silently drops a partly-edited time. Suggests half-hour times.
    Pass the Livewire property as `model`.
--}}
@props(['model'])

<div x-data="timeInput($wire.entangle(@js($model)))">
    <flux:input x-ref="input" x-model="text" x-on:input="typed()" x-on:blur="tidy()" x-on:change="tidy()"
                name="{{ $model }}" list="time-suggestions" inputmode="text" autocomplete="off"
                :placeholder="__('6:30 PM')" icon:trailing="clock"
                x-bind:aria-invalid="unreadable ? 'true' : null"
                {{ $attributes }} />
    <p x-show="unreadable" x-cloak class="mt-2 text-sm font-medium text-red-500 dark:text-red-400">
        {{ __('Enter a time like 6:30 PM.') }}
    </p>
</div>

@once
    <datalist id="time-suggestions">
        @foreach (range(0, 47) as $slot)
            <option value="{{ now()->startOfDay()->addMinutes($slot * 30)->format('g:i A') }}"></option>
        @endforeach
    </datalist>
@endonce
