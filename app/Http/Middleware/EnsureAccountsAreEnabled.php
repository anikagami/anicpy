<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Turns away requests to the pages that only make sense with an account when the installation runs without one.
 *
 * The answer is a plain 404, so that an installation without accounts looks like it never had a login, a
 * registration, a profile or a security page.
 */
class EnsureAccountsAreEnabled
{
    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless(User::accountsAreEnabled(), 404);

        return $next($request);
    }
}
