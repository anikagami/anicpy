import { Link } from '@inertiajs/react';
import { TriangleAlertIcon } from 'lucide-react';
import { useState } from 'react';

import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { pluralize } from '@/lib/format';

/** A small warning that opens an explanation, shown when a long list took long to appear on this device. */
export function SlowListNotice({
    entries,
    milliseconds,
    onDismiss,
}: {
    entries: number;
    milliseconds: number;
    onDismiss: () => void;
}) {
    const [open, setOpen] = useState(false);

    return (
        <>
            <button
                type="button"
                onClick={() => setOpen(true)}
                className="inline-flex items-center gap-1 rounded-full bg-warning/10 px-2 py-0.5 text-xs font-medium text-warning hover:bg-warning/20"
            >
                <TriangleAlertIcon className="size-3" />
                Slow to load
            </button>

            <Dialog open={open} onOpenChange={setOpen}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>This list is slow to load here</DialogTitle>
                        <DialogDescription>
                            Showing {pluralize(entries, 'entry', 'entries')} on one page took about{' '}
                            {(milliseconds / 1000).toFixed(1)} seconds to appear on this device. Switching to pagination
                            in the Appearance settings keeps it fast however long the list is.
                        </DialogDescription>
                    </DialogHeader>
                    <DialogFooter className="sm:justify-between">
                        <Button
                            variant="ghost"
                            onClick={() => {
                                setOpen(false);
                                onDismiss();
                            }}
                        >
                            Don't remind me
                        </Button>
                        <Button variant="outline" render={<Link href="/settings/appearance" />} nativeButton={false}>
                            Appearance settings
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </>
    );
}
