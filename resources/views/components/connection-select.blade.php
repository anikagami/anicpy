@use('App\Integrations\ProviderRegistry')

@props([
    'connections',
    'all' => null,
])

<flux:select {{ $attributes }}>
    @if ($all)
        <flux:select.option value="">{{ $all }}</flux:select.option>
    @endif

    @foreach ($connections as $option)
        <flux:select.option :value="$option->uuid" wire:key="option-{{ $option->uuid }}">{{ ($option->display_name ?? $option->username).' ('.app(ProviderRegistry::class)->displayName($option->provider).')' }}</flux:select.option>
    @endforeach
</flux:select>
