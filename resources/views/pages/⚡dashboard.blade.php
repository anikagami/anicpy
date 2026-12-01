<?php

use App\Backup\ConnectionHealth;
use App\Backup\SchedulerHeartbeat;
use App\Enums\SchedulerStatus;
use App\Livewire\Concerns\QueuesManualBackups;
use App\Models\BackupRun;
use App\Models\Connection;
use App\Models\Snapshot;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Number;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Dashboard')] class extends Component {
    use QueuesManualBackups;

    /**
     * How many synchronization attempts the recent activity shows.
     */
    private const RECENT_RUNS = 8;

    /**
     * Get every connection that was not disconnected, with what its summary shows, labeled by provider and username.
     *
     * An account the administrator disconnected is left out of the dashboard, while one that needs to be
     * reauthorized stays because it needs attention. Its stored backups remain under Connections and the snapshots.
     *
     * @return Collection<int, Connection>
     */
    #[Computed]
    public function connections(): Collection
    {
        return Connection::query()
            ->notDisconnected()
            ->with(['lists.currentVersion', 'latestRuns'])
            ->orderBy('provider')
            ->orderBy('username')
            ->get();
    }

    /**
     * Get how well a connection is backing up.
     */
    public function health(Connection $connection): ConnectionHealth
    {
        return ConnectionHealth::of($connection);
    }

    /**
     * Get the totals across every connection, from what is stored locally.
     *
     * @return array{accounts: int, attention: int, snapshots: int, storage: string}
     */
    #[Computed]
    public function totals(): array
    {
        return [
            'accounts' => $this->connections->count(),
            'attention' => $this->connections->filter(fn (Connection $connection): bool => $this->health($connection)->needsAttention)->count(),
            'snapshots' => Snapshot::query()->count(),
            'storage' => Number::fileSize((int) Snapshot::query()->sum('size_bytes'), precision: 1),
        ];
    }

    /**
     * Get whether the scheduler is running, which is what queues every scheduled backup.
     */
    #[Computed]
    public function scheduler(): SchedulerStatus
    {
        $heartbeat = app(SchedulerHeartbeat::class);
        $heartbeat->observe();

        return $heartbeat->status();
    }

    /**
     * Get when the scheduler last reported in, or null when it has not yet.
     */
    #[Computed]
    public function schedulerLastBeatAt(): ?CarbonImmutable
    {
        return app(SchedulerHeartbeat::class)->lastBeatAt();
    }

    /**
     * Get the latest synchronization attempts of every connection, disconnected ones included, newest first.
     *
     * @return Collection<int, BackupRun>
     */
    #[Computed]
    public function recentRuns(): Collection
    {
        return BackupRun::query()
            ->with('connection.lists')
            ->latest('started_at')
            ->latest('id')
            ->limit(self::RECENT_RUNS)
            ->get();
    }
}; ?>

<section class="w-full space-y-8" wire:poll.30s>
    <x-page-heading :title="__('Dashboard')" :subtitle="__('The state of every backed-up account.')" />

    <div class="grid grid-cols-2 gap-4 lg:grid-cols-4">
        <x-stat
            :label="__('Accounts')"
            :value="$this->totals['accounts']"
            :hint="$this->totals['attention'] > 0 ? trans_choice(':count needs attention|:count need attention', $this->totals['attention']) : null"
            data-test="stat-accounts"
        />
        <x-stat :label="__('Snapshots')" :value="number_format($this->totals['snapshots'])" data-test="stat-snapshots" />
        <x-stat :label="__('Storage used')" :value="$this->totals['storage']" :hint="__('By snapshot files')" data-test="stat-storage" />
        <x-stat
            label="anicpy"
            :info="__('The status updates every minute.')"
            class="cursor-pointer hover:bg-zinc-50 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-accent dark:hover:bg-white/15"
            role="button"
            tabindex="0"
            aria-haspopup="dialog"
            x-data
            x-on:click="$dispatch('modal-show', { name: 'anicpy-status' })"
            x-on:keydown.enter.prevent="$dispatch('modal-show', { name: 'anicpy-status' })"
            x-on:keydown.space.prevent="$dispatch('modal-show', { name: 'anicpy-status' })"
            data-test="stat-scheduler"
        >
            <flux:badge :color="$this->scheduler->color()" data-test="scheduler-status">{{ $this->scheduler->label() }}</flux:badge>
        </x-stat>
    </div>

    <div class="space-y-3">
        <div class="flex items-center justify-between gap-3">
            <flux:heading size="lg">{{ __('Accounts') }}</flux:heading>
            <flux:button size="sm" icon="link" :href="route('connections.index')" wire:navigate>{{ __('Manage connections') }}</flux:button>
        </div>

        @forelse ($this->connections as $connection)
            @php
                $health = $this->health($connection);
            @endphp

            <flux:card size="sm" class="space-y-3" wire:key="connection-{{ $connection->uuid }}" data-test="connection-summary">
                <div class="flex flex-wrap items-center gap-x-3 gap-y-2">
                    <x-connection-label :connection="$connection" />
                    <flux:badge size="sm" :color="$health->color" data-test="connection-health">{{ $health->label }}</flux:badge>

                    <div class="ml-auto flex items-center gap-2">
                        @php
                            $browsable = $connection->lists->whereNotNull('current_version_id');
                        @endphp
                        @foreach ($browsable as $list)
                            <flux:button size="sm" icon="list-bullet" :href="route($list->media_type->listRoute(), ['connection' => $connection->uuid])" wire:navigate wire:key="browse-{{ $connection->uuid }}-{{ $list->media_type->value }}" data-test="browse-{{ $connection->uuid }}-{{ $list->media_type->value }}">{{ $browsable->count() > 1 ? $list->media_type->listLabel() : __('Browse list') }}</flux:button>
                        @endforeach

                        @if ($connection->isConnected())
                            <flux:button size="sm" icon="arrow-path" wire:click="backUp(@js($connection->uuid))" data-test="back-up-{{ $connection->uuid }}">{{ __('Back up now') }}</flux:button>
                        @else
                            <flux:button size="sm" variant="primary" icon="link" :href="route('connections.index')" wire:navigate>{{ __('Reconnect') }}</flux:button>
                        @endif
                    </div>
                </div>

                @if ($health->detail)
                    <flux:text size="sm" data-test="connection-health-detail">{{ $health->detail }}</flux:text>
                @endif

                <dl class="grid grid-cols-2 gap-x-4 gap-y-2 text-sm md:grid-cols-4">
                    <div>
                        <dt class="text-zinc-500 dark:text-zinc-400">{{ __('Last sync') }}</dt>
                        <dd><x-local-time :at="$connection->last_synced_at" relative /></dd>
                    </div>
                    <div>
                        <dt class="text-zinc-500 dark:text-zinc-400">{{ __('Last change') }}</dt>
                        <dd><x-local-time :at="$connection->last_changed_at" relative /></dd>
                    </div>
                    <div>
                        <dt class="text-zinc-500 dark:text-zinc-400">{{ __('Next backup') }}</dt>
                        <dd>
                            @if (! $connection->isConnected())
                                <span class="text-zinc-400 dark:text-zinc-500">{{ __('Paused') }}</span>
                            @elseif ($connection->next_backup_at === null)
                                <span class="text-zinc-400 dark:text-zinc-500">{{ __('Manual only') }}</span>
                            @else
                                <x-local-time :at="$connection->next_backup_at" relative />
                            @endif
                        </dd>
                    </div>
                    <div>
                        <dt class="text-zinc-500 dark:text-zinc-400">{{ __('Latest version') }}</dt>
                        <dd>
                            @php
                                $backedUp = $connection->lists->where('enabled', true);
                            @endphp

                            @foreach ($backedUp as $list)
                                <div wire:key="latest-{{ $connection->uuid }}-{{ $list->media_type->value }}" data-test="latest-version-{{ $list->media_type->value }}">
                                    @if ($backedUp->count() > 1)
                                        <span class="text-zinc-500 dark:text-zinc-400">{{ $list->media_type->label() }}</span>
                                    @endif

                                    @if ($list->currentVersion)
                                        v{{ $list->currentVersion->version_number }} · {{ trans_choice(':count entry|:count entries', $list->currentVersion->entry_count) }}
                                    @else
                                        <span class="text-zinc-400 dark:text-zinc-500">—</span>
                                    @endif
                                </div>
                            @endforeach
                        </dd>
                    </div>
                </dl>
            </flux:card>
        @empty
            <flux:card class="space-y-3" data-test="no-connections">
                <flux:text>{{ __('No accounts are connected yet. Connect one to start backing up its list.') }}</flux:text>
                <div>
                    <flux:button size="sm" variant="primary" icon="plus" :href="route('connections.index')" wire:navigate>{{ __('Add a connection') }}</flux:button>
                </div>
            </flux:card>
        @endforelse
    </div>

    <div class="space-y-3">
        <div class="flex items-center justify-between gap-3">
            <flux:heading size="lg">{{ __('Recent activity') }}</flux:heading>
            <flux:button size="sm" variant="ghost" icon-trailing="arrow-right" :href="route('sync-history.index')" wire:navigate>{{ __('All activity') }}</flux:button>
        </div>

        @if ($this->recentRuns->isEmpty())
            <flux:text data-test="no-activity">{{ __('No synchronizations have run yet.') }}</flux:text>
        @else
            <ul class="divide-y divide-zinc-200 rounded-xl border border-zinc-200 dark:divide-zinc-700 dark:border-zinc-700" data-test="recent-activity">
                @foreach ($this->recentRuns as $run)
                    <li class="flex items-center justify-between gap-4 px-4 py-3" wire:key="run-{{ $run->id }}">
                        <div class="min-w-0">
                            <x-connection-label :connection="$run->connection" />
                            <flux:text size="sm">@if ($run->connection->lists->count() > 1)<span data-test="run-list">{{ $run->media_type->label() }}</span> · @endif{{ $run->trigger->label() }} · <x-local-time :at="$run->started_at" relative /></flux:text>
                            @if ($run->error)
                                <flux:text size="sm" class="mt-1 text-red-600 dark:text-red-400">{{ $run->error }}</flux:text>
                            @endif
                        </div>
                        <div class="flex shrink-0 items-center gap-4 text-sm">
                            <x-run-changes :run="$run" />
                            <flux:badge size="sm" :color="$run->status->color()">{{ $run->status->label() }}</flux:badge>
                        </div>
                    </li>
                @endforeach
            </ul>
        @endif
    </div>

    <flux:modal name="anicpy-status" class="w-full max-w-md" data-test="anicpy-status-modal">
        <div class="space-y-6">
            <div>
                <flux:heading size="lg">{{ __('anicpy status') }}</flux:heading>
                <flux:text class="mt-1">{{ __('anicpy queues every scheduled backup. It reports in every minute, and this status updates with it.') }}</flux:text>
                <flux:text size="sm" class="mt-2">{{ __('Last report:') }} <x-local-time :at="$this->schedulerLastBeatAt" relative /></flux:text>
            </div>

            <ul class="space-y-4">
                @foreach (SchedulerStatus::cases() as $status)
                    <li class="space-y-1" data-test="anicpy-status-{{ $status->value }}">
                        <div class="flex items-center gap-2">
                            <flux:badge :color="$status->color()">{{ $status->label() }}</flux:badge>

                            @if ($status === $this->scheduler)
                                <flux:text size="sm" data-test="anicpy-status-current">{{ __('Current') }}</flux:text>
                            @endif
                        </div>

                        <flux:text size="sm">{{ $status->description() }}</flux:text>
                    </li>
                @endforeach
            </ul>
        </div>
    </flux:modal>
</section>
