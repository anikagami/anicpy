<?php

use App\Backup\ArchiveException;
use App\Backup\BackupSettings;
use App\Backup\ListChanges;
use App\Backup\ListComparator;
use App\Backup\ListVersionReader;
use App\Backup\SnapshotReader;
use App\Livewire\Concerns\ChoosesList;
use App\Models\Connection;
use App\Models\ListVersion;
use App\Models\Snapshot;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

new #[Title('Compare versions')] class extends Component {
    use ChoosesList;

    /**
     * The UUID of the connection whose versions are compared. Empty means the first one.
     */
    #[Url(as: 'connection', except: '')]
    public string $connection = '';

    /**
     * The version number of the snapshot to compare from, and of the one to compare to. Both empty means the two
     * latest versions, which are compared from SQLite.
     */
    #[Url(except: '')]
    public string $from = '';

    #[Url(except: '')]
    public string $to = '';

    /**
     * Settle on the connection and the list being compared, so that the selectors show what is shown.
     */
    public function mount(): void
    {
        $this->connection = $this->selected?->uuid ?? '';
        $this->mediaType = $this->selectedList?->media_type->value ?? '';
    }

    /**
     * Get every connection, since each keeps its versions after it is disconnected.
     *
     * @return Collection<int, Connection>
     */
    #[Computed]
    public function connections(): Collection
    {
        return Connection::query()->with(['lists.currentVersion', 'lists.previousVersion'])->orderBy('provider')->orderBy('username')->get();
    }

    /**
     * Get the connection being compared: the one chosen, or the first when none or an unknown one was chosen.
     */
    #[Computed]
    public function selected(): ?Connection
    {
        return $this->connections->firstWhere('uuid', $this->connection) ?? $this->connections->first();
    }

    /**
     * Get the selected list's retained snapshots, newest first. Any two of them can be compared.
     *
     * @return Collection<int, Snapshot>
     */
    #[Computed]
    public function snapshots(): Collection
    {
        return $this->selected === null
            ? new Collection
            : Snapshot::query()->where('connection_id', $this->selected->id)->where('media_type', $this->selectedType)->orderByDesc('version_number')->get();
    }

    /**
     * Get the comparison to show, and when there is none, why.
     *
     * Without a choice it is the previous distinct version against the current one, read from SQLite. With two
     * snapshots chosen it is read from their archive files. Both feed the same comparator, so a field is judged
     * changed by the same rules either way.
     *
     * @return array{state: string, source?: string, from?: int, fromAt?: CarbonInterface, to?: int, toAt?: CarbonInterface, changes?: ListChanges, message?: string}
     */
    #[Computed]
    public function comparison(): array
    {
        $selected = $this->selected;

        if ($selected === null) {
            return ['state' => 'none'];
        }

        if ($this->from === '' && $this->to === '') {
            return $this->latestTwoVersions();
        }

        if ($this->from === '' || $this->to === '') {
            return ['state' => 'incomplete'];
        }

        $from = $this->snapshots->firstWhere('version_number', (int) $this->from);
        $to = $this->snapshots->firstWhere('version_number', (int) $this->to);

        if (! $from instanceof Snapshot || ! $to instanceof Snapshot) {
            return ['state' => 'unknown'];
        }

        if ($from->is($to)) {
            return ['state' => 'same'];
        }

        try {
            $reader = app(SnapshotReader::class);
            $changes = app(ListComparator::class)->compare($reader->list($from), $reader->list($to));
        } catch (ArchiveException $exception) {
            return ['state' => 'error', 'message' => $exception->getMessage()];
        }

        return [
            'state' => 'ready',
            'source' => 'archive',
            'from' => $from->version_number,
            'fromAt' => $from->created_at,
            'to' => $to->version_number,
            'toAt' => $to->created_at,
            'changes' => $changes,
        ];
    }

    /**
     * Compare the previous distinct version with the current one from the two versions SQLite keeps whole.
     *
     * @return array{state: string, source?: string, from?: int, fromAt?: CarbonInterface, to?: int, toAt?: CarbonInterface, changes?: ListChanges}
     */
    private function latestTwoVersions(): array
    {
        $previous = $this->selectedList?->previousVersion;
        $current = $this->selectedList?->currentVersion;

        if (! $current instanceof ListVersion) {
            return ['state' => 'no-backup'];
        }

        if (! $previous instanceof ListVersion) {
            return ['state' => 'single-version'];
        }

        $reader = app(ListVersionReader::class);

        return [
            'state' => 'ready',
            'source' => 'database',
            'from' => $previous->version_number,
            'fromAt' => $previous->created_at,
            'to' => $current->version_number,
            'toAt' => $current->created_at,
            'changes' => app(ListComparator::class)->compare($reader->read($previous), $reader->read($current)),
        ];
    }

    /**
     * Get the text that names a snapshot in the selectors.
     */
    public function snapshotLabel(Snapshot $snapshot): string
    {
        return __('Version :version · :date · :entries', [
            'version' => $snapshot->version_number,
            'date' => $snapshot->created_at->setTimezone(app(BackupSettings::class)->timezone())->format('M j, Y H:i'),
            'entries' => trans_choice(':count entry|:count entries', $snapshot->entry_count),
        ]);
    }

    /**
     * Compare the two latest versions again.
     */
    public function useLatestVersions(): void
    {
        $this->from = '';
        $this->to = '';
    }

    /**
     * Start from the latest two versions when another connection is chosen, since snapshots belong to one account.
     */
    public function updatedConnection(): void
    {
        $this->mediaType = '';
        $this->useLatestVersions();
    }

    /**
     * Start from the latest two versions when another list is chosen, since snapshots belong to one list.
     */
    public function updatedMediaType(): void
    {
        $this->useLatestVersions();
    }
}; ?>

<section class="w-full">
    <x-page-heading :title="__('Compare versions')" :subtitle="__('What changed between two versions of a list.')" />

    @if ($this->connections->isEmpty())
        <div class="space-y-3">
            <flux:text>{{ __('No accounts are connected yet, so there is nothing to compare.') }}</flux:text>
            <flux:button size="sm" variant="primary" icon="plus" :href="route('connections.index')" wire:navigate>{{ __('Add a connection') }}</flux:button>
        </div>
    @else
        @php
            $selected = $this->selected;
            $comparison = $this->comparison;
        @endphp

        <div class="mb-6 space-y-4">
            <div class="flex flex-wrap items-center gap-3">
                @if ($this->connections->count() > 1)
                    <x-connection-select wire:model.live="connection" :connections="$this->connections" class="sm:max-w-56" :aria-label="__('Account')" data-test="connection-filter" />
                @endif

                <flux:button size="sm" variant="ghost" icon="arrow-left" :href="route('snapshots.index', ['connection' => $selected->uuid, 'list' => $this->selectedType->value])" wire:navigate>{{ __('All snapshots') }}</flux:button>
            </div>

            @if ($this->lists->count() > 1)
                <x-list-switcher :lists="$this->lists" :selected="$this->selectedList" />
            @endif

            @if ($this->snapshots->count() > 1)
                <div class="flex flex-wrap items-end gap-3" data-test="selection">
                    <flux:select wire:model.live="from" :label="__('From')" :placeholder="__('Choose a snapshot')" class="sm:w-96" data-test="from">
                        @foreach ($this->snapshots as $snapshot)
                            <flux:select.option :value="$snapshot->version_number" wire:key="from-{{ $snapshot->id }}">{{ $this->snapshotLabel($snapshot) }}</flux:select.option>
                        @endforeach
                    </flux:select>

                    <flux:select wire:model.live="to" :label="__('To')" :placeholder="__('Choose a snapshot')" class="sm:w-96" data-test="to">
                        @foreach ($this->snapshots as $snapshot)
                            <flux:select.option :value="$snapshot->version_number" wire:key="to-{{ $snapshot->id }}">{{ $this->snapshotLabel($snapshot) }}</flux:select.option>
                        @endforeach
                    </flux:select>

                    @if ($this->from !== '' || $this->to !== '')
                        <flux:button size="sm" variant="ghost" wire:click="useLatestVersions" data-test="latest-versions">{{ __('Latest two versions') }}</flux:button>
                    @endif
                </div>
            @endif
        </div>

        @switch($comparison['state'])
            @case('no-backup')
                <flux:text data-test="no-backup">{{ __('This account has not been backed up yet.') }}</flux:text>
                @break

            @case('single-version')
                <flux:text data-test="single-version">{{ __('This account has only one version so far, so there is nothing to compare yet. A second version appears the first time its list changes.') }}</flux:text>
                @break

            @case('incomplete')
                <flux:text data-test="incomplete">{{ __('Choose both snapshots to compare, or go back to the latest two versions.') }}</flux:text>
                @break

            @case('unknown')
                <flux:text data-test="unknown">{{ __('One of the chosen snapshots is not kept for this account. Choose again from the lists.') }}</flux:text>
                @break

            @case('same')
                <flux:text data-test="same">{{ __('Choose two different snapshots to compare.') }}</flux:text>
                @break

            @case('error')
                <flux:callout variant="danger" icon="x-circle" :heading="__('These snapshots could not be compared.')" data-test="comparison-error">
                    <flux:callout.text>{{ $comparison['message'] }}</flux:callout.text>
                </flux:callout>
                @break

            @case('ready')
                <div class="mb-6 space-y-1" data-test="direction">
                    <flux:heading size="lg">
                        {{ __('Version :from to version :to', ['from' => $comparison['from'], 'to' => $comparison['to']]) }}
                    </flux:heading>
                    <flux:text size="sm">
                        <x-local-time :at="$comparison['fromAt']" /> → <x-local-time :at="$comparison['toAt']" />
                    </flux:text>
                    <flux:text size="sm">
                        {{ __('Added means only in version :to. Removed means only in version :from.', ['from' => $comparison['from'], 'to' => $comparison['to']]) }}
                    </flux:text>
                    @if ($comparison['from'] > $comparison['to'])
                        <flux:text size="sm" data-test="backwards-note">{{ __('This compares backwards: version :from is newer than version :to.', ['from' => $comparison['from'], 'to' => $comparison['to']]) }}</flux:text>
                    @endif
                    <flux:text size="sm" data-test="source">
                        {{ $comparison['source'] === 'archive'
                            ? __('Read from the snapshot files.')
                            : __('Read from the working versions in the database.') }}
                    </flux:text>
                </div>

                <x-list-changes :changes="$comparison['changes']" />
                @break
        @endswitch
    @endif
</section>
