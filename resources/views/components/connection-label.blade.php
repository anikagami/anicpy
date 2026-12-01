@props([
    'connection',
])

<div {{ $attributes->class('min-w-0') }}>
    @if ($connection->display_name)
        <div class="truncate font-medium text-zinc-900 dark:text-white">{{ $connection->display_name }}</div>
        <flux:text size="sm"><x-provider-account :connection="$connection" /></flux:text>
    @else
        <div class="font-medium text-zinc-900 dark:text-white"><x-provider-account :connection="$connection" /></div>
    @endif
</div>
