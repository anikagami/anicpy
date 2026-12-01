<?php

use App\Http\Controllers\LogDownloadController;
use App\Http\Controllers\SettingsController;
use App\Http\Middleware\AuthenticateAccount;
use App\Http\Middleware\EnsureAccountsAreEnabled;
use Illuminate\Support\Facades\Route;

Route::middleware([AuthenticateAccount::class])->group(function () {
    Route::get('settings', SettingsController::class);

    Route::livewire('settings/backups', 'pages::settings.backups')->name('backup-settings.edit');
    Route::livewire('settings/appearance', 'pages::settings.appearance')->name('appearance.edit');
    Route::livewire('settings/logs', 'pages::settings.logs')->name('logs.index');
    Route::get('settings/logs/{file}/download', LogDownloadController::class)->where('file', '[A-Za-z0-9._-]+')->name('logs.download');

    Route::middleware([EnsureAccountsAreEnabled::class])->group(function () {
        Route::livewire('settings/profile', 'pages::settings.profile')->name('profile.edit');

        Route::livewire('settings/security', 'pages::settings.security')
            ->middleware([
                'password.confirm',
            ])
            ->name('security.edit');
    });
});
