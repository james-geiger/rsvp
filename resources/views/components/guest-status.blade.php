@props(['event', 'status'])

<flux:badge size="sm" :color="$status->color()" {{ $attributes }}>
    {{ $event->labelFor($status) }}
</flux:badge>
