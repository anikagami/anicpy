<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Auth\Middleware\Authenticate;
use Illuminate\Auth\Middleware\EnsureEmailIsVerified;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Asks for a signed-in, verified account, unless the installation runs without accounts.
 *
 * It stands in for the `auth` and `verified` middleware, which cannot be dropped from the routes when the setting is
 * only known once the application runs. It is also one of Livewire's persistent middleware, so that a component
 * action is checked again on the update request, not only when the page loads.
 */
class AuthenticateAccount implements AuthenticatesRequests
{
    public function __construct(
        private readonly Authenticate $authenticate,
        private readonly EnsureEmailIsVerified $emailVerification,
    ) {}

    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next, string ...$guards): Response
    {
        if (! User::accountsAreEnabled()) {
            return $next($request);
        }

        return $this->authenticate->handle(
            $request,
            fn (Request $request): Response => $this->emailVerification->handle($request, $next),
            ...$guards,
        );
    }
}
