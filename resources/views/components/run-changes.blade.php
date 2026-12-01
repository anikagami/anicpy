@props([
    'run',
])

@if ($run->status !== \App\Enums\BackupRunStatus::Completed)
    <span class="text-zinc-400 dark:text-zinc-500">—</span>
@else
    <x-change-counts :added="$run->added_count" :removed="$run->removed_count" :updated="$run->updated_count" />
@endif
