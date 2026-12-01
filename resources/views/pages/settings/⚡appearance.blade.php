<?php

use App\Backup\DisplaySettings;
use App\Enums\ListView;
use Flux\Flux;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Appearance settings')] class extends Component {
    public string $listView = 'paginated';

    /**
     * Load the current settings.
     */
    public function mount(DisplaySettings $settings): void
    {
        $this->listView = $settings->listView()->value;
    }

    /**
     * Save how lists are shown as soon as it is chosen.
     */
    public function updatedListView(DisplaySettings $settings): void
    {
        $validated = $this->validate([
            'listView' => ['required', Rule::enum(ListView::class)],
        ]);

        $settings->saveListView(ListView::from($validated['listView']));

        Flux::toast(variant: 'success', text: __('List display saved.'));
    }
}; ?>

<section class="w-full">
    @include('partials.settings-heading')

    <flux:heading level="2" class="sr-only">{{ __('Appearance settings') }}</flux:heading>

    <x-pages::settings.layout :heading="__('Appearance')" :subheading="__('Update the appearance settings for your account')">
        <div class="space-y-8">
            <flux:radio.group x-data variant="segmented" x-model="$flux.appearance">
                <flux:radio value="light" icon="sun">{{ __('Light') }}</flux:radio>
                <flux:radio value="dark" icon="moon">{{ __('Dark') }}</flux:radio>
                <flux:radio value="system" icon="computer-desktop">{{ __('System') }}</flux:radio>
            </flux:radio.group>

            <flux:radio.group wire:model.live="listView" :label="__('Lists')" :description="__('How a list is shown on the Anime list and Manga list pages.')" data-test="list-view">
                @foreach (ListView::cases() as $view)
                    <flux:radio :value="$view->value" :label="$view->label()" :description="$view->description()" />
                @endforeach
            </flux:radio.group>
        </div>
    </x-pages::settings.layout>
</section>
