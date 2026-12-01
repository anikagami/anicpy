<?php

namespace App\Http\Controllers;

use App\Enums\DeviceAuthorizationState;
use App\Integrations\Pairing\AuthorizationCodePairing;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Receives the administrator back from a provider's authorization page and finishes the pairing.
 *
 * Every provider that pairs by authorization code comes back here, to its own address. The result is shown on the
 * connections page, which reads it from the session where it is flashed.
 */
class OAuthCallbackController extends Controller
{
    /**
     * Finish the pairing and send the administrator back to the connections page with its outcome.
     */
    public function __invoke(Request $request, string $provider, AuthorizationCodePairing $pairing): RedirectResponse
    {
        $progress = $pairing->complete(
            $provider,
            $this->queryText($request, 'state') ?? '',
            $this->queryText($request, 'code'),
            $this->queryText($request, 'error'),
        );

        if ($progress->state !== DeviceAuthorizationState::Completed) {
            return redirect()->route('connections.index')->with('pairingError', $progress->message);
        }

        return redirect()->route('connections.index')->with('pairingNotice', $pairing->completedNotice($progress));
    }

    /**
     * Read a query parameter that must be text, so that a repeated parameter sent as a list is treated as absent.
     */
    private function queryText(Request $request, string $key): ?string
    {
        $value = $request->query($key);

        return is_string($value) ? $value : null;
    }
}
