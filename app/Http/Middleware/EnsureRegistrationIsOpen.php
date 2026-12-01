<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Turns away requests to register once the installation has its administrator.
 *
 * The answer is a plain 404, so that a closed installation looks like it never had a registration page.
 */
class EnsureRegistrationIsOpen
{
    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless(User::registrationIsOpen(), 404);

        return $next($request);
    }
}
