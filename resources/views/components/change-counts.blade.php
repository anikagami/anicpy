@props([
    'added' => 0,
    'removed' => 0,
    'updated' => 0,
])

@if ($added + $removed + $updated === 0)
    <span class="text-zinc-500 dark:text-zinc-400">{{ __('No changes') }}</span>
@else
    <span class="tabular-nums" title="{{ __(':added added, :removed removed, :updated updated', ['added' => $added, 'removed' => $removed, 'updated' => $updated]) }}">
        <span class="text-green-600 dark:text-green-400">+{{ $added }}</span>
        <span class="text-red-600 dark:text-red-400">−{{ $removed }}</span>
        <span class="text-amber-600 dark:text-amber-400">~{{ $updated }}</span>
    </span>
@endif
