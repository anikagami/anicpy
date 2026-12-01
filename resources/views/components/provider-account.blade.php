@props([
    'connection',
    'name' => null,
])

@php
    $providers = app(\App\Integrations\ProviderRegistry::class);
    $provider = $providers->displayName($connection->provider);
    $logo = $providers->logo($connection->provider);
    $name ??= $connection->username;
@endphp

<span {{ $attributes->class('inline-flex min-w-0 max-w-full items-center gap-1.5 align-middle') }}>
    @if ($logo)
        <img src="{{ $logo }}" alt="{{ $provider }}" title="{{ $provider }}" class="size-5 shrink-0 object-contain" data-test="provider-logo" />
        <span class="truncate">{{ $name }}</span>
    @else
        <span class="truncate">{{ $provider }} · {{ $name }}</span>
    @endif
</span>
