<?php

use App\Enums\MediaType;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\OAuthCallbackController;
use App\Http\Controllers\SnapshotDownloadController;
use App\Http\Middleware\AuthenticateAccount;
use App\Http\Middleware\EnsureAccountsAreEnabled;
use App\Http\Middleware\EnsureRegistrationIsOpen;
use Illuminate\Support\Facades\Route;
use Laravel\Fortify\Http\Controllers\RegisteredUserController;

Route::get('/', HomeController::class)->name('home');

Route::middleware([EnsureAccountsAreEnabled::class, EnsureRegistrationIsOpen::class, 'guest'])->group(function () {
    Route::get('register', [RegisteredUserController::class, 'create'])->name('register');
    Route::post('register', [RegisteredUserController::class, 'store'])->name('register.store');
});

Route::middleware([AuthenticateAccount::class])->group(function () {
    Route::livewire('dashboard', 'pages::dashboard')->name('dashboard');
    Route::livewire('connections', 'pages::connections.index')->name('connections.index');
    Route::livewire('connections/myanimelist', 'pages::connections.myanimelist')->name('connections.myanimelist');
    Route::livewire('connections/anilist', 'pages::connections.anilist')->name('connections.anilist');
    Route::get('oauth/{provider}/callback', OAuthCallbackController::class)->where('provider', '[a-z0-9_-]+')->name('oauth.callback');
    Route::livewire('anime-list', 'pages::media-list.index')->defaults('type', MediaType::Anime->value)->name('anime-list.index');
    Route::livewire('manga-list', 'pages::media-list.index')->defaults('type', MediaType::Manga->value)->name('manga-list.index');
    Route::livewire('snapshots', 'pages::snapshots.index')->name('snapshots.index');
    Route::livewire('snapshots/compare', 'pages::snapshots.compare')->name('snapshots.compare');
    Route::get('snapshots/{snapshot}/download', [SnapshotDownloadController::class, 'archive'])->name('snapshots.download');
    Route::get('snapshots/{snapshot}/download.json', [SnapshotDownloadController::class, 'json'])->name('snapshots.download.json');
    Route::livewire('sync-history', 'pages::sync-history.index')->name('sync-history.index');
});

require __DIR__.'/settings.php';
