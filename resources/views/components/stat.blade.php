@props([
    'label',
    'value' => null,
    'hint' => null,
    'info' => null,
])

<flux:card {{ $attributes->class('space-y-1') }}>
    <div class="flex items-center gap-1">
        <flux:text size="sm">{{ $label }}</flux:text>

        @if ($info)
            <flux:tooltip :content="$info">
                <span class="text-zinc-400 hover:text-zinc-600 dark:text-zinc-500 dark:hover:text-zinc-300" aria-hidden="true" data-test="stat-info">
                    <flux:icon.information-circle variant="micro" />
                </span>
            </flux:tooltip>
        @endif
    </div>
    <div class="text-2xl font-semibold tabular-nums text-zinc-900 dark:text-white">{{ $slot->isEmpty() ? $value : $slot }}</div>
    @if ($hint)
        <flux:text size="sm">{{ $hint }}</flux:text>
    @endif
</flux:card>
