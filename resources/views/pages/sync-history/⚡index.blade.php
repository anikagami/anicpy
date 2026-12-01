<?php

use App\Enums\BackupRunStatus;
use App\Models\BackupRun;
use App\Models\Connection;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

new #[Title('Synchronization history')] class extends Component {
    use WithPagination;

    /**
     * How many attempts a page lists.
     */
    private const PER_PAGE = 25;

    /**
     * The UUID of the connection to show the history of. Empty means every connection.
     */
    #[Url(as: 'connection', except: '')]
    public string $connection = '';

    #[Url(except: '')]
    public string $status = '';

    /**
     * Get every connection, which is what the history can be narrowed to.
     *
     * @return Collection<int, Connection>
     */
    #[Computed]
    public function connections(): Collection
    {
        return Connection::query()->orderBy('provider')->orderBy('username')->get();
    }

    /**
     * Get the synchronization attempts, newest first, narrowed to the chosen connection and status.
     *
     * A connection that does not exist, or a status that is not one, narrows nothing.
     *
     * @return LengthAwarePaginator<int, BackupRun>
     */
    #[Computed]
    public function runs(): LengthAwarePaginator
    {
        return BackupRun::query()
            ->with(['connection.lists', 'snapshot'])
            ->when($this->connections->firstWhere('uuid', $this->connection), fn ($query, Connection $connection) => $query->where('connection_id', $connection->id))
            ->when(BackupRunStatus::tryFrom($this->status), fn ($query, BackupRunStatus $status) => $query->where('status', $status))
            ->latest('started_at')
            ->latest('id')
            ->paginate(self::PER_PAGE);
    }

    /**
     * Go back to the first page when the history is narrowed or widened.
     */
    public function updated(string $property): void
    {
        if (in_array($property, ['connection', 'status'], true)) {
            $this->resetPage();
        }
    }
}; ?>

<section class="w-full" wire:poll.15s>
    <x-page-heading :title="__('Synchronization history')" :subtitle="__('Every backup attempt, with its outcome and changes.')" />

    @if ($this->connections->isNotEmpty())
        <div class="mb-4 flex flex-wrap items-center gap-3">
            @if ($this->connections->count() > 1)
                <x-connection-select wire:model.live="connection" :connections="$this->connections" :all="__('All accounts')" class="sm:max-w-56" :aria-label="__('Account')" data-test="connection-filter" />
            @endif

            <flux:select wire:model.live="status" class="sm:max-w-44" :aria-label="__('Status')" data-test="status-filter">
                <flux:select.option value="">{{ __('Any status') }}</flux:select.option>
                @foreach (BackupRunStatus::cases() as $option)
                    <flux:select.option :value="$option->value">{{ $option->label() }}</flux:select.option>
                @endforeach
            </flux:select>
        </div>
    @endif

    @if ($this->runs->isEmpty())
        <flux:text data-test="no-runs">{{ $this->connection !== '' || $this->status !== '' ? __('No synchronizations match.') : __('No synchronizations have run yet.') }}</flux:text>
    @else
        <flux:table data-test="runs">
            <flux:table.columns>
                <flux:table.column>{{ __('Account') }}</flux:table.column>
                <flux:table.column>{{ __('Trigger') }}</flux:table.column>
                <flux:table.column>{{ __('Started') }}</flux:table.column>
                <flux:table.column>{{ __('Duration') }}</flux:table.column>
                <flux:table.column>{{ __('Status') }}</flux:table.column>
                <flux:table.column>{{ __('Changes') }}</flux:table.column>
                <flux:table.column>{{ __('Snapshot') }}</flux:table.column>
            </flux:table.columns>
            <flux:table.rows>
                @foreach ($this->runs as $run)
                    <flux:table.row wire:key="run-{{ $run->id }}">
                        <flux:table.cell class="max-w-56">
                            <x-connection-label :connection="$run->connection" />

                            @if ($run->connection->lists->count() > 1)
                                <flux:badge size="sm" class="mt-1" data-test="run-list">{{ $run->media_type->label() }}</flux:badge>
                            @endif
                        </flux:table.cell>
                        <flux:table.cell>{{ $run->trigger->label() }}</flux:table.cell>
                        <flux:table.cell>
                            <div><x-local-time :at="$run->started_at" /></div>
                            <flux:text size="sm">
                                @if ($run->finished_at)
                                    {{ __('Finished') }} <x-local-time :at="$run->finished_at" />
                                @else
                                    {{ __('Not finished') }}
                                @endif
                            </flux:text>
                        </flux:table.cell>
                        <flux:table.cell class="tabular-nums">
                            @if ($run->durationForHumans())
                                {{ $run->durationForHumans() }}
                            @else
                                <span class="text-zinc-400 dark:text-zinc-500">—</span>
                            @endif
                        </flux:table.cell>
                        <flux:table.cell class="max-w-xs whitespace-normal">
                            <flux:badge size="sm" :color="$run->status->color()">{{ $run->status->label() }}</flux:badge>
                            @if ($run->error)
                                <flux:text size="sm" class="mt-1 text-red-600 dark:text-red-400" data-test="run-error">{{ $run->error }}</flux:text>
                            @endif
                        </flux:table.cell>
                        <flux:table.cell><x-run-changes :run="$run" /></flux:table.cell>
                        <flux:table.cell>
                            @if ($run->snapshot)
                                <flux:link :href="route('snapshots.index', ['connection' => $run->connection->uuid, 'list' => $run->snapshot->media_type->value, 'version' => $run->snapshot->version_number])" wire:navigate data-test="snapshot-link">{{ __('Version :version', ['version' => $run->snapshot->version_number]) }}</flux:link>
                            @else
                                <span class="text-zinc-400 dark:text-zinc-500">—</span>
                            @endif
                        </flux:table.cell>
                    </flux:table.row>
                @endforeach
            </flux:table.rows>
        </flux:table>

        <div class="mt-4">
            <flux:pagination :paginator="$this->runs" />
        </div>
    @endif
</section>
