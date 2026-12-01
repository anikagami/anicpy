<?php

use App\Integrations\AniList\AniListAuthentication;
use App\Integrations\Pairing\ConnectionReauthorizer;
use App\Models\Connection;
use App\Models\ProviderConfiguration;
use Flux\Flux;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('AniList')] class extends Component {
    /**
     * Where the administrator creates their own AniList client, since no installation shares one.
     */
    private const APP_REGISTRATION_URL = 'https://anilist.co/settings/developer';

    /**
     * The name suggested for the client.
     */
    private const APP_NAME = 'My backup app';

    /**
     * The UUID of the connection the page was opened to reconnect, if it was. For now saving only saves the client, and the
     * account is reconnected from the connections page. The browser cannot change it.
     */
    #[Locked]
    public ?string $reconnectingConnection = null;

    public string $clientId = '';

    /**
     * The client secret. It is filled in with the saved secret, decrypted when the page is opened, so that the field
     * shows it masked and its eye can reveal it.
     */
    public string $clientSecret = '';

    public string $callbackUrl = '';

    /**
     * Fill the form in with the saved client, its secret included. The redirect address starts as the one this
     * application is reached at, which is what the client has to register.
     */
    public function mount(): void
    {
        $saved = $this->savedApp();

        $this->clientId = (string) $saved?->client_id;
        $this->clientSecret = $saved?->hasClientSecret() ? (string) $saved->client_secret : '';
        $this->callbackUrl = $saved?->callback_url ?: route('oauth.callback', ['provider' => AniListAuthentication::PROVIDER]);

        $uuid = request()->query('connection');

        $this->reconnectingConnection = is_string($uuid) && $this->connectionToReconnect($uuid) !== null ? $uuid : null;
    }

    /**
     * Get where the administrator creates the client.
     */
    #[Computed]
    public function registrationUrl(): string
    {
        return self::APP_REGISTRATION_URL;
    }

    /**
     * Get the name suggested for the client.
     */
    #[Computed]
    public function appName(): string
    {
        return self::APP_NAME;
    }

    /**
     * Get the account the page was opened to reconnect, if there is one.
     */
    #[Computed]
    public function reconnecting(): ?Connection
    {
        return $this->reconnectingConnection === null ? null : $this->connectionToReconnect($this->reconnectingConnection);
    }

    /**
     * Get whether a client is already saved, so that what is entered replaces it.
     */
    #[Computed]
    public function isSaved(): bool
    {
        return filled($this->savedApp()?->client_id);
    }

    /**
     * Get the accounts connected with the saved client, which have to be reconnected when its client ID changes or the
     * client is reset.
     *
     * @return Collection<int, Connection>
     */
    #[Computed]
    public function connectedAccounts(): Collection
    {
        return app(ConnectionReauthorizer::class)->connectedAccounts(AniListAuthentication::PROVIDER);
    }

    /**
     * Save the client's ID, secret and redirect address. For now that is all it does: the account is authorized from
     * the connections page once the client is saved.
     *
     * Changing the client ID of a saved client makes the accounts connected with it unusable, so when there are any the
     * administrator is asked to confirm first, and nothing is saved until they do.
     *
     * The secret is encrypted when it is saved and read back into the form when the page is opened. AniList's clients
     * are always confidential, so the field always needs one and clearing it is refused.
     */
    public function save(): void
    {
        $validated = $this->validatedClient();

        if ($this->replacesClientId($validated['clientId']) && $this->connectedAccounts->isNotEmpty()) {
            Flux::modal('change-client')->show();

            return;
        }

        $this->saveClient($validated);
    }

    /**
     * Save the client after the administrator confirmed that the accounts connected with it have to be reconnected.
     *
     * The accounts that are flagged are the ones connected when this runs, not the ones the confirmation listed.
     */
    public function confirmSave(): void
    {
        $this->saveClient($this->validatedClient());

        Flux::modal('change-client')->close();
    }

    /**
     * Delete the saved client and empty the form, so that the client can be set up again from the start. Accounts that
     * were connected with it are kept, but they are flagged as needing reauthorization, because only a client saved
     * later can reconnect them.
     */
    public function resetApp(): void
    {
        $flagged = DB::transaction(function (): int {
            ProviderConfiguration::query()->where('provider', AniListAuthentication::PROVIDER)->delete();

            return app(ConnectionReauthorizer::class)->requireReauthorization(AniListAuthentication::PROVIDER);
        });

        unset($this->connectedAccounts);

        $this->clientId = '';
        $this->clientSecret = '';
        $this->callbackUrl = route('oauth.callback', ['provider' => AniListAuthentication::PROVIDER]);

        unset($this->isSaved);

        $this->resetValidation();

        $this->dispatch('anilist-app-reset');

        Flux::modal('reset-app')->close();
        Flux::toast(
            text: $flagged === 0
                ? __('Reset the AniList client.')
                : trans_choice('Reset the AniList client. :count account has to be reconnected.|Reset the AniList client. :count accounts have to be reconnected.', $flagged),
            variant: 'success',
        );
    }

    /**
     * Validate the form and get what was entered.
     *
     * @return array{clientId: string, clientSecret: string, callbackUrl: string}
     */
    private function validatedClient(): array
    {
        return $this->validate([
            'clientId' => ['required', 'string', 'max:255'],
            'clientSecret' => ['required', 'string', 'max:512'],
            'callbackUrl' => ['required', 'string', 'url:http,https', 'max:2048'],
        ], attributes: [
            'clientId' => __('client ID'),
            'clientSecret' => __('client secret'),
            'callbackUrl' => __('redirect URL'),
        ]);
    }

    /**
     * Determine whether saving the client ID would replace the one of the saved client, which is what makes the accounts
     * connected with it unusable. The secret and the redirect address do not: a token that was issued stays valid when
     * they change.
     */
    private function replacesClientId(string $clientId): bool
    {
        $saved = $this->savedApp()?->client_id;

        return filled($saved) && $saved !== trim($clientId);
    }

    /**
     * Save the validated client, and flag the accounts connected with it as needing reauthorization when its client ID
     * was replaced. The client and the flags are saved together, so that neither can be left without the other.
     *
     * @param  array{clientId: string, clientSecret: string, callbackUrl: string}  $validated
     */
    private function saveClient(array $validated): void
    {
        $values = [
            'client_id' => trim($validated['clientId']),
            'client_secret' => trim($validated['clientSecret']),
            'callback_url' => trim($validated['callbackUrl']),
        ];

        $flagged = DB::transaction(function () use ($values): int {
            $replacesClientId = $this->replacesClientId($values['client_id']);

            ProviderConfiguration::query()->updateOrCreate(['provider' => AniListAuthentication::PROVIDER], $values);

            return $replacesClientId ? app(ConnectionReauthorizer::class)->requireReauthorization(AniListAuthentication::PROVIDER) : 0;
        });

        unset($this->isSaved, $this->connectedAccounts);

        $this->dispatch('anilist-app-saved');

        Flux::toast(
            text: $flagged === 0
                ? __('Saved the AniList client.')
                : trans_choice('Saved the AniList client. :count account has to be reconnected.|Saved the AniList client. :count accounts have to be reconnected.', $flagged),
            variant: 'success',
        );
    }

    private function savedApp(): ?ProviderConfiguration
    {
        return ProviderConfiguration::query()->where('provider', AniListAuthentication::PROVIDER)->first();
    }

    private function connectionToReconnect(string $uuid): ?Connection
    {
        return Connection::query()->where('uuid', $uuid)->where('provider', AniListAuthentication::PROVIDER)->first();
    }
}; ?>

<section class="w-full">
    <x-page-heading
        :title="__('Set up your AniList client')"
        :subtitle="$this->reconnecting ? __('Reconnect :username with your own client.', ['username' => $this->reconnecting->username]) : __('Connect an AniList account with your own client.')"
    />

    <form wire:submit="save" class="max-w-2xl space-y-10" data-test="provider-app-form">
        <div class="space-y-4" data-test="step-create">
            <div>
                <flux:heading size="lg">{{ __('1. Create the client on AniList') }}</flux:heading>
                <flux:text class="mt-1">
                    {{ __('Open the') }}
                    <flux:link :href="$this->registrationUrl" target="_blank" rel="noopener noreferrer" data-test="app-registration-link">{{ __('AniList developer settings') }}</flux:link>,
                    {{ __('choose Create New Client and fill in its two fields. Below are just examples.') }}
                </flux:text>
            </div>

            <div class="divide-y divide-zinc-200 rounded-lg border border-zinc-200 dark:divide-zinc-700 dark:border-zinc-700" data-test="app-values">
                <x-copy-field :label="__('Name')" data-test="field-app-name">{{ $this->appName }}</x-copy-field>

                <x-copy-field :label="__('Redirect URL')" :hint="__('The URL of this app. AniList only accepts it character for character. If the URL above is not correct, copy it from your browser address bar and replace /connections/anilist with /oauth/anilist/callback')" data-test="field-redirect-url"><span x-text="$wire.callbackUrl">{{ $callbackUrl }}</span></x-copy-field>
            </div>
        </div>

        <div class="space-y-6" data-test="step-details">
            <div>
                <flux:heading size="lg">{{ __('2. Enter the client\'s details here') }}</flux:heading>
                <flux:text class="mt-1">{{ __('Once AniList has created the client, it shows its client ID and client secret.') }}</flux:text>
            </div>

            <flux:input wire:model="callbackUrl" type="url" :label="__('Redirect URL')" :description="__('The address you registered above. Change it only if you reach this application at another address.')" data-test="callback-url" />

            <flux:input wire:model="clientId" type="password" viewable :label="__('Client ID')" autocomplete="off" data-test="client-id" />

            <flux:input wire:model="clientSecret" type="password" viewable :label="__('Client secret')" autocomplete="new-password" data-test="client-secret" />

            <flux:text size="sm" data-test="token-note">{{ __('AniList access tokens last a year and cannot be renewed. When one expires, the account is shown as needing reauthorization, and reconnecting it takes one click.') }}</flux:text>

            @if ($this->isSaved)
                <flux:text size="sm" data-test="app-change-note">{{ __('Accounts connected with the previous client have to be reconnected after its client ID changes.') }}</flux:text>
            @endif
        </div>

        <div class="flex items-center justify-between gap-2">
            <div>
                @if ($this->isSaved)
                    <flux:modal.trigger name="reset-app">
                        <flux:button type="button" variant="ghost" class="text-red-600! hover:text-red-700! dark:text-red-400! dark:hover:text-red-300!" data-test="reset-app">{{ __('Reset') }}</flux:button>
                    </flux:modal.trigger>
                @endif
            </div>

            <div class="flex gap-2">
                <flux:button :href="route('connections.index')" variant="ghost" wire:navigate data-test="cancel-app">{{ __('Cancel') }}</flux:button>
                <flux:button type="submit" variant="primary" data-test="save-provider-app">{{ __('Save') }}</flux:button>

                @if ($this->isSaved)
                    <flux:button :href="route('connections.index', ['add' => 1])" icon="plus" wire:navigate data-test="add-account">{{ __('Add account') }}</flux:button>
                @endif
            </div>
        </div>
    </form>

    <flux:modal name="reset-app" class="w-full max-w-md" data-test="reset-app-modal">
        <div class="space-y-6">
            <div>
                <flux:heading size="lg">{{ __('Are you sure you want to reset?') }}</flux:heading>
                <flux:text class="mt-2">{{ __('Saved AniList client data will be deleted.') }}</flux:text>

                @if ($this->connectedAccounts->isNotEmpty())
                    <flux:text class="mt-2" data-test="reset-reconnect-note">{{ trans_choice(':count connected account has to be reconnected once a client is saved again. What was backed up is kept.|:count connected accounts have to be reconnected once a client is saved again. What was backed up is kept.', $this->connectedAccounts->count()) }}</flux:text>
                @endif
            </div>

            <div class="flex justify-end gap-2">
                <flux:modal.close>
                    <flux:button variant="ghost">{{ __('Cancel') }}</flux:button>
                </flux:modal.close>
                <flux:button variant="danger" wire:click="resetApp" data-test="confirm-reset-app">{{ __('Reset') }}</flux:button>
            </div>
        </div>
    </flux:modal>

    <flux:modal name="change-client" class="w-full max-w-md" data-test="change-client-modal">
        <div class="space-y-6">
            <div>
                <flux:heading size="lg">{{ __('Change the client ID?') }}</flux:heading>
                <flux:text class="mt-2">{{ trans_choice('This account was authorized with the previous client, so it has to be reconnected once the client ID changes. Backups of it pause until then, and what was backed up is kept.|These accounts were authorized with the previous client, so they have to be reconnected once the client ID changes. Backups of them pause until then, and what was backed up is kept.', $this->connectedAccounts->count()) }}</flux:text>

                <ul class="mt-3 space-y-2" data-test="change-client-accounts">
                    @foreach ($this->connectedAccounts as $account)
                        <li wire:key="change-client-{{ $account->uuid }}"><x-connection-label :connection="$account" /></li>
                    @endforeach
                </ul>
            </div>

            <div class="flex justify-end gap-2">
                <flux:modal.close>
                    <flux:button variant="ghost">{{ __('Cancel') }}</flux:button>
                </flux:modal.close>
                <flux:button variant="primary" wire:click="confirmSave" data-test="confirm-change-client">{{ __('Save anyway') }}</flux:button>
            </div>
        </div>
    </flux:modal>
</section>
