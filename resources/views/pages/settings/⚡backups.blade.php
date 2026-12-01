<?php

use App\Backup\BackupInProgressException;
use App\Backup\BackupSettings;
use App\Backup\DataEraser;
use App\Backup\NextBackupCalculator;
use App\Enums\BackupSchedule;
use App\Integrations\Anica\AnicaSettings;
use App\Integrations\Anica\AnicaStatusReporter;
use App\Integrations\ProviderRegistry;
use App\Models\Connection;
use App\Models\Snapshot;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Number;
use Flux\Flux;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Backup settings')] class extends Component {
    public string $timezone = '';

    public string $schedule = 'weekly';

    public string $keepLast = '';

    public string $maxAgeDays = '';

    public bool $reportStatus = false;

    /**
     * Load the current settings.
     */
    public function mount(BackupSettings $settings): void
    {
        $this->timezone = $settings->timezone();
        $this->schedule = $settings->defaultSchedule()->value;
        $this->keepLast = (string) ($settings->defaultKeepLast() ?? '');
        $this->maxAgeDays = (string) ($settings->defaultMaxAgeDays() ?? '');
        $this->reportStatus = $settings->reportsStatusToAnica();
    }

    /**
     * Get the connected Anica accounts that cannot report yet, because they were authorized before reporting existed.
     * Connecting them again grants the permission.
     *
     * @return Collection<int, Connection>
     */
    #[Computed]
    public function accountsToReconnect(): Collection
    {
        $reporter = app(AnicaStatusReporter::class);

        return Connection::query()
            ->connected()
            ->where('provider', AnicaSettings::PROVIDER)
            ->with('credential')
            ->orderBy('username')
            ->get()
            ->reject(fn (Connection $connection): bool => $reporter->canReport($connection))
            ->values();
    }

    /**
     * Get the timezones that can be chosen.
     *
     * @return list<string>
     */
    #[Computed]
    public function timezones(): array
    {
        return \DateTimeZone::listIdentifiers();
    }

    /**
     * Save the settings.
     *
     * A different timezone moves the due time of every account that follows it, because their backup time is read
     * in that timezone. Accounts with a timezone of their own, manual accounts and accounts that are not connected
     * are left as they are.
     */
    public function save(BackupSettings $settings, NextBackupCalculator $schedules): void
    {
        $validated = $this->validate([
            'timezone' => ['required', Rule::in($this->timezones)],
            'schedule' => ['required', Rule::enum(BackupSchedule::class)],
            'keepLast' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'maxAgeDays' => ['nullable', 'integer', 'min:1', 'max:36500'],
            'reportStatus' => ['boolean'],
        ]);

        $timezoneChanged = $validated['timezone'] !== $settings->timezone();

        $settings->save(
            $validated['timezone'],
            BackupSchedule::from($validated['schedule']),
            ($validated['keepLast'] ?? '') === '' ? null : (int) $validated['keepLast'],
            ($validated['maxAgeDays'] ?? '') === '' ? null : (int) $validated['maxAgeDays'],
        );
        $settings->saveReportsStatusToAnica($validated['reportStatus']);

        if ($timezoneChanged) {
            Connection::query()->connected()->whereNull('schedule_timezone')->each($schedules->reschedule(...));
        }

        Flux::toast(variant: 'success', text: __('Backup settings saved.'));
    }

    /**
     * Get what deleting all the data takes with it.
     *
     * @return array{accounts: int, snapshots: int, storage: string}
     */
    #[Computed]
    public function dataSummary(): array
    {
        return [
            'accounts' => Connection::query()->count(),
            'snapshots' => Snapshot::query()->count(),
            'storage' => Number::fileSize((int) Snapshot::query()->sum('size_bytes'), precision: 1),
        ];
    }

    /**
     * Delete all the data and start over. Only an installation without accounts offers it: with accounts, deleting
     * everything is the deletion of the account, which asks for its password.
     *
     * An account whose backup is running stops the deletion. What was removed before that stays removed, and deleting
     * again finishes the job.
     */
    public function deleteAllData(DataEraser $eraser, BackupSettings $settings): void
    {
        abort_if(User::accountsAreEnabled(), 403);

        try {
            $filesDeleted = $eraser->erase();
        } catch (BackupInProgressException $exception) {
            $this->addError('deletion', $exception->getMessage());

            return;
        }

        Flux::modal('confirm-data-deletion')->close();

        $this->mount($settings);

        unset($this->dataSummary, $this->accountsToReconnect);

        if ($filesDeleted) {
            Flux::toast(variant: 'success', text: __('All data was deleted.'));
        } else {
            Flux::toast(variant: 'warning', text: __('All data was deleted, but some files could not be deleted from the backups storage.'));
        }
    }
}; ?>

<section class="w-full">
    @include('partials.settings-heading')

    <flux:heading level="2" class="sr-only">{{ __('Backup settings') }}</flux:heading>

    <x-pages::settings.layout :heading="__('Backups')" :subheading="__('How backups are timed and how long snapshots are kept')">
        <form wire:submit="save" class="my-6 w-full space-y-6" data-test="backup-settings">
            <flux:select wire:model="timezone" :label="__('Timezone')" :description="__('Backup times and the times shown on every screen use this timezone, unless an account has its own.')">
                @foreach ($this->timezones as $name)
                    <flux:select.option :value="$name" wire:key="timezone-{{ $name }}">{{ $name }}</flux:select.option>
                @endforeach
            </flux:select>

            <div class="space-y-4">
                <div>
                    <flux:heading size="sm">{{ __('Defaults for new accounts') }}</flux:heading>
                    <flux:text size="sm" class="mt-1">{{ __('An account takes these when it is connected. Each account can change its own afterwards, and accounts that are already connected keep theirs. Every new account is given its own random backup time, to spread the load on the provider.') }}</flux:text>
                </div>

                <flux:select wire:model="schedule" :label="__('Backup schedule')">
                    @foreach (BackupSchedule::cases() as $option)
                        <flux:select.option :value="$option->value">{{ $option->label() }}</flux:select.option>
                    @endforeach
                </flux:select>

                <flux:input wire:model="keepLast" type="number" min="1" inputmode="numeric" :label="__('Keep only the latest snapshots')" :placeholder="__('All of them')" :description="__('Leave empty to keep every snapshot indefinitely.')" />

                <flux:input wire:model="maxAgeDays" type="number" min="1" inputmode="numeric" :label="__('Delete snapshots older than, in days')" :placeholder="__('Never')" :description="__('Leave empty to never delete by age. With both set, a snapshot goes once it falls outside either. The latest two versions are always kept.')" />
            </div>

            <flux:card
                id="reporting"
                class="space-y-4 transition-shadow duration-500"
                x-data="{ highlighted: false }"
                x-init="if (window.location.hash === '#reporting') { highlighted = true; $nextTick(() => $el.scrollIntoView({ block: 'center', behavior: 'smooth' })); let toggles = 0; const blink = setInterval(() => { highlighted = !highlighted; if (++toggles >= 1) clearInterval(blink) }, 500) }"
                x-bind:class="highlighted && 'ring-2 ring-amber-400 shadow-lg shadow-amber-400/30 dark:ring-amber-300'"
                data-test="reporting-card"
            >
                <div>
                    <div class="flex items-center gap-2">
                        @if ($logo = app(ProviderRegistry::class)->logo(AnicaSettings::PROVIDER))
                            <img src="{{ $logo }}" alt="Anica" class="size-5 shrink-0 object-contain" data-test="reporting-logo" />
                        @endif

                        <flux:heading size="sm">{{ __('Set & Forget') }}</flux:heading>
                    </div>
                    <flux:text size="sm" class="mt-1" data-test="set-and-forget">{{ __('Set the container once, see your backup status directly on anica.jp') }}</flux:text>
                </div>

                <flux:switch wire:model="reportStatus" :label="__('Report backup status to Anica')" :description="__('Only your backup status is reported. No data, personal information or container diagnostics are sent to Anica. It starts with the next backup.')" data-test="report-status" />

                <flux:text size="sm" data-test="reporting-anica-step">{{ __('Both, this and anicpy status in your account settings on anica.jp have to be turned on.') }}</flux:text>

                <flux:text size="xs" data-test="reporting-disclaimer">{{ __('Works only for accounts connected through Anica, not for other providers.') }}</flux:text>

                @if ($this->accountsToReconnect->isNotEmpty())
                    <flux:callout variant="warning" icon="exclamation-triangle" data-test="reconnect-to-report">
                        <flux:callout.text>
                            {{ trans_choice(':names must be connected again once before it can report, because it was connected before reporting existed.|:names must be connected again once before they can report, because they were connected before reporting existed.', $this->accountsToReconnect->count(), ['names' => $this->accountsToReconnect->map(fn ($connection) => $connection->display_name ?? $connection->username)->join(', ')]) }}
                            <flux:link :href="route('connections.index')" wire:navigate>{{ __('Open connections') }}</flux:link>
                        </flux:callout.text>
                    </flux:callout>
                @endif
            </flux:card>

            <div class="flex items-center justify-end">
                <flux:button variant="primary" type="submit" data-test="save-backup-settings">{{ __('Save') }}</flux:button>
            </div>
        </form>

        @unlessaccountsEnabled
            <section class="mt-10 space-y-4 border-t border-red-300 pt-6 dark:border-red-900" data-test="danger-zone">
                <div>
                    <flux:heading size="lg" class="text-red-600 dark:text-red-400">{{ __('Danger zone') }}</flux:heading>
                    <flux:subheading>{{ __('Start over: delete every connected account, all of its snapshots and files and the apps saved for the providers, and put every setting back to its default.') }}</flux:subheading>
                </div>

                <flux:modal.trigger name="confirm-data-deletion">
                    <flux:button variant="danger" data-test="delete-all-data-button">{{ __('Delete all data') }}</flux:button>
                </flux:modal.trigger>
            </section>

            <flux:modal name="confirm-data-deletion" :show="$errors->has('deletion')" focusable class="max-w-lg" data-test="delete-all-data-modal">
                @php
                    $summary = $this->dataSummary;
                @endphp

                <div class="space-y-6">
                    <flux:heading size="lg">{{ __('Delete all data?') }}</flux:heading>

                    <flux:callout variant="danger" icon="exclamation-triangle" :heading="__('This permanently deletes everything in anicpy and starts it over.')" data-test="delete-all-data-warning">
                        <flux:callout.text>
                            <ul class="list-disc space-y-1 ps-5">
                                <li>{{ trans_choice(':count connected account, with its stored credentials and run history.|:count connected accounts, with their stored credentials and run history.', $summary['accounts']) }}</li>
                                <li>{{ trans_choice(':count snapshot (:size) and all of its files.|:count snapshots (:size) and all of their files.', $summary['snapshots'], ['size' => $summary['storage']]) }}</li>
                                <li>{{ __('The apps saved for MyAnimeList and AniList, with their client IDs and secrets.') }}</li>
                                <li>{{ __('Your backup and display settings, which go back to their defaults.') }}</li>
                            </ul>
                            <span class="mt-2 block">{{ __('The authorizations on the providers\' side are not revoked. This cannot be undone.') }}</span>
                        </flux:callout.text>
                    </flux:callout>

                    @if ($summary['snapshots'] > 0)
                        <flux:text data-test="delete-all-data-copy-prompt">
                            {{ __('If you plan to keep these backups, copy the snapshot files first.') }}
                            <flux:link :href="route('snapshots.index')" wire:navigate data-test="delete-all-data-snapshots-link">{{ __('Open your snapshots to download them') }}</flux:link>
                        </flux:text>
                    @endif

                    @error('deletion')
                        <flux:callout variant="danger" icon="x-circle" :heading="$message" data-test="delete-all-data-error" />
                    @enderror

                    <div class="flex justify-end gap-2">
                        <flux:modal.close>
                            <flux:button variant="ghost">{{ __('Cancel') }}</flux:button>
                        </flux:modal.close>

                        <flux:button variant="danger" wire:click="deleteAllData" data-test="confirm-delete-all-data">{{ __('Delete all data') }}</flux:button>
                    </div>
                </div>
            </flux:modal>
        @endaccountsEnabled
    </x-pages::settings.layout>
</section>
