import { router } from '@inertiajs/react';
import { ExternalLinkIcon } from 'lucide-react';
import { useEffect } from 'react';

import { Time } from '@/components/time';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Spinner } from '@/components/ui/spinner';
import type { Pairing } from '@/types/connections';

/** `ABCD1234` reads better as `ABCD-1234`. */
function hyphenated(code: string): string {
    return code.length > 4 ? `${code.slice(0, 4)}-${code.slice(4)}` : code;
}

/**
 * Shows Anica's code while it waits for approval. The server decides whether Anica may be asked yet, so asking
 * at the session's interval (which grows when Anica says slow down) is all the page has to do.
 */
export function PairingPanel({ pairing }: { pairing: Pairing }) {
    const waiting = pairing.state === 'pending';

    useEffect(() => {
        if (!waiting) {
            return;
        }

        const poll = router.poll(pairing.interval * 1000, { only: ['pairing'] }, { keepAlive: false, autoStart: true });

        return () => poll.destroy();
    }, [waiting, pairing.interval]);

    function cancel() {
        router.delete(`/connections/pairings/${pairing.id}`);
    }

    if (!waiting || !pairing.userCode || !pairing.verificationUri) {
        return null;
    }

    const title = pairing.reconnecting
        ? `Reconnect ${pairing.reconnecting} in Anica`
        : 'Approve the connection in Anica';

    return (
        <Dialog
            open
            onOpenChange={(next, details) => !next && details.reason === 'close-press' && cancel()}
            disablePointerDismissal
        >
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>{title}</DialogTitle>
                    <DialogDescription>
                        Open Anica's authentication page and approve this code. It is shown only here.
                    </DialogDescription>
                </DialogHeader>

                <Card size="sm" className="bg-primary/5 ring-primary/20">
                    <CardContent className="flex flex-col items-center gap-4">
                        <p
                            className="font-mono text-4xl font-semibold tracking-widest text-primary"
                            aria-label="Your code"
                        >
                            {hyphenated(pairing.userCode)}
                        </p>
                        <Button
                            render={
                                <a
                                    href={pairing.verificationUriComplete ?? pairing.verificationUri}
                                    target="_blank"
                                    rel="noopener noreferrer"
                                />
                            }
                            nativeButton={false}
                        >
                            Open the Authentication page
                            <ExternalLinkIcon data-icon="inline-end" />
                        </Button>
                    </CardContent>
                </Card>

                <p className="flex items-center gap-2 text-sm text-muted-foreground">
                    <Spinner />
                    Waiting for your approval. This page checks automatically.
                </p>
                {pairing.expiresAt && (
                    <p className="text-sm text-muted-foreground">
                        The code expires <Time value={pairing.expiresAt} />.
                    </p>
                )}

                {pairing.message && (
                    <Alert variant="warning">
                        <AlertDescription>{pairing.message}</AlertDescription>
                    </Alert>
                )}

                <div className="flex flex-col gap-2 text-sm">
                    <h3 className="font-medium">Manual steps</h3>
                    <ol className="flex list-decimal flex-col gap-1 pl-5 text-muted-foreground">
                        <li>
                            Open <span className="font-medium text-foreground">{pairing.verificationUri}</span>
                        </li>
                        <li>
                            {pairing.reconnecting
                                ? `Sign in to the account ${pairing.reconnecting}, because only that account can be reconnected here.`
                                : 'Sign in to the account you want to back up.'}
                        </li>
                        <li>Enter the code above and choose Allow.</li>
                    </ol>
                </div>

                <DialogFooter>
                    <Button variant="outline" onClick={cancel}>
                        Cancel
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
