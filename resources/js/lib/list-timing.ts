import { router } from '@inertiajs/react';
import { useCallback, useEffect, useState } from 'react';

/** How long a list may take to appear on this device before the page suggests pages instead. */
export const SLOW_LIST_MS = 2000;

const SAMPLES_KEY = 'anicpy.listLoadTimes';
const DISMISSED_KEY = 'anicpy.slowListDismissed';
const KEPT = 5;
/** One slow load can be a busy tab or a cold start, so a verdict waits for a second one. */
const NEEDED = 2;

let startedAt: number | null = null;

// Registered when the app starts, because the page's own code only arrives after a visit has begun.
if (typeof window !== 'undefined') {
    router.on('start', () => {
        startedAt = performance.now();
    });
}

function samples(): number[] {
    try {
        const stored: unknown = JSON.parse(localStorage.getItem(SAMPLES_KEY) ?? '[]');

        return Array.isArray(stored) ? stored.filter((value): value is number => typeof value === 'number') : [];
    } catch {
        return [];
    }
}

function remember(milliseconds: number) {
    try {
        localStorage.setItem(SAMPLES_KEY, JSON.stringify([...samples(), milliseconds].slice(-KEPT)));
    } catch {
        // Without storage there is nothing to remember, and no warning to show.
    }
}

function verdict() {
    const taken = samples().sort((a, b) => a - b);
    const median = taken.length > 0 ? taken[Math.floor(taken.length / 2)] : null;
    let dismissed = false;

    try {
        dismissed = localStorage.getItem(DISMISSED_KEY) === '1';
    } catch {
        dismissed = false;
    }

    return {
        milliseconds: median,
        slow: !dismissed && taken.length >= NEEDED && median !== null && median >= SLOW_LIST_MS,
    };
}

/**
 * Times how long the entries take to show: from the visit starting to the browser having painted them, which
 * covers the request, parsing and drawing every row. `entries` changing is what says new rows were drawn; a
 * reload of something else leaves it alone and is not counted.
 */
export function useSlowListNotice(entries: unknown, active: boolean) {
    const [result, setResult] = useState(verdict);

    useEffect(() => {
        const begun = startedAt;

        if (!active || begun === null || entries === undefined) {
            return;
        }

        let second = 0;
        const first = requestAnimationFrame(() => {
            second = requestAnimationFrame(() => {
                if (startedAt !== begun) {
                    return;
                }

                startedAt = null;
                remember(performance.now() - begun);
                setResult(verdict());
            });
        });

        return () => {
            cancelAnimationFrame(first);
            cancelAnimationFrame(second);
        };
    }, [entries, active]);

    const dismiss = useCallback(() => {
        try {
            localStorage.setItem(DISMISSED_KEY, '1');
        } catch {
            // Dismissed for this page view only.
        }

        setResult((current) => ({ ...current, slow: false }));
    }, []);

    return { ...result, dismiss };
}
