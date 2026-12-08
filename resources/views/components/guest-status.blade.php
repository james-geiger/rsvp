@props(['event', 'status', 'chevron' => false])

<x-chip :color="$status->color()" :chevron="$chevron" {{ $attributes }}>
    {{ $event->labelFor($status) }}
</x-chip>
