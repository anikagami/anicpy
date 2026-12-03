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
import type { LogFile } from '@/types/logs';

export function DeleteLogDialog({ file, open, onClose }: { file: LogFile | null; open: boolean; onClose: () => void }) {
    const [processing, setProcessing] = useState(false);
    const emptied = file?.writing ?? false;

    function discard() {
        if (!file) {
            return;
        }

        router.delete(`/settings/logs/${file.name}`, {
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
                    <AlertDialogTitle>
                        {emptied ? 'Empty' : 'Delete'} {file?.name}?
                    </AlertDialogTitle>
                    <AlertDialogDescription>
                        {emptied
                            ? 'anicpy is writing to this file right now, so it is emptied and not removed. Everything in it is lost. This cannot be undone.'
                            : 'The file and everything in it is permanently deleted. This cannot be undone.'}
                    </AlertDialogDescription>
                </AlertDialogHeader>
                <AlertDialogFooter>
                    <AlertDialogCancel>Cancel</AlertDialogCancel>
                    <Button variant="destructive" disabled={processing} onClick={discard}>
                        {processing && <Spinner data-icon="inline-start" />}
                        {emptied ? 'Empty file' : 'Delete file'}
                    </Button>
                </AlertDialogFooter>
            </AlertDialogContent>
        </AlertDialog>
    );
}
