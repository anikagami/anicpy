@props([
    'at' => null,
    'relative' => false,
])

@if ($at === null)
    <span class="text-zinc-400 dark:text-zinc-500">—</span>
@else
    @php
        $local = $at->copy()->setTimezone(app(\App\Backup\BackupSettings::class)->timezone());
    @endphp

    <time datetime="{{ $at->toIso8601String() }}" @if ($relative) title="{{ $local->format('M j, Y H:i T') }}" @endif>
        {{ $relative ? $at->diffForHumans() : $local->format('M j, Y H:i') }}
    </time>
@endif
