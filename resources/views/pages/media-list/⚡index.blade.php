<?php

use App\Backup\DisplaySettings;
use App\Backup\FieldValueFormatter;
use App\Backup\ListSelection;
use App\Enums\ListView;
use App\Enums\MediaType;
use App\Integrations\Contracts\EntryFormat;
use App\Integrations\Enums\ListField;
use App\Integrations\ProviderRegistry;
use App\Models\Connection;
use App\Models\ConnectionList;
use App\Models\ListEntry;
use Carbon\CarbonImmutable;
use Flux\Flux;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Browses the current backed-up list of one kind, the anime list or the manga list, which the route chooses. What
 * differs between the kinds, such as what progress counts and what a status is called, comes from the kind (see
 * MediaType) and from the provider's format of it, so a provider that supplies another kind of list needs no change here.
 */
new class extends Component {
    use WithPagination;

    /**
     * The kind of list being browsed. The route sets it and the browser cannot change it.
     */
    #[Locked]
    public MediaType $mediaType = MediaType::Anime;

    /**
     * The UUID of the connection being browsed. Empty means the first one.
     */
    #[Url(as: 'connection', except: '')]
    public string $connection = '';

    #[Url(as: 'q', except: '')]
    public string $search = '';

    #[Url(except: '')]
    public string $status = '';

    #[Url(except: 'title')]
    public string $sortBy = 'title';

    #[Url(except: 'asc')]
    public string $sortDirection = 'asc';

    /**
     * The entry whose details are open. The browser cannot change it to reach an entry outside the current list.
     */
    #[Locked]
    public ?int $viewing = null;

    /**
     * Settle on the kind of list and the connection being browsed, so that the selector always shows the list that is
     * listed.
     *
     * @param  string  $type  The kind of list, as the route gives it.
     */
    public function mount(string $type = 'anime'): void
    {
        $this->mediaType = MediaType::tryFrom($type) ?? abort(404);
        $this->connection = $this->selected?->uuid ?? '';
    }

    /**
     * Get the title of the page, which names the kind of list.
     */
    public function render(): mixed
    {
        return $this->view()->title($this->mediaType->listLabel());
    }

    /**
     * Get every connection that has a list of this kind to browse, or whose provider supplies one, whether or not it is
     * still authorized. A connection whose provider never supplies the kind has nothing to browse and is left out.
     *
     * @return Collection<int, Connection>
     */
    #[Computed]
    public function connections(): Collection
    {
        $selection = app(ListSelection::class);

        return Connection::query()->with('lists.currentVersion')->orderBy('provider')->orderBy('username')->get()
            ->filter(fn (Connection $connection): bool => $connection->findList($this->mediaType)?->current_version_id !== null
                || in_array($this->mediaType, $selection->available($connection), true))
            ->values();
    }

    /**
     * Determine whether any account is connected at all, whatever its provider supplies.
     */
    #[Computed]
    public function hasConnections(): bool
    {
        return Connection::query()->exists();
    }

    /**
     * Get the names of the providers that supply this kind of list.
     *
     * @return list<string>
     */
    #[Computed]
    public function supplyingProviders(): array
    {
        $registry = app(ProviderRegistry::class);

        return collect($registry->identifiers())
            ->filter(fn (string $identifier): bool => in_array($this->mediaType, $registry->mediaTypes($identifier), true))
            ->map($registry->displayName(...))
            ->values()
            ->all();
    }

    /**
     * Get the connection being browsed: the one chosen, or the first when none or an unknown one was chosen.
     */
    #[Computed]
    public function selected(): ?Connection
    {
        return $this->connections->firstWhere('uuid', $this->connection) ?? $this->connections->first();
    }

    /**
     * Get the selected connection's list of this kind, or null when it never had one.
     */
    #[Computed]
    public function selectedList(): ?ConnectionList
    {
        return $this->selected?->findList($this->mediaType);
    }

    /**
     * Get the shape of the selected provider's entries of this kind, which says where in an entry each field is.
     *
     * A provider that is no longer registered, or that no longer supplies the kind of list, cannot say, so its entries
     * are shown as stored (see `mediaDetails()`).
     */
    #[Computed]
    public function format(): ?EntryFormat
    {
        $registry = app(ProviderRegistry::class);
        $provider = $this->selected?->provider;

        return $provider !== null && $registry->has($provider) && $registry->capabilities($provider)->supportsMediaType($this->mediaType)
            ? $registry->entryFormat($provider, $this->mediaType)
            : null;
    }

    /**
     * Get which personal fields the selected provider supplies, so that nothing it never provides is shown.
     *
     * @return array<string, bool>
     */
    #[Computed]
    public function supported(): array
    {
        $registry = app(ProviderRegistry::class);
        $capabilities = $this->format === null ? null : $registry->capabilities($this->selected->provider);

        return Arr::mapWithKeys(ListField::cases(), fn (ListField $field): array => [
            $field->value => $capabilities !== null && $capabilities->supportsListField($field) && $this->format->path($field) !== null,
        ]);
    }

    /**
     * Get what progress through an entry counts in this kind of list, by column, leaving out what the provider does not
     * supply.
     *
     * @return array<string, array{label: string, unit: string, done: ListField, total: ListField}>
     */
    #[Computed]
    public function counts(): array
    {
        return array_filter($this->mediaType->progressCounts(), fn (array $count): bool => $this->supported[$count['done']->value]);
    }

    /**
     * Get the columns the list can be sorted by, mapped to the list field that orders them. The title is every entry's own.
     *
     * @return array<string, ListField|null>
     */
    private function sortable(): array
    {
        return [
            'title' => null,
            'status' => ListField::Status,
            ...Arr::map($this->mediaType->progressCounts(), fn (array $count): ListField => $count['done']),
            'score' => ListField::Score,
        ];
    }

    /**
     * Get the columns that are ordered as numbers, because the provider's record holds them as numbers or as numeric text.
     *
     * @return list<string>
     */
    private function numeric(): array
    {
        return [...array_keys($this->mediaType->progressCounts()), 'score'];
    }

    /**
     * Get where the selected provider keeps a list field in its entries, or null when it does not supply it.
     */
    public function path(ListField $field): ?string
    {
        return $this->supported[$field->value] ? $this->format->path($field) : null;
    }

    /**
     * Get the value an entry holds for a list field, or null when the provider does not supply it or the entry has none.
     */
    public function value(ListEntry $entry, ListField $field): mixed
    {
        $path = $this->path($field);

        return $path === null ? null : $entry->field($path);
    }

    /**
     * Get the entries of the selected connection's current version that match the search and the status: a page of
     * them, or all of them when the administrator chose to show the full list.
     *
     * Everything comes from SQLite, so the list can be browsed while the account is disconnected or the provider
     * is unreachable.
     *
     * @return LengthAwarePaginator<int, ListEntry>|Collection<int, ListEntry>
     */
    #[Computed]
    public function entries(): LengthAwarePaginator|Collection
    {
        $versionId = $this->selectedList?->current_version_id;

        if ($versionId === null) {
            return new LengthAwarePaginator([], 0, ListView::PAGE_SIZE);
        }

        $direction = $this->sortDirection === 'desc' ? 'desc' : 'asc';
        $statusPath = $this->path(ListField::Status);
        $notesPath = $this->path(ListField::Notes);
        $sortField = $this->sortable()[$this->sortBy] ?? null;
        $sortPath = $sortField === null ? null : $this->path($sortField);

        $query = ListEntry::query()
            ->where('list_version_id', $versionId)
            ->when($this->status !== '' && $statusPath !== null,
                fn ($query) => $query->whereRaw('json_extract(data, ?) = ?', [$this->jsonPath($statusPath), $this->status]))
            ->when(trim($this->search) !== '', function ($query) use ($notesPath): void {
                $term = '%'.addcslashes(trim($this->search), '%_\\').'%';

                $query->where(function ($match) use ($term, $notesPath): void {
                    $match->whereRaw("title like ? escape '\\'", [$term]);

                    if ($notesPath !== null) {
                        $match->orWhereRaw("json_extract(data, ?) like ? escape '\\'", [$this->jsonPath($notesPath), $term]);
                    }
                });
            })
            ->when($sortPath === null,
                fn ($query) => $query->orderByRaw("title collate nocase {$direction}"),
                fn ($query) => $query
                    ->orderByRaw(in_array($this->sortBy, $this->numeric(), true) ? "cast(json_extract(data, ?) as real) {$direction}" : "json_extract(data, ?) {$direction}", [$this->jsonPath($sortPath)])
                    ->orderByRaw('title collate nocase asc'))
            ->orderBy('id');

        return app(DisplaySettings::class)->listView() === ListView::Full
            ? $query->get()
            : $query->paginate(ListView::PAGE_SIZE);
    }

    /**
     * Get how many entries of the current version have each status, for the filter.
     *
     * @return array<string, int>
     */
    #[Computed]
    public function statusCounts(): array
    {
        $versionId = $this->selectedList?->current_version_id;
        $path = $this->path(ListField::Status);

        if ($versionId === null || $path === null) {
            return [];
        }

        return ListEntry::query()
            ->where('list_version_id', $versionId)
            ->whereRaw('json_extract(data, ?) is not null', [$this->jsonPath($path)])
            ->selectRaw('json_extract(data, ?) as status, count(*) as total', [$this->jsonPath($path)])
            ->groupBy('status')
            ->orderBy('status')
            ->pluck('total', 'status')
            ->map(fn (mixed $total): int => (int) $total)
            ->all();
    }

    /**
     * Get the entry whose details are open, if it is still part of the list being browsed.
     */
    #[Computed]
    public function viewedEntry(): ?ListEntry
    {
        $versionId = $this->selectedList?->current_version_id;

        return $this->viewing === null || $versionId === null
            ? null
            : ListEntry::query()->where('list_version_id', $versionId)->find($this->viewing);
    }

    /**
     * Open the details of an entry of the list being browsed.
     */
    public function show(int $entry): void
    {
        $this->viewing = $entry;

        unset($this->viewedEntry);

        Flux::modal('entry-details')->show();
    }

    /**
     * Sort by a column, or reverse the order when it already is.
     */
    public function sort(string $column): void
    {
        if (! array_key_exists($column, $this->sortable())) {
            return;
        }

        $this->sortDirection = $this->sortBy === $column && $this->sortDirection === 'asc' ? 'desc' : 'asc';
        $this->sortBy = $column;

        $this->resetPage();
    }

    /**
     * Go back to the first page when what is listed changes.
     */
    public function updated(string $property): void
    {
        if (in_array($property, ['connection', 'search', 'status'], true)) {
            $this->resetPage();
        }

        if ($property === 'connection') {
            $this->status = '';
            $this->viewing = null;
        }
    }

    /**
     * Get how far an entry is as done over total, taken from the stored counts and never from episode numbers.
     *
     * @param  array{done: ListField, total: ListField}  $count  What is counted, from `counts()`.
     */
    public function progress(ListEntry $entry, array $count): string
    {
        return ($this->value($entry, $count['done']) ?? 0).' / '.($this->value($entry, $count['total']) ?? '?');
    }

    /**
     * Get a date as the provider wrote it, which may stop at the month or the year, as text to show.
     */
    public function dateLabel(mixed $date): string
    {
        if (! is_string($date)) {
            return '—';
        }

        return match (strlen($date)) {
            10 => CarbonImmutable::createFromFormat('!Y-m-d', $date, 'UTC')->format('M j, Y'),
            7 => CarbonImmutable::createFromFormat('!Y-m-d', "{$date}-01", 'UTC')->format('M Y'),
            default => $date,
        };
    }

    /**
     * Get the name to show for a status the provider uses.
     */
    public function statusLabel(string $status): string
    {
        return match (strtolower($status)) {
            'current' => $this->mediaType->currentStatusLabel(),
            'paused' => __('On hold'),
            'repeating' => $this->mediaType->repeatingStatusLabel(),
            default => str($status)->lower()->replace('_', ' ')->ucfirst()->toString(),
        };
    }

    /**
     * Get the badge color of a status.
     */
    public function statusColor(?string $status): string
    {
        return match (strtolower((string) $status)) {
            'watching', 'reading', 'current', 'repeating' => 'green',
            'planning' => 'amber',
            'on_hold', 'paused' => 'zinc',
            'dropped' => 'red',
            'completed' => 'blue',
            default => 'zinc',
        };
    }

    /**
     * Get the details of an entry that belong to the account besides its list fields, as labeled text. One the entry
     * has none of is left out.
     *
     * @return array<string, string>
     */
    public function personalDetails(ListEntry $entry): array
    {
        return $this->labeled($entry, $this->format?->personalDetails() ?? []);
    }

    /**
     * Get the details of the anime or manga itself that the entry holds, as labeled text. One the entry has none of is
     * left out. For a provider that is no longer registered, which cannot say what its fields are, it is every stored field.
     *
     * @return array<string, string>
     */
    public function mediaDetails(ListEntry $entry): array
    {
        if ($this->format !== null) {
            return $this->labeled($entry, $this->format->mediaDetails());
        }

        $formatter = app(FieldValueFormatter::class);

        return $this->labeled($entry, collect($entry->data)->mapWithKeys(fn (mixed $value, string $field): array => [$field => $formatter->label($field)])->all());
    }

    /**
     * Get the values an entry holds at the given paths as formatted text under their labels, leaving out the ones it
     * holds nothing for.
     *
     * @param  array<string, string>  $labels  The label to show, by path.
     * @return array<string, string>
     */
    private function labeled(ListEntry $entry, array $labels): array
    {
        $formatter = app(FieldValueFormatter::class);

        return collect($labels)
            ->map(fn (string $label, string $path): array => [$label, $entry->field($path)])
            ->reject(fn (array $detail): bool => $detail[1] === null || $detail[1] === [])
            ->mapWithKeys(fn (array $detail): array => [$detail[0] => $formatter->format($detail[1])])
            ->all();
    }

    /**
     * Get the path of a field as SQLite's JSON functions read it.
     */
    private function jsonPath(string $path): string
    {
        return '$.'.$path;
    }
}; ?>

<section class="w-full">
    <x-page-heading :title="$this->mediaType->listLabel()" :subtitle="__('Browse the current backed-up list for each account.')" />

    @if ($this->connections->isEmpty())
        <div class="space-y-3" data-test="no-accounts">
            @if ($this->hasConnections)
                <flux:text>{{ __('None of the connected accounts supplies a :list. Providers that do: :providers.', ['list' => str($this->mediaType->listLabel())->lower(), 'providers' => implode(', ', $this->supplyingProviders)]) }}</flux:text>
                <flux:button size="sm" variant="primary" icon="plus" :href="route('connections.index')" wire:navigate>{{ __('Manage connections') }}</flux:button>
            @else
                <flux:text>{{ __('No accounts are connected yet, so there is no list to browse.') }}</flux:text>
                <flux:button size="sm" variant="primary" icon="plus" :href="route('connections.index')" wire:navigate>{{ __('Add a connection') }}</flux:button>
            @endif
        </div>
    @else
        @php
            $selected = $this->selected;
            $selectedList = $this->selectedList;
            $supported = $this->supported;
        @endphp

        <div class="mb-4 flex flex-wrap items-center gap-3">
            @if ($this->connections->count() > 1)
                <x-connection-select wire:model.live="connection" :connections="$this->connections" class="sm:max-w-56" :aria-label="__('Account')" data-test="connection-filter" />
            @endif

            @if ($selectedList?->current_version_id)
                <flux:input wire:model.live.debounce.300ms="search" icon="magnifying-glass" clearable :placeholder="__('Search titles and notes')" class="sm:max-w-xs" data-test="search" />

                @if ($supported[ListField::Status->value] && $this->statusCounts)
                    <flux:select wire:model.live="status" class="sm:max-w-48" :aria-label="__('Status')" data-test="status-filter">
                        <flux:select.option value="">{{ __('All statuses') }}</flux:select.option>
                        @foreach ($this->statusCounts as $statusName => $total)
                            <flux:select.option :value="$statusName">{{ $this->statusLabel($statusName) }} ({{ $total }})</flux:select.option>
                        @endforeach
                    </flux:select>
                @endif
            @endif
        </div>

        @if (! $selected->isConnected())
            <flux:text size="sm" class="mb-4" data-test="offline-note">
                {{ $selected->status === \App\Enums\ConnectionStatus::Disconnected
                    ? __('This account is disconnected. You are browsing its last backup.')
                    : __('This account must be authorized again. You are browsing its last backup.') }}
            </flux:text>
        @endif

        @if ($selectedList?->current_version_id !== null && ! $selectedList->enabled)
            <flux:text size="sm" class="mb-4" data-test="list-off-note">
                {{ __('The :list is no longer backed up for this account. You are browsing its last backup.', ['list' => str($this->mediaType->listLabel())->lower()]) }}
            </flux:text>
        @endif

        @if ($selectedList?->current_version_id === null)
            @if ($selectedList?->enabled)
                <flux:text data-test="no-backup">{{ __('This account\'s :list has not been backed up yet.', ['list' => str($this->mediaType->listLabel())->lower()]) }}</flux:text>
            @else
                <div class="space-y-3" data-test="list-off">
                    <flux:text>{{ __('The :list is not backed up for this account. Turn it on in the account\'s settings.', ['list' => str($this->mediaType->listLabel())->lower()]) }}</flux:text>
                    <flux:button size="sm" icon="link" :href="route('connections.index')" wire:navigate>{{ __('Manage connections') }}</flux:button>
                </div>
            @endif
        @else
            <flux:text size="sm" class="mb-4">
                <x-provider-account :connection="$selected" :name="$selected->display_name ?? $selected->username" class="font-medium text-zinc-700 dark:text-zinc-200" /> ·
                {{ __('Version :version · :entries', ['version' => $selectedList->currentVersion->version_number, 'entries' => trans_choice(':count entry|:count entries', $selectedList->currentVersion->entry_count)]) }}
                · <x-local-time :at="$selectedList->currentVersion->created_at" relative />
            </flux:text>

            @if ($this->entries->isEmpty())
                <flux:text data-test="no-matches">{{ $this->search !== '' || $this->status !== '' ? __('No entries match the search.') : __('This list is empty.') }}</flux:text>
            @else
                <flux:table data-test="entries">
                    <flux:table.columns>
                        <flux:table.column sortable :sorted="$this->sortBy === 'title'" :direction="$this->sortDirection" wire:click="sort('title')">{{ __('Title') }}</flux:table.column>
                        @if ($supported[ListField::Status->value])
                            <flux:table.column sortable :sorted="$this->sortBy === 'status'" :direction="$this->sortDirection" wire:click="sort('status')">{{ __('Status') }}</flux:table.column>
                        @endif
                        @foreach ($this->counts as $column => $count)
                            <flux:table.column sortable :sorted="$this->sortBy === $column" :direction="$this->sortDirection" wire:click="sort('{{ $column }}')">{{ $count['label'] }}</flux:table.column>
                        @endforeach
                        @if ($supported[ListField::Score->value])
                            <flux:table.column sortable :sorted="$this->sortBy === 'score'" :direction="$this->sortDirection" wire:click="sort('score')">{{ __('Score') }}</flux:table.column>
                        @endif
                    </flux:table.columns>
                    <flux:table.rows>
                        @foreach ($this->entries as $entry)
                            <flux:table.row wire:key="entry-{{ $entry->id }}">
                                <flux:table.cell class="max-w-sm whitespace-normal">
                                    <button type="button" class="text-start font-medium text-zinc-900 hover:underline dark:text-white" wire:click="show({{ $entry->id }})" data-test="entry-{{ $entry->provider_media_id }}">{{ $entry->title }}</button>
                                </flux:table.cell>
                                @if ($supported[ListField::Status->value])
                                    <flux:table.cell>
                                        @php
                                            $entryStatus = $this->value($entry, ListField::Status);
                                        @endphp
                                        @if ($entryStatus)
                                            <flux:badge size="sm" :color="$this->statusColor($entryStatus)">{{ $this->statusLabel($entryStatus) }}</flux:badge>
                                        @else
                                            <span class="text-zinc-400 dark:text-zinc-500">—</span>
                                        @endif
                                    </flux:table.cell>
                                @endif
                                @foreach ($this->counts as $count)
                                    <flux:table.cell class="tabular-nums">{{ $this->progress($entry, $count) }}</flux:table.cell>
                                @endforeach
                                @if ($supported[ListField::Score->value])
                                    <flux:table.cell class="tabular-nums">{{ $this->value($entry, ListField::Score) ?? '—' }}</flux:table.cell>
                                @endif
                            </flux:table.row>
                        @endforeach
                    </flux:table.rows>
                </flux:table>

                @if ($this->entries instanceof LengthAwarePaginator)
                    <div class="mt-4">
                        <flux:pagination :paginator="$this->entries" />
                    </div>
                @endif
            @endif
        @endif
    @endif

    <flux:modal name="entry-details" class="w-full max-w-lg">
        @if ($this->viewedEntry)
            @php
                $entry = $this->viewedEntry;
                $supported = $this->supported;
                $personal = $this->personalDetails($entry);
                $entryStatus = $this->value($entry, ListField::Status);
                $notes = $this->value($entry, ListField::Notes);
            @endphp

            <div class="space-y-6" data-test="entry-details">
                <div class="space-y-2">
                    <flux:heading size="lg">{{ $entry->title }}</flux:heading>
                    @if ($entryStatus)
                        <flux:badge size="sm" :color="$this->statusColor($entryStatus)">{{ $this->statusLabel($entryStatus) }}</flux:badge>
                    @endif
                </div>

                <dl class="grid grid-cols-3 gap-x-4 gap-y-3 text-sm">
                    @foreach ($this->counts as $count)
                        <dt class="text-zinc-500 dark:text-zinc-400">{{ $count['label'] }}</dt>
                        <dd class="col-span-2 tabular-nums">{{ __(':done of :total :unit', ['done' => $this->value($entry, $count['done']) ?? 0, 'total' => $this->value($entry, $count['total']) ?? '?', 'unit' => $count['unit']]) }}</dd>
                    @endforeach
                    @if ($supported[ListField::Score->value])
                        <dt class="text-zinc-500 dark:text-zinc-400">{{ __('Score') }}</dt>
                        <dd class="col-span-2 tabular-nums">{{ $this->value($entry, ListField::Score) ?? '—' }}</dd>
                    @endif
                    @if ($supported[ListField::StartedAt->value])
                        <dt class="text-zinc-500 dark:text-zinc-400">{{ __('Started') }}</dt>
                        <dd class="col-span-2">{{ $this->dateLabel($this->value($entry, ListField::StartedAt)) }}</dd>
                    @endif
                    @if ($supported[ListField::CompletedAt->value])
                        <dt class="text-zinc-500 dark:text-zinc-400">{{ __('Completed') }}</dt>
                        <dd class="col-span-2">{{ $this->dateLabel($this->value($entry, ListField::CompletedAt)) }}</dd>
                    @endif
                    @foreach ($personal as $label => $value)
                        <dt class="text-zinc-500 dark:text-zinc-400">{{ $label }}</dt>
                        <dd class="col-span-2 break-words tabular-nums" data-test="personal-{{ str($label)->slug() }}">{{ $value }}</dd>
                    @endforeach
                </dl>

                @if ($notes)
                    <div class="space-y-1">
                        <flux:heading size="sm">{{ __('Notes') }}</flux:heading>
                        <flux:text class="whitespace-pre-line">{{ $notes }}</flux:text>
                    </div>
                @endif

                @if ($details = $this->mediaDetails($entry))
                    <details class="text-sm">
                        <summary class="cursor-pointer text-zinc-500 dark:text-zinc-400">{{ __('More details') }}</summary>
                        <dl class="mt-2 grid grid-cols-3 gap-x-4 gap-y-1 break-words">
                            @foreach ($details as $label => $value)
                                <dt class="text-zinc-500 dark:text-zinc-400">{{ $label }}</dt>
                                <dd class="col-span-2">{{ $value }}</dd>
                            @endforeach
                        </dl>
                    </details>
                @endif
            </div>
        @endif
    </flux:modal>
</section>
