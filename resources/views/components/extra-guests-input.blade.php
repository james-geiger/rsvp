@props([
    'model',             // wire:model for the number
    'unlimitedModel',    // wire:model for the "Unlimited" checkbox
    'unlimited' => false,
    'label' => __('Extra guests'),
    'description' => null,
])

{{-- A count of extra guests, or "Unlimited". Stored as null when unlimited. --}}
<flux:field {{ $attributes }}>
    <flux:label>{{ $label }}</flux:label>
    @if ($description)
        <flux:description>{{ $description }}</flux:description>
    @endif
    <div class="flex items-center gap-4">
        <flux:input type="number" min="0" max="20" wire:model="{{ $model }}" :disabled="$unlimited"
                    :aria-label="$label" class="max-w-24" />
        <flux:checkbox wire:model.live="{{ $unlimitedModel }}" :label="__('Unlimited')" />
    </div>
    <flux:error :name="$model" />
</flux:field>
