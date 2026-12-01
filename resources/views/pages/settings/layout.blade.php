@props(['heading' => '', 'subheading' => '', 'wide' => false])

<div class="flex items-start max-md:flex-col">
    <div class="me-10 w-full pb-4 md:w-[220px]">
        <flux:navlist aria-label="{{ __('Settings') }}">
            @accountsEnabled
                <flux:navlist.item :href="route('profile.edit')" wire:navigate>{{ __('Profile') }}</flux:navlist.item>
            @endaccountsEnabled
            <flux:navlist.item :href="route('backup-settings.edit')" wire:navigate>{{ __('Backups') }}</flux:navlist.item>
            @accountsEnabled
                <flux:navlist.item :href="route('security.edit')" wire:navigate>{{ __('Security') }}</flux:navlist.item>
            @endaccountsEnabled
            <flux:navlist.item :href="route('appearance.edit')" wire:navigate>{{ __('Appearance') }}</flux:navlist.item>
            <flux:navlist.item :href="route('logs.index')" wire:navigate>{{ __('Logs') }}</flux:navlist.item>
        </flux:navlist>
    </div>

    <flux:separator class="md:hidden" />

    <div class="min-w-0 flex-1 self-stretch max-md:pt-6">
        <flux:heading>{{ $heading }}</flux:heading>
        <flux:subheading>{{ $subheading }}</flux:subheading>

        <div @class(['mt-5 w-full', 'max-w-lg' => ! $wide, 'max-w-4xl' => $wide])>
            {{ $slot }}
        </div>
    </div>
</div>
