<?php

use App\Backup\BackupInProgressException;
use App\Backup\BackupSettings;
use App\Backup\BackupTimeAllocator;
use App\Backup\ConnectionRemover;
use App\Backup\ConnectionHealth;
use App\Backup\ListSelection;
use App\Backup\NextBackupCalculator;
use App\Backup\TimezoneOptions;
use App\Enums\BackupSchedule;
use App\Enums\ConnectionStatus;
use App\Enums\DeviceAuthorizationState;
use App\Enums\MediaType;
use App\Integrations\Contracts\AuthorizationCodeProvider;
use App\Integrations\Contracts\DeviceOAuthProvider;
use App\Integrations\Exceptions\ProviderException;
use App\Integrations\Pairing\AuthorizationCodePairing;
use App\Integrations\Pairing\ConnectionDisconnector;
use App\Integrations\Pairing\DevicePairing;
use App\Integrations\Anica\AnicaSettings;
use App\Integrations\ProviderRegistry;
use App\Livewire\Concerns\QueuesManualBackups;
use App\Models\Connection;
use App\Models\DeviceAuthorization;
use App\Models\ProviderConfiguration;
use App\Models\Snapshot;
use Flux\Flux;
use Illuminate\Support\Collection;
use Illuminate\Support\Number;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Connections')] class extends Component {
    use QueuesManualBackups;

    /**
     * Providers that are offered when adding an account but cannot be added yet, by identifier, with their names.
     * One that gets registered is offered as a real choice instead.
     *
     * @var array<string, string>
     */
    private const COMING_SOON = [];

    /**
     * The providers that are pointed out when choosing where an account is, by identifier, with what is said about each.
     * A pointed out provider is shown with a bold name, sparkles and this line under it.
     *
     * @var array<string, string>
     */
    private const TAGLINES = ['anica' => 'Easy Connect!'];

    /**
     * The pages where the administrator sets up their own app with each provider that authorizes through one, by
     * identifier, as route names. Adding or reconnecting an account goes there first while no app is saved.
     *
     * @var array<string, string>
     */
    private const APP_SETUP_PAGES = ['mal' => 'connections.myanimelist', 'anilist' => 'connections.anilist'];

    /**
     * The pairing session being approved. Only its ID reaches the browser, never the device code.
     */
    #[Locked]
    public ?int $authorizationId = null;

    public ?string $pairingError = null;

    public ?string $pairingNotice = null;

    /**
     * The address the administrator pasted to finish a pairing that came back to an address that did not load.
     */
    public string $redirectLink = '';

    /**
     * The UUID of the connection whose settings are being edited. The browser cannot change it, so saving
     * can only ever touch the connection that was chosen when the settings were opened.
     */
    #[Locked]
    public ?string $editingConnection = null;

    /**
     * The UUID of the connection the disconnect confirmation is asking about. The browser cannot change it, so the
     * confirmation can only ever be about the connection that was chosen when it was opened.
     */
    #[Locked]
    public ?string $disconnectingConnection = null;

    /**
     * The UUID of the connection the removal confirmation is asking about. The browser cannot change it, and removing
     * only ever acts on it, so an account can only be removed after its confirmation was opened.
     */
    #[Locked]
    public ?string $removingConnection = null;

    public string $displayName = '';

    public string $schedule = 'weekly';

    public string $scheduleTime = '03:00';

    public string $scheduleTimezone = '';

    public string $keepLast = '';

    public string $maxAgeDays = '';

    /**
     * The kinds of list the connection being edited backs up, as `anime` or `manga`.
     *
     * @var list<string>
     */
    public array $mediaTypes = [];

    /**
     * Whether the page was opened to add an account, as from the setup page of a provider's app, so that it opens the
     * modal to choose where the account is. The browser cannot change it.
     */
    #[Locked]
    public bool $opensAddAccount = false;

    /**
     * Show the outcome of a pairing that finished on the provider's own page, which the callback left in the session.
     */
    public function mount(): void
    {
        $this->pairingError = session('pairingError');
        $this->pairingNotice = session('pairingNotice');
        $this->opensAddAccount = request()->boolean('add');
    }

    /**
     * Get the providers an account can be added to, by device code or by authorization on the provider's own page,
     * with their display names.
     *
     * @return array<string, string>
     */
    #[Computed]
    public function pairableProviders(): array
    {
        $registry = app(ProviderRegistry::class);
        $providers = [];

        foreach ($registry->identifiers() as $identifier) {
            $authentication = $registry->authentication($identifier);

            if ($authentication instanceof DeviceOAuthProvider || $authentication instanceof AuthorizationCodeProvider) {
                $providers[$identifier] = $registry->retrieval($identifier)->name();
            }
        }

        return $providers;
    }

    /**
     * Get the providers to choose from when adding an account: the ones an account can be added to, then the ones
     * that are coming and cannot be chosen yet.
     *
     * @return list<array{identifier: string, name: string, logo: string|null, enabled: bool, tagline: string|null}>
     */
    #[Computed]
    public function providerChoices(): array
    {
        $registry = app(ProviderRegistry::class);
        $choices = [];

        foreach ($this->pairableProviders as $identifier => $name) {
            $choices[] = ['identifier' => $identifier, 'name' => $name, 'logo' => $registry->logo($identifier), 'enabled' => true, 'tagline' => isset(self::TAGLINES[$identifier]) ? __(self::TAGLINES[$identifier]) : null];
        }

        foreach (self::COMING_SOON as $identifier => $name) {
            if (! $registry->has($identifier)) {
                $choices[] = ['identifier' => $identifier, 'name' => $name, 'logo' => $registry->logo($identifier), 'enabled' => false, 'tagline' => null];
            }
        }

        return $choices;
    }

    /**
     * Get every connection, labeled by provider and username.
     *
     * @return Collection<int, Connection>
     */
    #[Computed]
    public function connections(): Collection
    {
        return Connection::query()->with(['latestRuns', 'lists'])->orderBy('provider')->orderBy('username')->get();
    }

    /**
     * Get the kinds of list the connection being edited can back up, which are the ones its provider supplies.
     *
     * @return list<MediaType>
     */
    #[Computed]
    public function availableMediaTypes(): array
    {
        return $this->editedConnection === null ? [] : app(ListSelection::class)->available($this->editedConnection);
    }

    /**
     * Get the timezones a backup time can be read in, labelled with their offset from GMT and ordered by it.
     *
     * @return array<string, string>
     */
    #[Computed]
    public function timezones(): array
    {
        return app(TimezoneOptions::class)->labels();
    }

    /**
     * Get the connection whose settings are being edited, if there is one.
     */
    #[Computed]
    public function editedConnection(): ?Connection
    {
        return $this->editingConnection === null
            ? null
            : Connection::query()->where('uuid', $this->editingConnection)->first();
    }

    /**
     * Get the connection the disconnect confirmation is asking about, if there is one.
     */
    #[Computed]
    public function connectionToDisconnect(): ?Connection
    {
        return $this->disconnectingConnection === null
            ? null
            : Connection::query()->where('uuid', $this->disconnectingConnection)->first();
    }

    /**
     * Get whether to ask the administrator to turn on reporting to Anica: a connected Anica account exists and
     * reporting is still off.
     */
    #[Computed]
    public function offersStatusReporting(): bool
    {
        return ! app(BackupSettings::class)->reportsStatusToAnica()
            && $this->connections->contains(fn (Connection $connection): bool => $connection->provider === AnicaSettings::PROVIDER && $connection->isConnected());
    }

    /**
     * Get the connection the removal confirmation is asking about, if there is one.
     */
    #[Computed]
    public function connectionToRemove(): ?Connection
    {
        return $this->removingConnection === null
            ? null
            : Connection::query()->where('uuid', $this->removingConnection)->first();
    }

    /**
     * Get what removing the connection being asked about would delete along with it.
     *
     * @return array{snapshots: int, storage: string}
     */
    #[Computed]
    public function removalSummary(): array
    {
        $snapshots = Snapshot::query()->where('connection_id', $this->connectionToRemove?->id);

        return [
            'snapshots' => $snapshots->count(),
            'storage' => Number::fileSize((int) $snapshots->sum('size_bytes'), precision: 1),
        ];
    }

    /**
     * Get the caveats about what a backup reflects, for the providers that have connections, keyed by the provider's
     * display name. A provider whose first account is still being paired has none until that account exists.
     *
     * @return array<string, string>
     */
    #[Computed]
    public function providerNotes(): array
    {
        $registry = app(ProviderRegistry::class);
        $identifiers = $this->connections->pluck('provider')->unique();
        $notes = [];

        foreach ($identifiers as $identifier) {
            $note = $registry->has($identifier) ? $registry->capabilities($identifier)->retrievalNote : null;

            if ($note !== null) {
                $notes[$registry->retrieval($identifier)->name()] = $note;
            }
        }

        return $notes;
    }

    /**
     * Get how well a connection is backing up, with what to do about it.
     */
    public function health(Connection $connection): ConnectionHealth
    {
        return ConnectionHealth::of($connection);
    }

    /**
     * Describe when a connection is backed up, in words.
     */
    public function scheduleSummary(Connection $connection): string
    {
        if ($connection->schedule === BackupSchedule::Manual) {
            return $connection->schedule->label();
        }

        return $connection->schedule->label().' · '.$connection->schedule_time.' '.app(NextBackupCalculator::class)->timezone($connection)->getName();
    }

    /**
     * Get the pairing session that is waiting for approval, if there is one.
     */
    #[Computed]
    public function pendingAuthorization(): ?DeviceAuthorization
    {
        if ($this->authorizationId === null) {
            return null;
        }

        return DeviceAuthorization::query()
            ->with(['providerConfiguration', 'connection'])
            ->where('state', DeviceAuthorizationState::Pending)
            ->find($this->authorizationId);
    }

    /**
     * Get the display name of the provider the pending session belongs to.
     */
    #[Computed]
    public function pendingProviderName(): ?string
    {
        $authorization = $this->pendingAuthorization;

        return $authorization === null
            ? null
            : app(ProviderRegistry::class)->retrieval($authorization->providerConfiguration->provider)->name();
    }

    /**
     * Check whether the pending session has been approved. The server decides whether the provider may be
     * asked yet, so this is safe to call from any number of open pages.
     */
    public function pollPairing(DevicePairing $pairing): void
    {
        $authorization = $this->authorizationId === null
            ? null
            : DeviceAuthorization::query()->with('providerConfiguration')->find($this->authorizationId);

        if ($authorization === null) {
            $this->authorizationId = null;

            return;
        }

        $providerName = $this->pendingProviderName;
        $retry = $authorization->connection_id === null
            ? __('Add the account again to get a new code.')
            : __('Reconnect the account again to get a new code.');
        $progress = $pairing->poll($authorization);

        $this->pairingError = $progress->message;

        match ($progress->state) {
            DeviceAuthorizationState::Completed => $this->finishPairing($progress->reconnected
                ? __('Reconnected the :provider account :username.', ['provider' => $providerName, 'username' => $progress->connection->username])
                : __('Connected the :provider account :username.', ['provider' => $providerName, 'username' => $progress->connection->username])),
            DeviceAuthorizationState::Denied => $this->endPairing(__('The connection was denied in :provider.', ['provider' => $providerName]).' '.$retry),
            DeviceAuthorizationState::Expired => $this->endPairing($progress->message ?? __('The code expired before it was approved.').' '.$retry),
            DeviceAuthorizationState::Failed => $this->endPairing(($progress->message ?? __('The approval could not be completed.')).' '.$retry),
            DeviceAuthorizationState::Pending => null,
        };

        unset($this->pendingAuthorization, $this->pendingProviderName, $this->connections);
    }

    /**
     * Stop waiting for the pending session, discard it and close the modal.
     */
    public function cancelPairing(DevicePairing $pairing): void
    {
        $this->discardPairing($pairing);
        $this->pairingError = null;

        Flux::modal('add-account')->close();
    }

    /**
     * Get the sentence that says which pairing the administrator started on a provider's own page and has not come
     * back from, or null when there is none to finish.
     */
    #[Computed]
    public function awaitedPairingHeading(): ?string
    {
        $awaited = app(AuthorizationCodePairing::class)->awaiting();

        if ($awaited === null) {
            return null;
        }

        $provider = app(ProviderRegistry::class)->displayName($awaited->provider);
        $username = $awaited->connectionId === null ? null : Connection::query()->find($awaited->connectionId)?->username;

        return $username === null
            ? __('You started connecting your :provider account but have not come back.', ['provider' => $provider])
            : __('You started reconnecting :username in :provider but have not come back.', ['username' => $username, 'provider' => $provider]);
    }

    /**
     * Finish the pairing from the address the administrator pasted, as the callback would have, and report the outcome.
     */
    public function finishWithLink(AuthorizationCodePairing $pairing): void
    {
        $progress = $pairing->completeFromLink($this->redirectLink);

        if ($progress === null) {
            $this->addError('redirectLink', __('That is not the address the provider sent you back to. After approving, copy the whole address from the browser and paste it again.'));

            return;
        }

        $this->resetErrorBag();
        $this->redirectLink = '';
        $this->pairingError = null;
        $this->pairingNotice = null;

        if ($progress->state === DeviceAuthorizationState::Completed) {
            $this->pairingNotice = $pairing->completedNotice($progress);
        } else {
            $this->pairingError = $progress->message;
        }

        unset($this->connections, $this->awaitedPairingHeading);
    }

    /**
     * Stop waiting for the pairing that was started on a provider's own page.
     */
    public function abandonAwaitedPairing(AuthorizationCodePairing $pairing): void
    {
        $pairing->abandon();

        $this->resetErrorBag();
        $this->redirectLink = '';

        unset($this->awaitedPairingHeading);
    }

    /**
     * Discard the pending session when the modal is closed, as by its close button. Nothing is touched when no
     * session is pending, so a modal that closes because pairing ended leaves its message in place.
     */
    public function dismissPairing(DevicePairing $pairing): void
    {
        $this->discardPairing($pairing);
    }

    /**
     * Ask for confirmation before disconnecting the connection with the given UUID.
     */
    public function confirmDisconnect(string $connection): void
    {
        $this->pairingError = null;
        $this->pairingNotice = null;

        $target = Connection::query()->where('uuid', $connection)->first();

        if ($target === null) {
            $this->pairingError = __('That connection no longer exists.');

            return;
        }

        $this->disconnectingConnection = $target->uuid;

        unset($this->connectionToDisconnect);

        Flux::modal('disconnect-account')->show();
    }

    /**
     * Remove a connection's credentials and stop backing it up, keeping everything already stored.
     */
    public function disconnect(string $connection, ConnectionDisconnector $disconnector): void
    {
        $this->pairingError = null;
        $this->pairingNotice = null;

        Flux::modal('disconnect-account')->close();

        $target = Connection::query()->where('uuid', $connection)->first();

        if ($target === null) {
            $this->pairingError = __('That connection no longer exists.');

            return;
        }

        $disconnector->disconnect($target);

        $this->pairingNotice = __('Disconnected the :provider account :username. Its backups were kept.', ['provider' => app(ProviderRegistry::class)->displayName($target->provider), 'username' => $target->username]);

        unset($this->connections, $this->pendingAuthorization, $this->pendingProviderName);
    }

    /**
     * Ask for confirmation before removing the connection with the given UUID and everything stored for it.
     */
    public function confirmRemove(string $connection): void
    {
        $this->pairingError = null;
        $this->pairingNotice = null;

        $target = Connection::query()->where('uuid', $connection)->first();

        if ($target === null) {
            $this->pairingError = __('That connection no longer exists.');

            return;
        }

        $this->removingConnection = $target->uuid;

        unset($this->connectionToRemove, $this->removalSummary);

        Flux::modal('remove-account')->show();
    }

    /**
     * Delete the connection whose removal was confirmed, with its credentials, lists, snapshots, run history and files.
     */
    public function removeAccount(ConnectionRemover $remover): void
    {
        $this->pairingError = null;
        $this->pairingNotice = null;

        $target = $this->connectionToRemove;

        Flux::modal('remove-account')->close();

        if ($target === null) {
            $this->pairingError = __('That connection no longer exists.');

            return;
        }

        $names = ['provider' => app(ProviderRegistry::class)->displayName($target->provider), 'username' => $target->username];

        try {
            $filesDeleted = $remover->remove($target);
        } catch (BackupInProgressException $exception) {
            $this->pairingError = $exception->getMessage();

            return;
        }

        $this->removingConnection = null;

        if ($filesDeleted) {
            $this->pairingNotice = __('Removed the :provider account :username and everything stored for it.', $names);
        } else {
            $this->pairingError = __('Removed the :provider account :username, but some of its files could not be deleted from the backups storage.', $names);
        }

        unset($this->connections, $this->pendingAuthorization, $this->pendingProviderName, $this->connectionToRemove, $this->removalSummary, $this->connectionToDisconnect, $this->editedConnection);
    }

    /**
     * Start reconnecting an existing connection, keeping its history: request a device code, or send the administrator
     * to the provider's own page, whichever the provider pairs by.
     */
    public function startReconnect(string $connection, DevicePairing $pairing, AuthorizationCodePairing $redirects): void
    {
        $this->pairingError = null;
        $this->pairingNotice = null;

        $target = Connection::query()->where('uuid', $connection)->first();

        if ($target === null) {
            $this->pairingError = __('That connection no longer exists.');

            return;
        }

        $this->beginPairing($pairing, $redirects, $target->provider, $target);

        if ($this->authorizationId !== null) {
            Flux::modal('add-account')->show();
        }
    }

    /**
     * Start adding an account: request a device code from the provider and show it for approval, or send the
     * administrator to the provider's own page, whichever the provider pairs by.
     */
    public function startPairing(string $provider, DevicePairing $pairing, AuthorizationCodePairing $redirects): void
    {
        $this->pairingError = null;
        $this->pairingNotice = null;

        if (! array_key_exists($provider, $this->pairableProviders)) {
            $this->pairingError = __('That provider cannot be added.');

            Flux::modal('add-account')->close();

            return;
        }

        $this->beginPairing($pairing, $redirects, $provider);

        if ($this->authorizationId === null) {
            Flux::modal('add-account')->close();
        }
    }

    /**
     * Open the settings of the connection with the given UUID.
     */
    public function edit(string $connection): void
    {
        $this->pairingError = null;
        $this->pairingNotice = null;

        $target = Connection::query()->where('uuid', $connection)->first();

        if ($target === null) {
            $this->pairingError = __('That connection no longer exists.');

            return;
        }

        $this->editingConnection = $target->uuid;
        $this->displayName = $target->display_name ?? '';
        $this->schedule = $target->schedule->value;
        $this->scheduleTime = substr($target->schedule_time, 0, 5);
        $this->scheduleTimezone = $target->schedule_timezone ?? '';
        $this->keepLast = (string) ($target->retention_keep_last ?? '');
        $this->maxAgeDays = (string) ($target->retention_max_age_days ?? '');
        $this->mediaTypes = array_map(fn (MediaType $type): string => $type->value, $target->enabledMediaTypes());

        unset($this->editedConnection, $this->availableMediaTypes);
        $this->resetValidation();

        Flux::modal('connection-settings')->show();
    }

    /**
     * Save the name, the schedule, the lists to back up and the retention of the connection being edited.
     *
     * The backup time is only recalculated when the schedule, the time or the timezone changed, so renaming an
     * account never moves its next backup. A time that is chosen is kept at least 10 minutes from the other accounts of
     * the same provider, to spread the load on it; an account whose schedule is unchanged is never refused over a time
     * it already had.
     */
    public function saveSettings(NextBackupCalculator $schedules, BackupTimeAllocator $times, ProviderRegistry $providers, ListSelection $lists): void
    {
        $target = $this->editedConnection;

        if ($target === null) {
            $this->pairingError = __('That connection no longer exists.');
            Flux::modal('connection-settings')->close();

            return;
        }

        $validated = $this->validate([
            'displayName' => ['nullable', 'string', 'max:100'],
            'schedule' => ['required', Rule::enum(BackupSchedule::class)],
            'scheduleTime' => ['required', 'date_format:H:i'],
            'scheduleTimezone' => ['nullable', Rule::in(array_keys($this->timezones))],
            'keepLast' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'maxAgeDays' => ['nullable', 'integer', 'min:1', 'max:36500'],
            'mediaTypes' => ['required', 'array', 'min:1'],
            'mediaTypes.*' => ['string', Rule::in(array_map(fn (MediaType $type): string => $type->value, $lists->available($target)))],
        ], [
            'mediaTypes.required' => __('Choose at least one list to back up.'),
            'mediaTypes.min' => __('Choose at least one list to back up.'),
        ]);

        $target->fill([
            'display_name' => trim((string) $validated['displayName']) ?: null,
            'schedule' => $validated['schedule'],
            'schedule_time' => $validated['scheduleTime'],
            'schedule_timezone' => ($validated['scheduleTimezone'] ?? '') ?: null,
            'retention_keep_last' => ($validated['keepLast'] ?? '') === '' ? null : (int) $validated['keepLast'],
            'retention_max_age_days' => ($validated['maxAgeDays'] ?? '') === '' ? null : (int) $validated['maxAgeDays'],
        ]);

        $scheduleChanged = $target->isDirty(['schedule', 'schedule_time', 'schedule_timezone']);

        if ($scheduleChanged && $target->schedule !== BackupSchedule::Manual) {
            $neighbour = $times->conflictFor($target, $target->schedule_time, $target->schedule_timezone);

            if ($neighbour !== null) {
                unset($this->editedConnection);

                $this->addError('scheduleTime', __('Another :provider account, :account, is backed up at :time. Choose a time at least :minutes minutes away from it.', [
                    'provider' => $providers->displayName($neighbour->provider),
                    'account' => $neighbour->display_name ?? $neighbour->username,
                    'time' => substr($neighbour->schedule_time, 0, 5).' '.$schedules->timezone($neighbour)->getName(),
                    'minutes' => BackupTimeAllocator::MINIMUM_GAP_MINUTES,
                ]));

                return;
            }
        }

        $target->save();

        $lists->apply($target, array_map(MediaType::from(...), $validated['mediaTypes']));

        if ($scheduleChanged) {
            $schedules->reschedule($target);
        }

        $this->pairingError = null;
        $this->pairingNotice = null;

        unset($this->connections, $this->editedConnection);

        Flux::modal('connection-settings')->close();
        Flux::toast(text: __('Saved the settings of :username.', ['username' => $target->username]), variant: 'success');
    }

    private function beginPairing(DevicePairing $pairing, AuthorizationCodePairing $redirects, string $provider, ?Connection $reconnecting = null): void
    {
        try {
            if (app(ProviderRegistry::class)->authentication($provider) instanceof AuthorizationCodeProvider) {
                $this->authorizationId = null;
                $setupPage = self::APP_SETUP_PAGES[$provider] ?? null;

                if ($setupPage !== null && ! $this->appIsSetUp($provider)) {
                    $this->redirectRoute($setupPage, $reconnecting === null ? [] : ['connection' => $reconnecting->uuid], navigate: true);
                } else {
                    $this->redirect($redirects->start($provider, $reconnecting));
                    $this->dispatch('leaving-for-provider', message: __('Taking you to :provider…', ['provider' => app(ProviderRegistry::class)->displayName($provider)]));
                }
            } else {
                $this->authorizationId = $pairing->start($provider, $reconnecting)->id;
            }
        } catch (ProviderException $exception) {
            $this->authorizationId = null;
            $this->pairingError = $exception->getMessage();
        }

        unset($this->pendingAuthorization, $this->pendingProviderName);
    }

    /**
     * Determine whether the administrator has saved a working app for the provider, which authorizing an account needs.
     */
    private function appIsSetUp(string $provider): bool
    {
        return ProviderConfiguration::query()->where('provider', $provider)->first()?->isClientConfigured() ?? false;
    }

    private function discardPairing(DevicePairing $pairing): void
    {
        $authorization = $this->authorizationId === null ? null : DeviceAuthorization::query()->find($this->authorizationId);

        if ($authorization !== null) {
            $pairing->cancel($authorization);
        }

        $this->authorizationId = null;

        unset($this->pendingAuthorization, $this->pendingProviderName);
    }

    private function endPairing(string $reason): void
    {
        $this->authorizationId = null;
        $this->pairingError = $reason;
        $this->pairingNotice = null;

        Flux::modal('add-account')->close();
    }

    private function finishPairing(string $notice): void
    {
        $this->authorizationId = null;
        $this->pairingError = null;
        $this->pairingNotice = $notice;

        Flux::modal('add-account')->close();
    }
}; ?>

<section class="w-full">
    <div x-data="{ message: null }" x-on:leaving-for-provider.window="message = $event.detail.message" x-on:pageshow.window="if ($event.persisted) message = null">
        <div x-show="message" x-cloak x-transition.opacity class="fixed inset-0 z-[60] flex items-center justify-center bg-white/60 backdrop-blur-sm dark:bg-zinc-900/60" role="status" data-test="leaving-overlay">
            <div class="flex flex-col items-center gap-3 text-center">
                <flux:icon.loading class="size-10" />
                <flux:text x-text="message" />
            </div>
        </div>
    </div>

    <x-page-heading :title="__('Connections')" :subtitle="__('Anime provider accounts that are backed up.')" />

    @if ($opensAddAccount)
        <div x-data x-init="$nextTick(() => { $flux.modal('add-account').show(); history.replaceState(history.state, '', '{{ route('connections.index') }}'); })" data-test="opens-add-account"></div>
    @endif

    @if ($pairingError)
        <flux:callout variant="danger" icon="x-circle" :heading="$pairingError" class="mb-6" data-test="pairing-error" />
    @endif

    @if ($pairingNotice)
        <flux:callout variant="success" icon="check-circle" :heading="$pairingNotice" class="mb-6" data-test="pairing-notice" />
    @endif

    @if ($this->awaitedPairingHeading)
        <flux:callout icon="information-circle" :heading="$this->awaitedPairingHeading" class="mb-6" data-test="awaited-pairing">
            <flux:callout.text>{{ __('If the page you landed on after approving did not load, copy its address from the browser and paste it here.') }}</flux:callout.text>

            <form wire:submit="finishWithLink" class="mt-3 space-y-3">
                <flux:input wire:model="redirectLink" type="text" :label="__('Address of the page you landed on')" placeholder="https://…?code=…&state=…" autocomplete="off" data-test="redirect-link" />

                <div class="flex flex-wrap gap-2">
                    <flux:button type="submit" variant="primary" size="sm" data-test="finish-with-link">{{ __('Finish connecting') }}</flux:button>
                    <flux:button type="button" wire:click="abandonAwaitedPairing" variant="ghost" size="sm" data-test="abandon-awaited-pairing">{{ __('Cancel') }}</flux:button>
                </div>
            </form>
        </flux:callout>
    @endif

    <div class="mb-6 flex flex-wrap items-center justify-between gap-3">
        <flux:modal.trigger name="add-account">
            <flux:button variant="primary" icon="plus" data-test="add-account">{{ __('Add account') }}</flux:button>
        </flux:modal.trigger>

        @if ($this->offersStatusReporting)
            <a href="{{ route('backup-settings.edit') }}#reporting" wire:navigate class="inline-flex items-center gap-1.5 rounded-lg border border-amber-300 bg-amber-50 px-3 py-1.5 text-sm font-medium text-amber-800 transition hover:bg-amber-100 dark:border-amber-500/40 dark:bg-amber-400/10 dark:text-amber-300 dark:hover:bg-amber-400/20" data-test="turn-on-reporting">
                <flux:icon.sparkles variant="micro" class="size-4 animate-pulse motion-reduce:animate-none" aria-hidden="true" />
                {{ __('Turn on Set & Forget!') }}
            </a>
        @endif
    </div>

    @if ($this->connections->isEmpty())
        <flux:text>{{ __('No accounts are connected yet.') }}</flux:text>
    @else
        <flux:table data-test="connections">
            <flux:table.columns>
                <flux:table.column>{{ __('Account') }}</flux:table.column>
                <flux:table.column>{{ __('Status') }}</flux:table.column>
                <flux:table.column>{{ __('Schedule') }}</flux:table.column>
                <flux:table.column></flux:table.column>
            </flux:table.columns>
            <flux:table.rows>
                @foreach ($this->connections as $connection)
                    @php
                        $health = $this->health($connection);
                    @endphp

                    <flux:table.row wire:key="connection-{{ $connection->uuid }}">
                        <flux:table.cell>
                            <x-connection-label :connection="$connection" />

                            @if (count($connection->enabledMediaTypes()) > 1)
                                <div class="mt-1 flex flex-wrap gap-1" data-test="lists-{{ $connection->uuid }}">
                                    @foreach ($connection->enabledMediaTypes() as $type)
                                        <flux:badge size="sm" wire:key="list-{{ $connection->uuid }}-{{ $type->value }}">{{ $type->label() }}</flux:badge>
                                    @endforeach
                                </div>
                            @endif
                        </flux:table.cell>
                        <flux:table.cell class="max-w-xs whitespace-normal">
                            <flux:badge size="sm" :color="$connection->status->color()">{{ $connection->status->label() }}</flux:badge>
                            @if ($health->detail)
                                <flux:text size="sm" class="mt-1 {{ $health->needsAttention ? 'text-red-600 dark:text-red-400' : '' }}" data-test="connection-detail">{{ $health->detail }}</flux:text>
                            @endif
                        </flux:table.cell>
                        <flux:table.cell>
                            <div>{{ $this->scheduleSummary($connection) }}</div>
                            <flux:text size="sm" data-test="retention-summary">{{ $connection->retentionSummary() }}</flux:text>
                            @if ($connection->isConnected() && $connection->next_backup_at)
                                <flux:text size="sm">{{ __('Next backup') }} <x-local-time :at="$connection->next_backup_at" relative /></flux:text>
                            @endif
                        </flux:table.cell>
                        <flux:table.cell align="end">
                            <div class="flex items-center justify-end gap-2">
                                @if ($connection->isConnected())
                                    <flux:button size="sm" icon="arrow-path" wire:click="backUp(@js($connection->uuid))" data-test="back-up-{{ $connection->uuid }}">{{ __('Back up') }}</flux:button>
                                @else
                                    <flux:button size="sm" variant="primary" icon="link" wire:click="startReconnect(@js($connection->uuid))" data-test="reconnect-{{ $connection->uuid }}">{{ __('Reconnect') }}</flux:button>
                                @endif

                                <flux:dropdown align="end">
                                    <flux:button size="sm" variant="ghost" icon="ellipsis-horizontal" :aria-label="__('More actions')" data-test="actions-{{ $connection->uuid }}" />

                                    <flux:menu>
                                        <flux:menu.item icon="pencil-square" wire:click="edit(@js($connection->uuid))" data-test="edit-{{ $connection->uuid }}">{{ __('Rename and schedule') }}</flux:menu.item>

                                        @if ($connection->isConnected())
                                            <flux:menu.item icon="link" wire:click="startReconnect(@js($connection->uuid))" data-test="reconnect-{{ $connection->uuid }}">{{ __('Reconnect') }}</flux:menu.item>
                                        @endif

                                        <flux:menu.separator />

                                        @if ($connection->status !== ConnectionStatus::Disconnected)
                                            <flux:menu.item variant="danger" icon="link-slash" wire:click="confirmDisconnect(@js($connection->uuid))" data-test="disconnect-{{ $connection->uuid }}">{{ __('Disconnect') }}</flux:menu.item>
                                            <flux:menu.item variant="danger" icon="trash" wire:click="confirmRemove(@js($connection->uuid))" data-test="remove-{{ $connection->uuid }}">{{ __('Disconnect & Remove') }}</flux:menu.item>
                                        @else
                                            <flux:menu.item variant="danger" icon="trash" wire:click="confirmRemove(@js($connection->uuid))" data-test="remove-{{ $connection->uuid }}">{{ __('Remove') }}</flux:menu.item>
                                        @endif
                                    </flux:menu>
                                </flux:dropdown>
                            </div>
                        </flux:table.cell>
                    </flux:table.row>
                @endforeach
            </flux:table.rows>
        </flux:table>
    @endif

    @foreach ($this->providerNotes as $providerName => $note)
        <flux:callout icon="information-circle" class="mt-6 max-w-3xl" wire:key="note-{{ $providerName }}" data-test="provider-note">
            <flux:callout.heading>{{ __('About :provider backups', ['provider' => $providerName]) }}</flux:callout.heading>
            <flux:callout.text>{{ $note }}</flux:callout.text>
        </flux:callout>
    @endforeach

    <flux:modal name="add-account" wire:close="dismissPairing" :dismissible="false" :escapable="false" class="w-full max-w-xl" data-test="add-account-modal">
        @if ($this->pendingAuthorization)
            <div wire:poll.{{ $this->pendingAuthorization->polling_interval }}s="pollPairing" class="space-y-6" data-test="pairing-panel">
                <flux:heading size="lg">
                    @if ($this->pendingAuthorization->connection)
                        {{ __('Reconnect :username in :provider', ['username' => $this->pendingAuthorization->connection->username, 'provider' => $this->pendingProviderName]) }}
                    @else
                        {{ __('Approve the connection in :provider', ['provider' => $this->pendingProviderName]) }}
                    @endif
                </flux:heading>

                <div class="space-y-4">
                    <div class="rounded-lg bg-zinc-100 px-4 py-3 text-center font-mono text-3xl tracking-widest dark:bg-zinc-900" data-test="user-code">{{ $this->pendingAuthorization->displayUserCode() }}</div>

                    <div class="text-center">
                        <flux:link :href="$this->pendingAuthorization->verification_uri_complete ?: $this->pendingAuthorization->verification_uri" target="_blank" rel="noopener noreferrer" class="font-medium" data-test="open-authentication-page">{{ __('Open the Authentication page') }}</flux:link>
                    </div>
                </div>

                <div class="flex flex-col items-center gap-3 text-center">
                    <flux:icon.loading class="size-10" />

                    <div class="space-y-1">
                        <flux:text data-test="pairing-waiting">{{ __('Waiting for your approval. This page checks automatically.') }}</flux:text>
                        <flux:text size="sm">{{ __('The code expires :time.', ['time' => $this->pendingAuthorization->expires_at->diffForHumans()]) }}</flux:text>
                    </div>
                </div>

                <div class="space-y-2 border-t border-zinc-200 pt-4 dark:border-zinc-700" data-test="manual-steps">
                    <flux:heading size="sm">{{ __('Manual steps') }}</flux:heading>

                    <ol class="list-decimal space-y-1 ps-5 text-sm">
                        <li>
                            {{ __('Open') }}
                            <flux:link :href="$this->pendingAuthorization->verification_uri" target="_blank" rel="noopener noreferrer" data-test="verification-uri">{{ $this->pendingAuthorization->verification_uri }}</flux:link>
                        </li>
                        <li>
                            @if ($this->pendingAuthorization->connection)
                                {{ __('Sign in to the account :username, because only that account can be reconnected here.', ['username' => $this->pendingAuthorization->connection->username]) }}
                            @else
                                {{ __('Sign in to the account you want to back up.') }}
                            @endif
                        </li>
                        <li>{{ __('Enter the code above and choose Allow.') }}</li>
                    </ol>
                </div>

                <flux:button wire:click="cancelPairing" variant="ghost" size="sm" data-test="cancel-pairing">{{ __('Cancel') }}</flux:button>
            </div>
        @else
            <div class="space-y-6" data-test="provider-choices">
                <div>
                    <flux:heading size="lg">{{ __('Add an account') }}</flux:heading>
                    <flux:text class="mt-1">{{ __('Choose where the account is.') }}</flux:text>
                </div>

                <div class="grid grid-cols-3 gap-3" wire:loading.class="pointer-events-none" wire:target="startPairing">
                    @foreach ($this->providerChoices as $choice)
                        <button
                            type="button"
                            wire:key="provider-{{ $choice['identifier'] }}"
                            @if ($choice['enabled'])
                                wire:click="startPairing(@js($choice['identifier']))"
                            @else
                                disabled
                                title="{{ __('Coming soon') }}"
                            @endif
                            @class([
                                'relative flex flex-col items-center gap-3 rounded-xl border border-zinc-200 p-4 text-center dark:border-zinc-700',
                                'transition hover:border-accent hover:bg-zinc-50 dark:hover:bg-zinc-700/50' => $choice['enabled'],
                                'cursor-not-allowed opacity-50 grayscale' => ! $choice['enabled'],
                            ])
                            data-test="provider-{{ $choice['identifier'] }}"
                        >
                            <span class="relative">
                                @if ($choice['logo'])
                                    <img src="{{ $choice['logo'] }}" alt="" class="size-14 rounded-lg object-contain" />
                                @else
                                    <flux:icon.user-circle class="size-14 text-zinc-400" />
                                @endif

                                @if ($choice['tagline'])
                                    <flux:icon.sparkles variant="solid" class="absolute -end-3 -top-2 size-5 animate-pulse text-amber-400 motion-reduce:animate-none" aria-hidden="true" data-test="provider-sparkles-{{ $choice['identifier'] }}" />
                                    <flux:icon.sparkles variant="solid" class="absolute -start-3 bottom-0 size-3.5 animate-pulse text-amber-300 [animation-delay:500ms] motion-reduce:animate-none" aria-hidden="true" />
                                @endif
                            </span>

                            <span class="flex flex-col items-center gap-0.5">
                                <span @class(['text-sm text-zinc-900 dark:text-white', 'font-bold' => $choice['tagline'], 'font-medium' => ! $choice['tagline']])>{{ $choice['name'] }}</span>

                                @if ($choice['tagline'])
                                    <span class="inline-flex items-center gap-1 text-xs font-medium text-amber-600 dark:text-amber-400" data-test="provider-tagline-{{ $choice['identifier'] }}">
                                        <flux:icon.sparkles variant="micro" class="size-3" aria-hidden="true" />
                                        {{ $choice['tagline'] }}
                                    </span>
                                @endif
                            </span>

                            @if ($choice['enabled'])
                                <span wire:loading.flex wire:target="startPairing(@js($choice['identifier']))" class="absolute inset-0 items-center justify-center rounded-xl bg-white/75 dark:bg-zinc-800/75" data-test="provider-loading-{{ $choice['identifier'] }}">
                                    <flux:icon.loading class="size-8" />
                                    <span class="sr-only">{{ __('Contacting :provider…', ['provider' => $choice['name']]) }}</span>
                                </span>
                            @endif
                        </button>
                    @endforeach
                </div>
            </div>
        @endif
    </flux:modal>

    <flux:modal name="disconnect-account" class="w-full max-w-md" data-test="disconnect-modal">
        @if ($this->connectionToDisconnect)
            <div class="space-y-6">
                <div>
                    <flux:heading size="lg">{{ __('Disconnect this account?') }}</flux:heading>
                    <flux:text class="mt-1">{{ $this->connectionToDisconnect->display_name ?? $this->connectionToDisconnect->username }}</flux:text>
                </div>

                <flux:text>{{ __('Its stored credentials are deleted and it is no longer backed up. Existing backups are kept, and the authorization on the provider\'s side is not revoked.') }}</flux:text>

                <div class="flex justify-end gap-2">
                    <flux:modal.close>
                        <flux:button variant="ghost">{{ __('Cancel') }}</flux:button>
                    </flux:modal.close>
                    <flux:button variant="danger" wire:click="disconnect(@js($this->connectionToDisconnect->uuid))" data-test="confirm-disconnect">{{ __('Disconnect') }}</flux:button>
                </div>
            </div>
        @endif
    </flux:modal>

    <flux:modal name="remove-account" class="w-full max-w-md" data-test="remove-modal">
        @if ($this->connectionToRemove)
            @php
                $removing = $this->connectionToRemove;
                $summary = $this->removalSummary;
            @endphp

            <div class="space-y-6">
                <div class="space-y-2">
                    <flux:heading size="lg">{{ $removing->status === ConnectionStatus::Disconnected ? __('Remove this account?') : __('Disconnect and remove this account?') }}</flux:heading>
                    <x-connection-label :connection="$removing" />
                </div>

                <flux:callout variant="danger" icon="exclamation-triangle" :heading="__('All the data related to this account will be deleted.')" data-test="remove-warning">
                    <flux:callout.text>
                        @if ($summary['snapshots'] > 0)
                            {{ trans_choice('Its :count snapshot (:size) will be deleted for good.|Its :count snapshots (:size) will be deleted for good.', $summary['snapshots'], ['size' => $summary['storage']]) }}
                        @endif
                        {{ __('This cannot be undone.') }}
                        @if ($removing->status !== ConnectionStatus::Disconnected)
                            {{ __('Its stored credentials are deleted too, and the authorization on the provider\'s side is not revoked.') }}
                        @endif
                    </flux:callout.text>
                </flux:callout>

                @if ($summary['snapshots'] > 0)
                    <flux:text data-test="remove-copy-prompt">
                        {{ __('If you plan to keep these backups, copy the snapshot files first.') }}
                        <flux:link :href="route('snapshots.index', ['connection' => $removing->uuid])" wire:navigate data-test="remove-snapshots-link">{{ __('Open its snapshots to download them') }}</flux:link>
                    </flux:text>
                @endif

                <div class="flex justify-end gap-2">
                    <flux:modal.close>
                        <flux:button variant="ghost">{{ __('Cancel') }}</flux:button>
                    </flux:modal.close>
                    <flux:button variant="danger" wire:click="removeAccount" data-test="confirm-remove">{{ $removing->status === ConnectionStatus::Disconnected ? __('Remove') : __('Disconnect & Remove') }}</flux:button>
                </div>
            </div>
        @endif
    </flux:modal>

    <flux:modal name="connection-settings" class="w-full max-w-md">
        @if ($this->editedConnection)
            <form wire:submit="saveSettings" class="space-y-6" data-test="settings-form">
                <div>
                    <flux:heading size="lg">{{ __('Rename and schedule') }}</flux:heading>
                    <flux:text class="mt-1">{{ $this->editedConnection->username }}</flux:text>
                </div>

                <flux:input wire:model="displayName" :label="__('Display name')" :placeholder="$this->editedConnection->username" :description="__('Optional. Shown instead of the username.')" />

                @if (count($this->availableMediaTypes) > 1)
                    <flux:checkbox.group wire:model.live="mediaTypes" :label="__('Lists to back up')" :description="__('Each list has its own snapshots, kept apart from the others. Keep at least one.')" data-test="media-types">
                        @foreach ($this->availableMediaTypes as $type)
                            <flux:checkbox :value="$type->value" :label="$type->label()" :disabled="count($mediaTypes) === 1 && in_array($type->value, $mediaTypes, true)" wire:key="media-type-{{ $type->value }}" data-test="media-type-{{ $type->value }}" />
                        @endforeach
                    </flux:checkbox.group>

                    <flux:error name="mediaTypes" />
                @endif

                <flux:select wire:model.live="schedule" :label="__('Backup schedule')">
                    @foreach (BackupSchedule::cases() as $option)
                        <flux:select.option :value="$option->value">{{ $option->label() }}</flux:select.option>
                    @endforeach
                </flux:select>

                @if ($schedule !== BackupSchedule::Manual->value)
                    <flux:input wire:model="scheduleTime" type="time" :label="__('Backup time')" :description="__('Backups run at this time of day.')" />

                    <flux:select wire:model="scheduleTimezone" :label="__('Timezone')">
                        <flux:select.option value="">{{ __('Application default (:timezone)', ['timezone' => app(BackupSettings::class)->timezone()]) }}</flux:select.option>
                        @foreach ($this->timezones as $identifier => $label)
                            <flux:select.option :value="$identifier">{{ $label }}</flux:select.option>
                        @endforeach
                    </flux:select>
                @endif

                <div class="space-y-4">
                    <flux:heading size="sm">{{ __('Retention') }}</flux:heading>

                    <flux:input wire:model="keepLast" type="number" min="1" inputmode="numeric" :label="__('Keep only the latest snapshots')" :placeholder="__('All of them')" :description="__('Leave empty to keep every snapshot.')" />

                    <flux:input wire:model="maxAgeDays" type="number" min="1" inputmode="numeric" :label="__('Delete snapshots older than, in days')" :placeholder="__('Never')" :description="__('Leave empty to never delete by age. With both set, a snapshot goes once it falls outside either. The latest two versions are always kept.')" />
                </div>

                <div class="flex justify-end gap-2">
                    <flux:modal.close>
                        <flux:button variant="ghost">{{ __('Cancel') }}</flux:button>
                    </flux:modal.close>
                    <flux:button type="submit" variant="primary" data-test="save-settings">{{ __('Save') }}</flux:button>
                </div>
            </form>
        @endif
    </flux:modal>
</section>
