import { router } from '@inertiajs/react';
import { useState } from 'react';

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
import type { Erasure } from '@/types/settings';

export function DeleteAllDataDialog({
    open,
    onClose,
    erasure,
}: {
    open: boolean;
    onClose: () => void;
    erasure: Erasure;
}) {
    const [processing, setProcessing] = useState(false);

    function erase() {
        router.delete('/settings/data', {
            preserveScroll: true,
            onStart: () => setProcessing(true),
            onFinish: () => {
                setProcessing(false);
                onClose();
            },
        });
    }

    return (
        <AlertDialog open={open} onOpenChange={(next) => !next && onClose()}>
            <AlertDialogContent>
                <AlertDialogHeader>
                    <AlertDialogTitle>Delete all data?</AlertDialogTitle>
                    <AlertDialogDescription>
                        This permanently deletes everything in anicpy and starts it over.
                    </AlertDialogDescription>
                </AlertDialogHeader>
                <ul className="flex list-disc flex-col gap-1 pl-5 text-sm text-muted-foreground">
                    <li>
                        {pluralize(erasure.accounts, 'connected account')} with{' '}
                        {pluralize(erasure.snapshots, 'snapshot')} ({formatBytes(erasure.storageBytes)}) and every
                        stored file.
                    </li>
                    <li>The apps saved for MyAnimeList and AniList, with their client IDs and secrets.</li>
                    <li>Your backup and display settings, which go back to their defaults.</li>
                    <li>The authorizations on the providers' side are not revoked.</li>
                </ul>
                <AlertDialogFooter>
                    <AlertDialogCancel>Cancel</AlertDialogCancel>
                    <Button variant="destructive" disabled={processing} onClick={erase}>
                        {processing && <Spinner data-icon="inline-start" />}
                        Delete all data
                    </Button>
                </AlertDialogFooter>
            </AlertDialogContent>
        </AlertDialog>
    );
}
