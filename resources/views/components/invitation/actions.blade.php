@props(['invitation', 'canSend' => false])

@php
    $awaiting = $invitation->guests->contains(fn ($g) => ! $g->is_extra && $g->status === \App\Enums\GuestStatus::Pending);
@endphp

<flux:tooltip :content="__('Copy private link')">
    <flux:button size="sm" variant="ghost" icon="link" x-data :aria-label="__('Copy private link')"
                 x-on:click="navigator.clipboard.writeText(@js($invitation->url())); $flux.toast(@js(__('Private link for :name copied', ['name' => $invitation->name])))" />
</flux:tooltip>
<flux:dropdown align="end">
    <flux:button size="sm" variant="ghost" icon="ellipsis-horizontal" :aria-label="__('More')" />
    <flux:menu>
        @if ($canSend)
            <flux:menu.item icon="paper-airplane" wire:click="sendOne({{ $invitation->id }}, 'invitation')"
                            wire:confirm="{{ $invitation->sent_at ? __('Send :name their invitation again?', ['name' => $invitation->name]) : __('Send :name their invitation?', ['name' => $invitation->name]) }}">
                {{ $invitation->sent_at ? __('Resend invitation') : __('Send invitation') }}
            </flux:menu.item>
            @if ($invitation->sent_at && $awaiting)
                <flux:menu.item icon="bell" wire:click="sendOne({{ $invitation->id }}, 'reminder')"
                                wire:confirm="{{ __('Remind :name to reply?', ['name' => $invitation->name]) }}">{{ __('Send reminder') }}</flux:menu.item>
            @endif
            <flux:menu.separator />
        @endif
        <flux:menu.item icon="pencil" wire:click="editInvitation({{ $invitation->id }})">{{ __('Edit invitation') }}</flux:menu.item>
        <flux:menu.item icon="trash" variant="danger" wire:click="removeInvitation({{ $invitation->id }})"
                        wire:confirm="{{ __('Remove :name and their replies?', ['name' => $invitation->name]) }}">{{ __('Remove') }}</flux:menu.item>
    </flux:menu>
</flux:dropdown>
