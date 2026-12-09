@props(['invitation'])

<flux:tooltip :content="__('Copy private link')">
    <flux:button size="sm" variant="ghost" icon="link" x-data :aria-label="__('Copy private link')"
                 x-on:click="navigator.clipboard.writeText(@js($invitation->url())); $flux.toast(@js(__('Private link for :name copied', ['name' => $invitation->name])))" />
</flux:tooltip>
<flux:dropdown align="end">
    <flux:button size="sm" variant="ghost" icon="ellipsis-horizontal" :aria-label="__('More')" />
    <flux:menu>
        <flux:menu.item icon="pencil" wire:click="editInvitation({{ $invitation->id }})">{{ __('Edit invitation') }}</flux:menu.item>
        <flux:menu.item icon="trash" variant="danger" wire:click="removeInvitation({{ $invitation->id }})"
                        wire:confirm="{{ __('Remove :name and their replies?', ['name' => $invitation->name]) }}">{{ __('Remove') }}</flux:menu.item>
    </flux:menu>
</flux:dropdown>
