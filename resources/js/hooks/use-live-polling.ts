import { router } from '@inertiajs/react';
import { useEffect } from 'react';

const BUSY_INTERVAL = 2_000;
const IDLE_INTERVAL = 30_000;

/**
 * Reloads only the given props: every 2 s while something is backing up, every 30 s otherwise. Inertia's
 * `usePoll` reads its interval once, so this restarts the poll whenever `busy` changes...
 */
export function useLivePolling({ busy, only }: { busy: boolean; only: string[] }) {
    const interval = busy ? BUSY_INTERVAL : IDLE_INTERVAL;
    const props = only.join(',');

    useEffect(() => {
        const poll = router.poll(interval, { only: props.split(',') }, { keepAlive: false, autoStart: true });

        return () => poll.destroy();
    }, [interval, props]);
}
