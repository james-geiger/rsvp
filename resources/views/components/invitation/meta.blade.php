@props(['invitation', 'showCount' => true])

@php
    $parts = array_filter([
        $showCount ? trans_choice(':count guest|:count guests', $invitation->guests->count()) : null,
        match (true) {
            $invitation->allowsUnlimitedExtraGuests() => __('may bring guests'),
            $invitation->extraGuestsRemaining() > 0 => __('may bring :n more', ['n' => $invitation->extraGuestsRemaining()]),
            default => null,
        },
        $invitation->last_reminded_at
            ? __('reminded :time', ['time' => $invitation->last_reminded_at->diffForHumans()])
            : ($invitation->sent_at ? __('sent :time', ['time' => $invitation->sent_at->diffForHumans()]) : null),
        $invitation->opened_at ? __('opened :time', ['time' => $invitation->opened_at->diffForHumans()]) : null,
    ]);

    // Problems worth flagging: the latest text to someone failed, or nobody can be reached.
    $failed = $invitation->relationLoaded('deliveries')
        ? $invitation->deliveries
            ->unique(fn ($d) => $d->contact_id.'-'.$d->channel->value) // newest per person and channel
            ->filter(fn ($d) => $d->status === \App\Enums\DeliveryStatus::Failed)
        : collect();
    $named = $invitation->guests->where('is_extra', false);
    $unreachable = $invitation->guests->every(fn ($g) => $g->relationLoaded('contact'))
        && $named->isNotEmpty()
        && $named->every(fn ($g) => ! $g->contact?->email && ! $g->contact?->phone);
@endphp

@if ($parts || $failed->isNotEmpty() || $unreachable)
    <div {{ $attributes->class('flex flex-wrap items-center gap-x-2 gap-y-1') }}>
        @if ($parts)
            <flux:text class="text-xs">{{ implode(' · ', $parts) }}</flux:text>
        @endif
        @foreach ($failed as $delivery)
            <x-chip color="red" title="{{ $delivery->error }}">
                {{ __(':channel to :name failed', ['channel' => $delivery->channel === \App\Enums\DeliveryChannel::Sms ? __('Text') : __('Email'), 'name' => $delivery->contact?->name ?? __('guest')]) }}
            </x-chip>
        @endforeach
        @if ($unreachable)
            <x-chip color="amber" title="{{ __('Add an email or phone number in Contacts, or copy the private link and send it yourself.') }}">{{ __('no email or phone') }}</x-chip>
        @endif
    </div>
@endif
