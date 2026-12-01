<?php

use App\Backup\BackupInProgressException;
use App\Backup\SnapshotPruner;
use App\Backup\SnapshotReader;
use App\Livewire\Concerns\ChoosesList;
use App\Models\Connection;
use App\Models\Snapshot;
use Flux\Flux;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Number;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

new #[Title('Snapshots')] class extends Component {
    use ChoosesList, WithPagination;

    /**
     * How many snapshots a page lists.
     */
    private const PER_PAGE = 25;

    /**
     * The UUID of the connection whose snapshots are listed. Empty means the first one.
     */
    #[Url(as: 'connection', except: '')]
    public string $connection = '';

    /**
     * The version number of a snapshot to point out, as when following a link from the history.
     */
    #[Url(except: '')]
    public string $version = '';

    /**
     * Settle on the connection and the list being shown and, when a version is pointed out, on the page that lists it.
     */
    public function mount(): void
    {
        $this->connection = $this->selected?->uuid ?? '';
        $this->mediaType = $this->selectedList?->media_type->value ?? '';

        if ($this->selected !== null && ctype_digit($this->version)) {
            $newer = Snapshot::query()
                ->where('connection_id', $this->selected->id)
                ->where('media_type', $this->selectedType)
                ->where('version_number', '>', (int) $this->version)
                ->count();

            $this->setPage(intdiv($newer, self::PER_PAGE) + 1);
        }
    }

    /**
     * Get every connection, since each keeps its snapshots after it is disconnected.
     *
     * @return Collection<int, Connection>
     */
    #[Computed]
    public function connections(): Collection
    {
        return Connection::query()->with(['lists.currentVersion', 'lists.previousVersion'])->orderBy('provider')->orderBy('username')->get();
    }

    /**
     * Get the connection whose snapshots are listed: the one chosen, or the first when none or an unknown one was chosen.
     */
    #[Computed]
    public function selected(): ?Connection
    {
        return $this->connections->firstWhere('uuid', $this->connection) ?? $this->connections->first();
    }

    /**
     * Get the selected list's snapshots, newest version first.
     *
     * @return LengthAwarePaginator<int, Snapshot>
     */
    #[Computed]
    public function snapshots(): LengthAwarePaginator
    {
        if ($this->selected === null) {
            return new LengthAwarePaginator([], 0, self::PER_PAGE);
        }

        return Snapshot::query()
            ->where('connection_id', $this->selected->id)
            ->where('media_type', $this->selectedType)
            ->orderByDesc('version_number')
            ->paginate(self::PER_PAGE);
    }

    /**
     * Get whether each listed snapshot's file is still in the archive, by snapshot ID.
     *
     * @return array<int, bool>
     */
    #[Computed]
    public function fileIsPresent(): array
    {
        $reader = app(SnapshotReader::class);

        return $this->snapshots->mapWithKeys(fn (Snapshot $snapshot): array => [$snapshot->id => $reader->exists($snapshot)])->all();
    }

    /**
     * Get how many of the selected list's snapshots the connection's retention would delete now.
     */
    #[Computed]
    public function expiredCount(): int
    {
        return $this->selected === null ? 0 : app(SnapshotPruner::class)->expired($this->selected, $this->selectedType)->count();
    }

    /**
     * Get the name of the working version a snapshot is, or null when it is only archived.
     */
    public function workingVersion(Snapshot $snapshot): ?string
    {
        return match ($snapshot->version_number) {
            $this->selectedList?->currentVersion?->version_number => __('Current'),
            $this->selectedList?->previousVersion?->version_number => __('Previous'),
            default => null,
        };
    }

    /**
     * Get the question asked before a snapshot is deleted, which says more when it is a working version.
     */
    public function deleteConfirmation(Snapshot $snapshot): string
    {
        $note = match ($this->workingVersion($snapshot)) {
            __('Current') => ' '.__('It is the current version: its list stays available in the app, but the archived file is gone for good.'),
            __('Previous') => ' '.__('It is the previous version: its list stays available in the app, but the archived file is gone for good.'),
            default => '',
        };

        return __('Delete version :version? Its file is removed permanently. The synchronization history keeps its record.', ['version' => $snapshot->version_number]).$note;
    }

    /**
     * Get a snapshot's size as short text.
     */
    public function size(Snapshot $snapshot): string
    {
        return Number::fileSize($snapshot->size_bytes, precision: 1);
    }

    /**
     * Delete one snapshot of the selected connection: its index row and its file.
     *
     * The snapshot is looked up among the selected connection's own, so a UUID of another account's finds nothing.
     */
    public function deleteSnapshot(string $snapshot, SnapshotPruner $pruner): void
    {
        $target = $this->selected === null
            ? null
            : Snapshot::query()->where('connection_id', $this->selected->id)->where('uuid', $snapshot)->first();

        if ($target === null) {
            Flux::toast(text: __('That snapshot no longer exists.'), variant: 'danger');

            return;
        }

        try {
            $pruner->delete($target);
        } catch (BackupInProgressException $exception) {
            Flux::toast(text: $exception->getMessage(), variant: 'warning');

            return;
        }

        $this->afterDeletion();

        Flux::toast(text: __('Deleted version :version.', ['version' => $target->version_number]), variant: 'success');
    }

    /**
     * Delete the snapshots of the selected list that the connection's retention no longer keeps.
     */
    public function applyRetention(SnapshotPruner $pruner): void
    {
        if ($this->selected === null) {
            return;
        }

        try {
            $deleted = $pruner->prune($this->selected, $this->selectedType);
        } catch (BackupInProgressException $exception) {
            Flux::toast(text: $exception->getMessage(), variant: 'warning');

            return;
        }

        $this->afterDeletion();

        Flux::toast(text: trans_choice('Deleted :count snapshot.|Deleted :count snapshots.', $deleted), variant: 'success');
    }

    /**
     * Refresh what is listed after snapshots were deleted, stepping back if the page they were on is now empty.
     */
    private function afterDeletion(): void
    {
        unset($this->snapshots, $this->fileIsPresent, $this->expiredCount);

        if ($this->snapshots->isEmpty() && $this->getPage() > 1) {
            $this->previousPage();

            unset($this->snapshots, $this->fileIsPresent);
        }
    }

    /**
     * Go back to the first page, and to the first list, when another connection is chosen.
     */
    public function updatedConnection(): void
    {
        $this->version = '';
        $this->mediaType = '';
        $this->resetPage();
    }

    /**
     * Go back to the first page when another list is chosen.
     */
    public function updatedMediaType(): void
    {
        $this->version = '';
        $this->resetPage();
    }
}; ?>

<section class="w-full">
    <x-page-heading :title="__('Snapshots')" :subtitle="__('Historical backup snapshots and comparisons.')" />

    @if ($this->connections->isEmpty())
        <div class="space-y-3">
            <flux:text>{{ __('No accounts are connected yet, so there are no snapshots.') }}</flux:text>
            <flux:button size="sm" variant="primary" icon="plus" :href="route('connections.index')" wire:navigate>{{ __('Add a connection') }}</flux:button>
        </div>
    @else
        <div class="mb-4 flex flex-wrap items-center gap-3">
            @if ($this->connections->count() > 1)
                <x-connection-select wire:model.live="connection" :connections="$this->connections" class="sm:max-w-56" :aria-label="__('Account')" data-test="connection-filter" />
            @endif

            <flux:text size="sm">
                <span class="font-medium text-zinc-700 dark:text-zinc-200">{{ $this->selected->display_name ?? $this->selected->username }}</span>
                @if ($this->lists->count() > 1)
                    · {{ $this->selectedType->label() }}
                @endif
                · {{ trans_choice(':count snapshot|:count snapshots', $this->snapshots->total()) }}
            </flux:text>

            <flux:text size="sm" data-test="retention">· {{ $this->selected->retentionSummary() }}</flux:text>

            @if ($this->expiredCount > 0)
                <flux:button size="sm" icon="trash" wire:click="applyRetention" wire:confirm="{{ __('Delete the snapshots that fall outside this account\'s retention? Their files are removed permanently. The latest two versions are always kept.') }}" data-test="apply-retention">{{ trans_choice('Delete :count expired snapshot|Delete :count expired snapshots', $this->expiredCount) }}</flux:button>
            @endif

            @if ($this->selectedList?->previousVersion)
                <flux:button size="sm" icon="arrows-right-left" :href="route('snapshots.compare', ['connection' => $this->selected->uuid, 'list' => $this->selectedType->value])" wire:navigate data-test="compare-latest">{{ __('Compare the latest two versions') }}</flux:button>
            @endif
        </div>

        @if ($this->lists->count() > 1)
            <x-list-switcher :lists="$this->lists" :selected="$this->selectedList" class="mb-4" />
        @endif

        @if ($this->snapshots->isEmpty())
            <flux:text data-test="no-snapshots">{{ __('No snapshots have been created for this account yet.') }}</flux:text>
        @else
            <flux:table data-test="snapshots">
                <flux:table.columns>
                    <flux:table.column>{{ __('Version') }}</flux:table.column>
                    <flux:table.column>{{ __('Created') }}</flux:table.column>
                    <flux:table.column>{{ __('Entries') }}</flux:table.column>
                    <flux:table.column>{{ __('Changes') }}</flux:table.column>
                    <flux:table.column>{{ __('Size') }}</flux:table.column>
                    <flux:table.column></flux:table.column>
                </flux:table.columns>
                <flux:table.rows>
                    @foreach ($this->snapshots as $snapshot)
                        <flux:table.row wire:key="snapshot-{{ $snapshot->id }}" class="{{ (string) $snapshot->version_number === $this->version ? 'bg-zinc-50 dark:bg-white/5' : '' }}" data-test="snapshot-{{ $snapshot->version_number }}">
                            <flux:table.cell>
                                <span class="font-medium text-zinc-900 dark:text-white">{{ __('Version :version', ['version' => $snapshot->version_number]) }}</span>
                                @if ($label = $this->workingVersion($snapshot))
                                    <flux:badge size="sm" class="ms-2">{{ $label }}</flux:badge>
                                @endif
                            </flux:table.cell>
                            <flux:table.cell><x-local-time :at="$snapshot->created_at" /></flux:table.cell>
                            <flux:table.cell class="tabular-nums">{{ number_format($snapshot->entry_count) }}</flux:table.cell>
                            <flux:table.cell>
                                <x-change-counts :added="$snapshot->change_summary['added'] ?? 0" :removed="$snapshot->change_summary['removed'] ?? 0" :updated="$snapshot->change_summary['updated'] ?? 0" />
                            </flux:table.cell>
                            <flux:table.cell class="tabular-nums">{{ $this->size($snapshot) }}</flux:table.cell>
                            <flux:table.cell align="end">
                                <div class="flex items-center justify-end gap-2">
                                    @if ($this->fileIsPresent[$snapshot->id])
                                        <flux:button size="sm" icon="arrow-down-tray" :href="route('snapshots.download', $snapshot)" data-test="download-archive-{{ $snapshot->version_number }}">.json.gz</flux:button>
                                        <flux:button size="sm" icon="arrow-down-tray" :href="route('snapshots.download.json', $snapshot)" data-test="download-json-{{ $snapshot->version_number }}">.json</flux:button>
                                    @else
                                        <flux:badge size="sm" color="red" data-test="file-missing-{{ $snapshot->version_number }}">{{ __('File missing') }}</flux:badge>
                                    @endif

                                    <flux:button size="sm" variant="ghost" icon="trash" :aria-label="__('Delete version :version', ['version' => $snapshot->version_number])" wire:click="deleteSnapshot(@js($snapshot->uuid))" wire:confirm="{{ $this->deleteConfirmation($snapshot) }}" data-test="delete-{{ $snapshot->version_number }}" />
                                </div>
                            </flux:table.cell>
                        </flux:table.row>
                    @endforeach
                </flux:table.rows>
            </flux:table>

            <div class="mt-4">
                <flux:pagination :paginator="$this->snapshots" />
            </div>
        @endif
    @endif
</section>
