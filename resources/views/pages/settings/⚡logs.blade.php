<?php

use App\Enums\LogLevel;
use App\Logs\LogExcerpt;
use App\Logs\LogException;
use App\Logs\LogFile;
use App\Logs\LogReader;
use Flux\Flux;
use Illuminate\Support\Collection;
use Illuminate\Support\Number;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Logs')] class extends Component {
    private const PAGE_SIZE = 50;

    public string $file = '';

    public string $level = '';

    public string $search = '';

    /**
     * How many entries are listed. Only the Show more button raises it, so that a request cannot ask for them all.
     */
    #[Locked]
    public int $limit = self::PAGE_SIZE;

    /**
     * Open the newest log file.
     */
    public function mount(): void
    {
        $this->file = $this->files->first()?->name ?? '';
    }

    /**
     * Get the log files, the most recently written first.
     *
     * @return Collection<int, LogFile>
     */
    #[Computed]
    public function files(): Collection
    {
        return app(LogReader::class)->files();
    }

    /**
     * Get the file that is open. A name that is not one of the log files opens the newest one instead.
     */
    #[Computed]
    public function selectedFile(): ?LogFile
    {
        return $this->files->firstWhere('name', $this->file) ?? $this->files->first();
    }

    /**
     * Get the entries of the open file that match the level and the search.
     */
    #[Computed]
    public function excerpt(): ?LogExcerpt
    {
        $file = $this->selectedFile;

        return $file === null ? null : app(LogReader::class)->excerpt($file, LogLevel::tryFrom($this->level), $this->search, $this->limit);
    }

    /**
     * Get whether anicpy is writing to the open file now, in which case deleting it empties it instead.
     */
    #[Computed]
    public function selectedFileIsBeingWritten(): bool
    {
        $file = $this->selectedFile;

        return $file !== null && app(LogReader::class)->isBeingWritten($file);
    }

    /**
     * Delete the log file with this name, or empty it when anicpy is writing to it. A name that is not one of the log
     * files, such as one of a file that is already gone, deletes nothing.
     */
    public function deleteFile(string $name): void
    {
        $logs = app(LogReader::class);
        $file = $logs->find($name);

        Flux::modal('delete-log-file')->close();

        if ($file === null) {
            return;
        }

        try {
            $emptied = $logs->delete($file);
        } catch (LogException $exception) {
            Flux::toast(variant: 'danger', text: __($exception->getMessage()));

            return;
        }

        unset($this->files, $this->selectedFile, $this->excerpt, $this->selectedFileIsBeingWritten);

        $this->file = $emptied ? $file->name : ($this->files->first()?->name ?? '');
        $this->limit = self::PAGE_SIZE;

        Flux::toast(variant: 'success', text: $emptied ? __('Log file emptied.') : __('Log file deleted.'));
    }

    /**
     * List more entries.
     */
    public function showMore(): void
    {
        $this->limit += self::PAGE_SIZE;
    }

    /**
     * Start again from the newest entries when another file is opened or the entries are narrowed or widened.
     */
    public function updated(string $property): void
    {
        if (in_array($property, ['file', 'level', 'search'], true)) {
            $this->limit = self::PAGE_SIZE;
        }
    }
}; ?>

<section class="w-full">
    @include('partials.settings-heading')

    <flux:heading level="2" class="sr-only">{{ __('Logs') }}</flux:heading>

    <x-pages::settings.layout wide :heading="__('Logs')" :subheading="__('What anicpy has recorded, newest first.')">
        @if ($this->selectedFile === null)
            <flux:text data-test="no-log-files">{{ __('There are no log files yet. One appears as soon as anicpy has something to record.') }}</flux:text>
        @else
            <div class="space-y-4">
                <div class="flex flex-wrap items-center gap-3">
                    <flux:select wire:model.live="file" class="sm:max-w-64" :aria-label="__('Log file')" data-test="log-file">
                        @foreach ($this->files as $logFile)
                            <flux:select.option :value="$logFile->name" wire:key="file-{{ $logFile->name }}">{{ $logFile->name }} ({{ Number::fileSize($logFile->sizeBytes, precision: 1) }})</flux:select.option>
                        @endforeach
                    </flux:select>

                    <flux:select wire:model.live="level" class="sm:max-w-40" :aria-label="__('Level')" data-test="log-level">
                        <flux:select.option value="">{{ __('Any level') }}</flux:select.option>
                        @foreach (LogLevel::cases() as $option)
                            <flux:select.option :value="$option->value">{{ $option->label() }}</flux:select.option>
                        @endforeach
                    </flux:select>

                    <flux:input wire:model.live.debounce.400ms="search" type="search" icon="magnifying-glass" class="sm:max-w-64" :placeholder="__('Search')" :aria-label="__('Search')" data-test="log-search" />

                    <flux:button size="sm" icon="arrow-path" wire:click="$refresh" data-test="refresh-log">{{ __('Refresh') }}</flux:button>
                    <flux:button size="sm" icon="arrow-down-tray" :href="route('logs.download', $this->selectedFile->name)" data-test="download-log">{{ __('Download') }}</flux:button>

                    <flux:modal.trigger name="delete-log-file">
                        <flux:button size="sm" variant="danger" icon="trash" data-test="delete-log">{{ __('Delete') }}</flux:button>
                    </flux:modal.trigger>
                </div>

                @if ($this->excerpt->partial)
                    <flux:callout icon="information-circle" data-test="log-partial">
                        <flux:callout.text>{{ __('This file is large, so only its last :size are listed. Download it to read the rest.', ['size' => Number::fileSize(LogReader::WINDOW_BYTES, precision: 0)]) }}</flux:callout.text>
                    </flux:callout>
                @endif

                @if ($this->excerpt->entries === [])
                    <flux:text data-test="no-log-entries">{{ $this->level !== '' || trim($this->search) !== '' ? __('No entries match.') : __('This file has no entries.') }}</flux:text>
                @else
                    <ul class="divide-y divide-zinc-200 dark:divide-zinc-700" data-test="log-entries">
                        @foreach ($this->excerpt->entries as $entry)
                            <li wire:key="entry-{{ $loop->index }}" class="py-3" data-test="log-entry">
                                <details>
                                    <summary @class(['flex list-none items-start gap-3 [&::-webkit-details-marker]:hidden', 'cursor-pointer' => $entry->details !== null])>
                                        <flux:badge size="sm" :color="$entry->level->color()" class="mt-0.5 shrink-0">{{ $entry->level->label() }}</flux:badge>
                                        <span class="min-w-0 flex-1">
                                            <span class="block text-xs text-zinc-500 dark:text-zinc-400">{{ $entry->time }} · {{ $entry->environment }}</span>
                                            <span class="block wrap-anywhere text-sm text-zinc-900 dark:text-white">{{ $entry->summary }}</span>
                                        </span>
                                    </summary>

                                    @if ($entry->details !== null)
                                        <pre class="mt-2 max-h-96 overflow-auto whitespace-pre-wrap wrap-anywhere rounded-lg bg-zinc-100 p-3 text-xs text-zinc-800 dark:bg-zinc-800 dark:text-zinc-200">{{ $entry->details }}</pre>
                                    @endif
                                </details>
                            </li>
                        @endforeach
                    </ul>

                    @if ($this->excerpt->hasMore)
                        <flux:button wire:click="showMore" data-test="show-more-log">{{ __('Show more') }}</flux:button>
                    @endif
                @endif
            </div>

            <flux:modal name="delete-log-file" focusable class="max-w-lg" data-test="delete-log-modal">
                <div class="space-y-6">
                    <flux:heading size="lg" class="wrap-anywhere">{{ ($this->selectedFileIsBeingWritten ? __('Empty :name?', ['name' => $this->selectedFile->name]) : __('Delete :name?', ['name' => $this->selectedFile->name])) }}</flux:heading>

                    <flux:callout variant="danger" icon="exclamation-triangle" data-test="delete-log-warning">
                        <flux:callout.text>
                            @if ($this->selectedFileIsBeingWritten)
                                {{ __('anicpy is writing to this file right now, so it is emptied and not removed. Everything in it is lost. This cannot be undone.') }}
                            @else
                                {{ __('The file and everything in it is permanently deleted. This cannot be undone.') }}
                            @endif
                        </flux:callout.text>
                    </flux:callout>

                    <div class="flex justify-end gap-2">
                        <flux:modal.close>
                            <flux:button variant="ghost">{{ __('Cancel') }}</flux:button>
                        </flux:modal.close>

                        <flux:button variant="danger" wire:click="deleteFile(@js($this->selectedFile->name))" data-test="confirm-delete-log">{{ $this->selectedFileIsBeingWritten ? __('Empty file') : __('Delete file') }}</flux:button>
                    </div>
                </div>
            </flux:modal>

        @endif
    </x-pages::settings.layout>
</section>
