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
import type { Media } from '@/types/anicpy';
import type { SnapshotRow } from '@/types/snapshots';

interface Scope {
    connection: string;
    media: Media;
}

/** Keeps showing what it last showed while it closes, so the text doesn't change under the animation. */
function useLast<T>(value: T | null) {
    const [last, setLast] = useState(value);

    if (value && value !== last) {
        setLast(value);
    }

    return value ?? last;
}

function useDelete(url: string, onClose: () => void) {
    const [processing, setProcessing] = useState(false);

    function submit() {
        router.delete(url, {
            preserveScroll: true,
            onStart: () => setProcessing(true),
            onFinish: () => {
                setProcessing(false);
                onClose();
            },
        });
    }

    return { processing, submit };
}

export function DeleteSnapshotDialog({
    snapshot,
    page,
    scope,
    onClose,
}: {
    snapshot: SnapshotRow | null;
    page: number;
    scope: Scope;
    onClose: () => void;
}) {
    const shown = useLast(snapshot);
    const query = new URLSearchParams({ connection: scope.connection, list: scope.media, page: String(page) });
    const { processing, submit } = useDelete(`/snapshots/${shown?.id}?${query}`, onClose);

    return (
        <AlertDialog open={snapshot !== null} onOpenChange={(open) => !open && onClose()}>
            <AlertDialogContent>
                <AlertDialogHeader>
                    <AlertDialogTitle>Delete version {shown?.version}?</AlertDialogTitle>
                    <AlertDialogDescription>
                        Its file is removed permanently. The synchronization history keeps its record.
                        {shown?.current &&
                            ' It is the current version: its list stays available in the app, but the archived file is gone for good.'}
                        {shown?.previous &&
                            ' It is the previous version: the latest two versions can still be compared, but the archived file is gone for good.'}
                    </AlertDialogDescription>
                </AlertDialogHeader>
                <AlertDialogFooter>
                    <AlertDialogCancel>Cancel</AlertDialogCancel>
                    <Button variant="destructive" disabled={processing} onClick={submit}>
                        {processing && <Spinner data-icon="inline-start" />}
                        Delete
                    </Button>
                </AlertDialogFooter>
            </AlertDialogContent>
        </AlertDialog>
    );
}

export function PruneDialog({
    open,
    count,
    scope,
    onClose,
}: {
    open: boolean;
    count: number;
    scope: Scope;
    onClose: () => void;
}) {
    const query = new URLSearchParams({ connection: scope.connection, list: scope.media });
    const { processing, submit } = useDelete(`/snapshots/expired?${query}`, onClose);

    return (
        <AlertDialog open={open} onOpenChange={(next) => !next && onClose()}>
            <AlertDialogContent>
                <AlertDialogHeader>
                    <AlertDialogTitle>Delete expired snapshots?</AlertDialogTitle>
                    <AlertDialogDescription>
                        Delete the snapshots that fall outside this account's retention? Their files are removed
                        permanently. The latest two versions are always kept.
                        {count > 0 && ` ${count.toLocaleString('en')} will be deleted.`}
                    </AlertDialogDescription>
                </AlertDialogHeader>
                <AlertDialogFooter>
                    <AlertDialogCancel>Cancel</AlertDialogCancel>
                    <Button variant="destructive" disabled={processing} onClick={submit}>
                        {processing && <Spinner data-icon="inline-start" />}
                        Delete
                    </Button>
                </AlertDialogFooter>
            </AlertDialogContent>
        </AlertDialog>
    );
}
