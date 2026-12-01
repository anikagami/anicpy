@use('App\Backup\CanonicalEntry')
@use('App\Backup\FieldValueFormatter')

@props([
    'changes',
    'limit' => 200,
])

@php
    $formatter = app(FieldValueFormatter::class);

    $progress = fn (?CanonicalEntry $entry): ?string => $entry === null
        ? null
        : (($entry->fields['episodes_total'] ?? null) === null
            ? __(':watched watched', ['watched' => $entry->fields['episodes_watched'] ?? 0])
            : __(':watched of :total watched', ['watched' => $entry->fields['episodes_watched'] ?? 0, 'total' => $entry->fields['episodes_total']]));
@endphp

<div class="space-y-8" data-test="changes">
    <div class="flex items-center gap-3 text-sm">
        <x-change-counts :added="count($changes->added)" :removed="count($changes->removed)" :updated="count($changes->updated)" />
    </div>

    @if ($changes->isEmpty())
        <flux:text data-test="no-differences">{{ __('The two lists are the same.') }}</flux:text>
    @endif

    @foreach (['added' => __('Added'), 'removed' => __('Removed')] as $key => $heading)
        @if ($changes->{$key} !== [])
            <section class="space-y-2" data-test="{{ $key }}">
                <flux:heading size="lg">{{ $heading }} <span class="font-normal tabular-nums text-zinc-400 dark:text-zinc-500">({{ count($changes->{$key}) }})</span></flux:heading>

                <ul class="divide-y divide-zinc-200 rounded-xl border border-zinc-200 text-sm dark:divide-zinc-700 dark:border-zinc-700">
                    @foreach (array_slice($changes->{$key}, 0, $limit) as $entry)
                        <li class="px-4 py-2" wire:key="{{ $key }}-{{ $entry->providerMediaId }}">{{ $entry->title }}</li>
                    @endforeach
                </ul>

                @if (count($changes->{$key}) > $limit)
                    <flux:text size="sm">{{ __('and :count more that are not shown', ['count' => count($changes->{$key}) - $limit]) }}</flux:text>
                @endif
            </section>
        @endif
    @endforeach

    @if ($changes->updated !== [])
        <section class="space-y-2" data-test="updated">
            <flux:heading size="lg">{{ __('Modified') }} <span class="font-normal tabular-nums text-zinc-400 dark:text-zinc-500">({{ count($changes->updated) }})</span></flux:heading>

            <div class="space-y-3">
                @foreach (array_slice($changes->updated, 0, $limit) as $entry)
                    <flux:card class="space-y-3" wire:key="updated-{{ $entry->providerMediaId }}">
                        <flux:heading>{{ $entry->title }}</flux:heading>

                        <table class="w-full text-sm">
                            <thead>
                                <tr class="text-start text-zinc-500 dark:text-zinc-400">
                                    <th class="w-1/4 pb-1 pe-4 text-start font-normal">{{ __('Field') }}</th>
                                    <th class="w-[37%] pb-1 pe-4 text-start font-normal">{{ __('Before') }}</th>
                                    <th class="w-[37%] pb-1 text-start font-normal">{{ __('After') }}</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-zinc-200 dark:divide-zinc-700">
                                @foreach ($entry->fields as $field)
                                    @php
                                        $showsCount = $field->field === 'watched_episode_numbers';
                                    @endphp

                                    <tr class="align-top" data-test="field-{{ $field->field }}">
                                        <td class="py-2 pe-4 text-zinc-500 dark:text-zinc-400">{{ $formatter->label($field->field) }}</td>
                                        <td class="whitespace-pre-line break-words py-2 pe-4 text-red-700 dark:text-red-300" data-test="before">{{ $formatter->format($field->before) }}@if ($showsCount && $progress($entry->before))<span class="block text-xs text-zinc-500 dark:text-zinc-400">{{ $progress($entry->before) }}</span>@endif</td>
                                        <td class="whitespace-pre-line break-words py-2 text-green-700 dark:text-green-300" data-test="after">{{ $formatter->format($field->after) }}@if ($showsCount && $progress($entry->after))<span class="block text-xs text-zinc-500 dark:text-zinc-400">{{ $progress($entry->after) }}</span>@endif</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </flux:card>
                @endforeach
            </div>

            @if (count($changes->updated) > $limit)
                <flux:text size="sm">{{ __('and :count more that are not shown', ['count' => count($changes->updated) - $limit]) }}</flux:text>
            @endif
        </section>
    @endif
</div>
