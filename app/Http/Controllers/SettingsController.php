<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\RedirectResponse;

/**
 * Sends the bare settings address to the first settings page the visitor has.
 *
 * Without accounts the profile page does not exist, so the first page is the backup settings.
 */
class SettingsController extends Controller
{
    /**
     * Redirect to the first settings page.
     */
    public function __invoke(): RedirectResponse
    {
        return redirect()->route(User::accountsAreEnabled() ? 'profile.edit' : 'backup-settings.edit');
    }
}
