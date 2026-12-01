<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Sends a visitor of the bare address to the login page, or to the dashboard when there is nothing to sign in to.
 *
 * That is the case for the signed-in administrator and for every visitor of an installation without accounts.
 */
class HomeController extends Controller
{
    /**
     * Redirect to the page the visitor can use.
     */
    public function __invoke(Request $request): RedirectResponse
    {
        $mustSignIn = User::accountsAreEnabled() && $request->user() === null;

        return redirect()->route($mustSignIn ? 'login' : 'dashboard');
    }
}
