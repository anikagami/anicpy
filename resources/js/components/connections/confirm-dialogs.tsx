import { Link, router } from '@inertiajs/react';
import { useState } from 'react';

import { AccountName } from '@/components/provider';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import {
    AlertDialog,
    AlertDialogCancel,
    AlertDialogContent,
    AlertDialogDescription,
    AlertDialogFooter,
    AlertDialogHeader,
    AlertDialogTitle,
} from '@/components/ui/alert-dialog';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { formatBytes, pluralize } from '@/lib/format';
import type { ConnectionRow } from '@/types/connections';

interface Props {
    account: ConnectionRow | null;
    onClose: () => void;
}

/** The dialogs keep showing the last account while they close, so the text doesn't change under the animation. */
function useLast(account: ConnectionRow | null) {
    const [last, setLast] = useState(account);

    if (account && account !== last) {
        setLast(account);
    }

    return account ?? last;
}

export function DisconnectDialog({ account, onClose }: Props) {
    const shown = useLast(account);
    const [processing, setProcessing] = useState(false);

    function disconnect() {
        if (!account) {
            return;
        }

        router.post(
            `/connections/${account.id}/disconnection`,
            {},
            {
                preserveScroll: true,
                onStart: () => setProcessing(true),
                onFinish: () => {
                    setProcessing(false);
                    onClose();
                },
            },
        );
    }

    return (
        <AlertDialog open={account !== null} onOpenChange={(open) => !open && onClose()}>
            <AlertDialogContent>
                <AlertDialogHeader>
                    <AlertDialogTitle>Disconnect this account?</AlertDialogTitle>
                    <AlertDialogDescription>
                        Its stored credentials are deleted and it is no longer backed up. Existing backups are kept, and
                        the authorization on the provider's side is not revoked.
                    </AlertDialogDescription>
                </AlertDialogHeader>
                {shown && <AccountName account={shown} />}
                <AlertDialogFooter>
                    <AlertDialogCancel>Cancel</AlertDialogCancel>
                    <Button variant="destructive" disabled={processing} onClick={disconnect}>
                        {processing && <Spinner data-icon="inline-start" />}
                        Disconnect
                    </Button>
                </AlertDialogFooter>
            </AlertDialogContent>
        </AlertDialog>
    );
}

export function RemoveDialog({ account, onClose }: Props) {
    const shown = useLast(account);
    const [processing, setProcessing] = useState(false);
    const disconnected = shown?.status === 'disconnected';

    function remove() {
        if (!account) {
            return;
        }

        router.delete(`/connections/${account.id}`, {
            preserveScroll: true,
            onStart: () => setProcessing(true),
            onFinish: () => {
                setProcessing(false);
                onClose();
            },
        });
    }

    return (
        <AlertDialog open={account !== null} onOpenChange={(open) => !open && onClose()}>
            <AlertDialogContent>
                <AlertDialogHeader>
                    <AlertDialogTitle>
                        {disconnected ? 'Remove this account?' : 'Disconnect and remove this account?'}
                    </AlertDialogTitle>
                    <AlertDialogDescription>{shown && <AccountName account={shown} />}</AlertDialogDescription>
                </AlertDialogHeader>

                {shown && (
                    <Alert variant="destructive">
                        <AlertTitle>All the data related to this account will be deleted.</AlertTitle>
                        <AlertDescription>
                            {shown.snapshots > 0 && (
                                <p>
                                    Its {pluralize(shown.snapshots, 'snapshot')} ({formatBytes(shown.snapshotBytes)})
                                    will be deleted for good.
                                </p>
                            )}
                            <p>This cannot be undone.</p>
                            {!disconnected && (
                                <p>
                                    Its stored credentials are deleted too, and the authorization on the provider's side
                                    is not revoked.
                                </p>
                            )}
                        </AlertDescription>
                    </Alert>
                )}

                {shown && shown.snapshots > 0 && (
                    <p className="text-sm text-muted-foreground">
                        <Link href={`/snapshots?connection=${shown.id}`} className="underline underline-offset-3">
                            Open its snapshots to download them
                        </Link>{' '}
                        first if you want to keep a copy.
                    </p>
                )}

                <AlertDialogFooter>
                    <AlertDialogCancel>Cancel</AlertDialogCancel>
                    <Button variant="destructive" disabled={processing} onClick={remove}>
                        {processing && <Spinner data-icon="inline-start" />}
                        {disconnected ? 'Remove' : 'Disconnect & Remove'}
                    </Button>
                </AlertDialogFooter>
            </AlertDialogContent>
        </AlertDialog>
    );
}
