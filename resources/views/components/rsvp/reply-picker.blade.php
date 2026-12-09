@props(['event', 'options', 'selectedClasses', 'model', 'value', 'name'])

{{-- Large tap targets that wrap, so long custom labels still fit on a phone. --}}
<div role="radiogroup" aria-label="{{ __('Reply') }}" class="grid gap-2" style="grid-template-columns: repeat({{ min(count($options), 3) }}, minmax(0, 1fr))">
    @foreach ($options as $option)
        <label @class([
            'flex min-h-11 cursor-pointer items-center justify-center rounded-xl px-3 py-2 text-center text-sm font-semibold ring-1 transition has-[:focus-visible]:outline-2 has-[:focus-visible]:outline-offset-2',
            $selectedClasses[$option->value] => $value === $option->value,
            'bg-zinc-50 text-zinc-700 ring-zinc-200 hover:bg-zinc-100 dark:bg-zinc-800 dark:text-zinc-200 dark:ring-zinc-700 dark:hover:bg-zinc-700' => $value !== $option->value,
        ])>
            <input type="radio" class="sr-only" name="{{ $name }}" value="{{ $option->value }}" wire:model.live="{{ $model }}" />
            {{ $event->labelFor($option) }}
        </label>
    @endforeach
</div>
