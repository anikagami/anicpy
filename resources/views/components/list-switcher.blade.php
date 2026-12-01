@props([
    'lists',
    'selected',
    'property' => 'mediaType',
])

{{--
    Lets a page choose which list of an account it shows, such as its anime or its manga. Each card says where that
    list stands, and choosing one sets the page's `$property`, so a page only has to read it.
--}}
<div {{ $attributes->class('grid gap-3 sm:grid-cols-2 lg:grid-cols-3') }} role="group" aria-label="{{ __('List') }}" data-test="list-switcher">
    @foreach ($lists as $list)
        @php
            $isSelected = $list->is($selected);
        @endphp

        <button
            type="button"
            wire:key="list-{{ $list->media_type->value }}"
            wire:click="$set('{{ $property }}', '{{ $list->media_type->value }}')"
            aria-pressed="{{ $isSelected ? 'true' : 'false' }}"
            @class([
                'rounded-xl border p-4 text-start transition focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-accent',
                'border-accent bg-zinc-50 ring-1 ring-accent dark:bg-white/5' => $isSelected,
                'border-zinc-200 hover:bg-zinc-50 dark:border-zinc-700 dark:hover:bg-white/5' => ! $isSelected,
            ])
            data-test="list-{{ $list->media_type->value }}"
            data-selected="{{ $isSelected ? 'true' : 'false' }}"
        >
            <span class="flex items-center justify-between gap-2">
                <flux:heading>{{ $list->media_type->label() }}</flux:heading>

                @unless ($list->enabled)
                    <flux:badge size="sm" data-test="list-off-{{ $list->media_type->value }}">{{ __('Not backed up') }}</flux:badge>
                @endunless
            </span>

            <span class="mt-1 block">
                <flux:text size="sm" data-test="list-latest-{{ $list->media_type->value }}">
                    @if ($list->currentVersion)
                        v{{ $list->currentVersion->version_number }} · {{ trans_choice(':count entry|:count entries', $list->currentVersion->entry_count) }}
                    @else
                        {{ __('Not backed up yet') }}
                    @endif
                </flux:text>

                @if ($list->last_changed_at)
                    <flux:text size="sm">{{ __('Changed') }} <x-local-time :at="$list->last_changed_at" relative /></flux:text>
                @endif
            </span>
        </button>
    @endforeach
</div>
