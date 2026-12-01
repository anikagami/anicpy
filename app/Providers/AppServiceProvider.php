<?php

namespace App\Providers;

use App\Backup\BackupSettings;
use App\Http\Middleware\AuthenticateAccount;
use App\Integrations\Contracts\AuthenticationProvider;
use App\Integrations\Contracts\CredentialSupplier;
use App\Integrations\Contracts\MediaProvider;
use App\Integrations\ProviderRegistry;
use App\Integrations\StoredCredentialSupplier;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
use Livewire\Livewire;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(ProviderRegistry::class, function (Application $app): ProviderRegistry {
            $registry = new ProviderRegistry($app);

            /** @var array<string, array{retrieval: class-string<MediaProvider>, authentication: class-string<AuthenticationProvider>}> $providers */
            $providers = config('integrations.providers');

            foreach ($providers as $identifier => $implementations) {
                $registry->register((string) $identifier, $implementations['retrieval'], $implementations['authentication']);
            }

            return $registry;
        });

        $this->app->bind(CredentialSupplier::class, StoredCredentialSupplier::class);

        $this->app->scoped(BackupSettings::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureDefaults();
        $this->configureAccounts();
    }

    /**
     * Configure what depends on whether the installation runs with accounts.
     *
     * Livewire only checks again the middleware it is told to keep, so the one that asks for an account is on that
     * list: an action of a component is then refused on its update request once the session is signed out.
     */
    protected function configureAccounts(): void
    {
        Livewire::addPersistentMiddleware([AuthenticateAccount::class]);

        Blade::if('accountsEnabled', fn (): bool => User::accountsAreEnabled());
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );

        Password::defaults(fn (): Password => Password::min(8)
            ->mixedCase()
            ->numbers(),
        );
    }
}
