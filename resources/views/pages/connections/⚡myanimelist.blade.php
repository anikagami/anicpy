<?php

use App\Integrations\MyAnimeList\MyAnimeListAuthentication;
use App\Integrations\Pairing\ConnectionReauthorizer;
use App\Models\Connection;
use App\Models\ProviderConfiguration;
use Flux\Flux;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('MyAnimeList')] class extends Component {
    /**
     * Where the administrator creates their own MyAnimeList app, since no installation shares one.
     */
    private const APP_REGISTRATION_URL = 'https://myanimelist.net/apiconfig';

    /**
     * The name suggested for the app.
     */
    private const APP_NAME = 'My backup app';

    /**
     * The UUID of the connection the page was opened to reconnect, if it was. For now saving only saves the app, and the
     * account is reconnected from the connections page. The browser cannot change it.
     */
    #[Locked]
    public ?string $reconnectingConnection = null;

    /**
     * The kind of app being set up: "web", which has a client secret, or "other", a public app with a client ID only.
     */
    public string $appType = 'other';

    public string $clientId = '';

    /**
     * The client secret of a "web" app. It is filled in with the saved secret, decrypted when the page is opened, so that
     * the field shows it masked and its eye can reveal it.
     */
    public string $clientSecret = '';

    public string $callbackUrl = '';

    /**
     * Fill the form in with the saved app, its secret included. The redirect address starts as the one this
     * application is reached at, which is what the app has to register.
     */
    public function mount(): void
    {
        $saved = $this->savedApp();

        $this->appType = $saved?->hasStoredClientSecret() ? 'web' : 'other';
        $this->clientId = (string) $saved?->client_id;
        $this->clientSecret = $saved?->hasClientSecret() ? (string) $saved->client_secret : '';
        $this->callbackUrl = $saved?->callback_url ?: route('oauth.callback', ['provider' => MyAnimeListAuthentication::PROVIDER]);

        $uuid = request()->query('connection');

        $this->reconnectingConnection = is_string($uuid) && $this->connectionToReconnect($uuid) !== null ? $uuid : null;
    }

    /**
     * Get where the administrator creates the app.
     */
    #[Computed]
    public function registrationUrl(): string
    {
        return self::APP_REGISTRATION_URL;
    }

    /**
     * Get the name suggested for the app.
     */
    #[Computed]
    public function appName(): string
    {
        return self::APP_NAME;
    }

    /**
     * Get the description suggested for the app.
     *
     * MyAnimeList asks for 50 to 500 characters and does not support special characters, so it is plain words with
     * commas and full stops only.
     */
    #[Computed]
    public function appDescription(): string
    {
        return __('My self hosted animelist backup app for my own use');
    }

    /**
     * Get the homepage address suggested for the app, which is where this application is reached.
     */
    #[Computed]
    public function homepageUrl(): string
    {
        return rtrim(url('/'), '/').'/';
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
     * Get whether an app is already saved, so that what is entered replaces it.
     */
    #[Computed]
    public function isSaved(): bool
    {
        return filled($this->savedApp()?->client_id);
    }

    /**
     * Get the accounts connected with the saved app, which have to be reconnected when its client ID changes or the
     * app is reset.
     *
     * @return Collection<int, Connection>
     */
    #[Computed]
    public function connectedAccounts(): Collection
    {
        return app(ConnectionReauthorizer::class)->connectedAccounts(MyAnimeListAuthentication::PROVIDER);
    }

    /**
     * Save the app's client ID, client secret and redirect address. For now that is all it does: the account is
     * authorized from the connections page once the app is saved.
     *
     * Changing the client ID of a saved app makes the accounts connected with it unusable, so when there are any the
     * administrator is asked to confirm first, and nothing is saved until they do.
     *
     * The secret is encrypted when it is saved and read back into the form when the page is opened, so a web app always
     * has one in the field and clearing it is refused. An "other" app has no secret, so choosing it removes one that was
     * saved.
     */
    public function save(): void
    {
        $validated = $this->validatedApp();

        if ($this->replacesClientId($validated['clientId']) && $this->connectedAccounts->isNotEmpty()) {
            Flux::modal('change-client')->show();

            return;
        }

        $this->saveApp($validated);
    }

    /**
     * Save the app after the administrator confirmed that the accounts connected with it have to be reconnected.
     *
     * The accounts that are flagged are the ones connected when this runs, not the ones the confirmation listed.
     */
    public function confirmSave(): void
    {
        $this->saveApp($this->validatedApp());

        Flux::modal('change-client')->close();
    }

    /**
     * Delete the saved app and empty the form, so that the app can be set up again from the start. Accounts that were
     * connected with it are kept, but they are flagged as needing reauthorization, because only an app saved later can
     * reconnect them.
     */
    public function resetApp(): void
    {
        $flagged = DB::transaction(function (): int {
            ProviderConfiguration::query()->where('provider', MyAnimeListAuthentication::PROVIDER)->delete();

            return app(ConnectionReauthorizer::class)->requireReauthorization(MyAnimeListAuthentication::PROVIDER);
        });

        unset($this->connectedAccounts);

        $this->appType = 'other';
        $this->clientId = '';
        $this->clientSecret = '';
        $this->callbackUrl = route('oauth.callback', ['provider' => MyAnimeListAuthentication::PROVIDER]);

        unset($this->isSaved);

        $this->resetValidation();

        $this->dispatch('mal-app-reset');

        Flux::modal('reset-app')->close();
        Flux::toast(
            text: $flagged === 0
                ? __('Reset the MyAnimeList app.')
                : trans_choice('Reset the MyAnimeList app. :count account has to be reconnected.|Reset the MyAnimeList app. :count accounts have to be reconnected.', $flagged),
            variant: 'success',
        );
    }

    /**
     * Validate the form and get what was entered.
     *
     * @return array{appType: string, clientId: string, clientSecret: string|null, callbackUrl: string}
     */
    private function validatedApp(): array
    {
        return $this->validate([
            'appType' => ['required', Rule::in(['web', 'other'])],
            'clientId' => ['required', 'string', 'max:255'],
            'clientSecret' => [$this->appType === 'web' ? 'required' : 'nullable', 'string', 'max:512'],
            'callbackUrl' => ['required', 'string', 'url:http,https', 'max:2048'],
        ], attributes: [
            'appType' => __('app type'),
            'clientId' => __('client ID'),
            'clientSecret' => __('client secret'),
            'callbackUrl' => __('redirect URL'),
        ]);
    }

    /**
     * Determine whether saving the client ID would replace the one of the saved app, which is what invalidates the
     * tokens of the accounts connected with it. The secret and the redirect address do not: a token that was issued
     * stays valid when they change.
     */
    private function replacesClientId(string $clientId): bool
    {
        $saved = $this->savedApp()?->client_id;

        return filled($saved) && $saved !== trim($clientId);
    }

    /**
     * Save the validated app, and flag the accounts connected with it as needing reauthorization when its client ID
     * was replaced. The app and the flags are saved together, so that neither can be left without the other.
     *
     * @param  array{appType: string, clientId: string, clientSecret: string|null, callbackUrl: string}  $validated
     */
    private function saveApp(array $validated): void
    {
        $values = [
            'client_id' => trim($validated['clientId']),
            'client_secret' => $validated['appType'] === 'web' ? trim((string) $validated['clientSecret']) : null,
            'callback_url' => trim($validated['callbackUrl']),
        ];

        $flagged = DB::transaction(function () use ($values): int {
            $replacesClientId = $this->replacesClientId($values['client_id']);

            ProviderConfiguration::query()->updateOrCreate(['provider' => MyAnimeListAuthentication::PROVIDER], $values);

            return $replacesClientId ? app(ConnectionReauthorizer::class)->requireReauthorization(MyAnimeListAuthentication::PROVIDER) : 0;
        });

        unset($this->isSaved, $this->connectedAccounts);

        $this->dispatch('mal-app-saved');

        Flux::toast(
            text: $flagged === 0
                ? __('Saved the MyAnimeList app.')
                : trans_choice('Saved the MyAnimeList app. :count account has to be reconnected.|Saved the MyAnimeList app. :count accounts have to be reconnected.', $flagged),
            variant: 'success',
        );
    }

    private function savedApp(): ?ProviderConfiguration
    {
        return ProviderConfiguration::query()->where('provider', MyAnimeListAuthentication::PROVIDER)->first();
    }

    private function connectionToReconnect(string $uuid): ?Connection
    {
        return Connection::query()->where('uuid', $uuid)->where('provider', MyAnimeListAuthentication::PROVIDER)->first();
    }
}; ?>

<section class="w-full">
    <x-page-heading
        :title="__('Set up your MyAnimeList app')"
        :subtitle="$this->reconnecting ? __('Reconnect :username with your own app.', ['username' => $this->reconnecting->username]) : __('Connect a MyAnimeList account with your own app.')"
    />

    <form wire:submit="save" class="max-w-2xl space-y-10" data-test="provider-app-form">
        <div class="space-y-4" data-test="step-create">
            <div>
                <flux:heading size="lg">{{ __('1. Create the app on MyAnimeList') }}</flux:heading>
                <flux:text class="mt-1">
                    {{ __('Open the') }}
                    <flux:link :href="$this->registrationUrl" target="_blank" rel="noopener noreferrer" data-test="app-registration-link">{{ __('MyAnimeList API settings') }}</flux:link>,
                    {{ __('choose Create ID and fill in the form with whatever app name and description you want. Below are just examples.') }}
                </flux:text>
            </div>

            <div class="divide-y divide-zinc-200 rounded-lg border border-zinc-200 dark:divide-zinc-700 dark:border-zinc-700" data-test="app-values">
                <x-copy-field :label="__('App Name')" data-test="field-app-name">{{ $this->appName }}</x-copy-field>

                <x-copy-field :label="__('App Type')" :hint="__('The type chosen in step 2 below. Other needs no client secret and it\'s simpler to set up. If it won\'t work for you, then try creating a web app.')" :copyable="false" data-test="field-app-type"><span x-text="$wire.appType">{{ $appType }}</span></x-copy-field>

                <x-copy-field :label="__('App Description')" :hint="__('MyAnimeList asks for 50 to 500 characters and does not support special characters. This text fits, and you can change it.')" data-test="field-app-description">{{ $this->appDescription }}</x-copy-field>

                <x-copy-field :label="__('App Redirect URL')" :hint="__('The URL of this app. If the URL above is not correct, copy it from your browser address bar and replace /connections/myanimelist with /oauth/mal/callback')" data-test="field-redirect-url"><span x-text="$wire.callbackUrl">{{ $callbackUrl }}</span></x-copy-field>

                <x-copy-field :label="__('Homepage URL')" :hint="__('MyAnimeList asks you to update it once the app is published. For an app only you use, it can stay as it is.')" data-test="field-homepage-url">{{ $this->homepageUrl }}</x-copy-field>
            </div>

            <flux:text size="sm" data-test="app-other-fields">{{ __('Choose non-commercial and hobbyist for the other required fields, and give your own name. The logo, privacy policy and terms URLs can stay empty.') }}</flux:text>
        </div>

        <div class="space-y-6" data-test="step-details">
            <div>
                <flux:heading size="lg">{{ __('2. Enter the app\'s details here') }}</flux:heading>
                <flux:text class="mt-1">{{ __('Once MyAnimeList has created the app, it shows its client ID, and its client secret for a Web app.') }}</flux:text>
            </div>

            <flux:radio.group wire:model.live="appType" :label="__('App type')" :description="__('The App Type you gave the app on MyAnimeList.')" label:class="justify-self-start" class="[&_[data-flux-label]]:justify-self-start" data-test="app-type">
                <flux:radio value="other" :label="__('Other')" :description="__('A public app with a client ID only, and no client secret.')" data-test="app-type-other" />
                <flux:radio value="web" :label="__('Web')" :description="__('A confidential app with a client ID and a client secret.')" data-test="app-type-web" />
            </flux:radio.group>

            <flux:input wire:model="callbackUrl" type="url" :label="__('Redirect URL')" :description="__('The address you registered above. Change it only if you reach this application at another address.')" data-test="callback-url" />

            <flux:input wire:model="clientId" type="password" viewable :label="__('Client ID')" autocomplete="off" data-test="client-id" />

            @if ($appType === 'web')
                <flux:input wire:model="clientSecret" type="password" viewable :label="__('Client secret')" autocomplete="new-password" data-test="client-secret" />
            @endif

            @if ($this->isSaved)
                <flux:text size="sm" data-test="app-change-note">{{ __('Accounts connected with the previous app have to be reconnected after its client ID changes.') }}</flux:text>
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
                <flux:text class="mt-2">{{ __('Saved MyAnimeList app data will be deleted.') }}</flux:text>

                @if ($this->connectedAccounts->isNotEmpty())
                    <flux:text class="mt-2" data-test="reset-reconnect-note">{{ trans_choice(':count connected account has to be reconnected once an app is saved again. What was backed up is kept.|:count connected accounts have to be reconnected once an app is saved again. What was backed up is kept.', $this->connectedAccounts->count()) }}</flux:text>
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
                <flux:text class="mt-2">{{ trans_choice('This account was authorized with the previous app, so it has to be reconnected once the client ID changes. Backups of it pause until then, and what was backed up is kept.|These accounts were authorized with the previous app, so they have to be reconnected once the client ID changes. Backups of them pause until then, and what was backed up is kept.', $this->connectedAccounts->count()) }}</flux:text>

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
