import { router } from '@inertiajs/react';
import { useEffect, useState } from 'react';

import type { Provider } from '@/types/anicpy';

/**
 * Starts a pairing. Anica answers with a redirect that shows its code on the page; the others send the whole
 * browser to the provider, so `pending` stays set until then, and is cleared when the answer is a page instead.
 */
export function useStartPairing() {
    const [pending, setPending] = useState<Provider | null>(null);

    // Coming back with the browser's back button restores this page as it was left, still "taking you to ...".
    useEffect(() => {
        const clear = (event: PageTransitionEvent) => event.persisted && setPending(null);

        window.addEventListener('pageshow', clear);

        return () => window.removeEventListener('pageshow', clear);
    }, []);

    function start(provider: Provider, connection?: string) {
        setPending(provider);

        router.post(
            '/connections/pairings',
            { provider, connection },
            { onSuccess: () => setPending(null), onError: () => setPending(null) },
        );
    }

    return { pending, start, clear: () => setPending(null) };
}
