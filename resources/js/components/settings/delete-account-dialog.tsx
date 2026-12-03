import { Link, useForm } from '@inertiajs/react';

import { PasswordInput } from '@/components/password-input';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Field, FieldError, FieldLabel } from '@/components/ui/field';
import { Spinner } from '@/components/ui/spinner';
import { formatBytes, pluralize } from '@/lib/format';
import type { Erasure } from '@/types/settings';

interface Props {
    open: boolean;
    onClose: () => void;
    erasure: Erasure;
}

export function DeleteAccountDialog({ open, onClose, erasure }: Props) {
    const form = useForm({ password: '' });
    const { data, setData, processing } = form;
    // `erase` is the refusal of a running backup, which no field of the form owns.
    const errors: Record<string, string | undefined> = form.errors;

    function close() {
        form.reset();
        form.clearErrors();
        onClose();
    }

    function submit(event: React.FormEvent) {
        event.preventDefault();
        form.delete('/settings/profile', { onError: () => setData('password', '') });
    }

    return (
        <Dialog open={open} onOpenChange={(next) => !next && close()}>
            <DialogContent className="sm:max-w-lg">
                <form onSubmit={submit} className="flex flex-col gap-6">
                    <DialogHeader>
                        <DialogTitle>Delete your account and all of its data?</DialogTitle>
                        <DialogDescription>
                            This deletes your login together with {pluralize(erasure.accounts, 'connected account')}
                            {', '}
                            {pluralize(erasure.snapshots, 'snapshot')} ({formatBytes(erasure.storageBytes)}), every
                            stored file, the apps saved for MyAnimeList and AniList, and your settings. This cannot be
                            undone, and nothing is revoked on the providers' side.
                        </DialogDescription>
                    </DialogHeader>

                    <Alert variant="warning">
                        <AlertTitle>Registration will open again</AlertTitle>
                        <AlertDescription>
                            Once your login is deleted, anicpy has no account, so anyone who can reach it can create the
                            first account and become its administrator. Put it behind something else, or create a new
                            account straight away.
                        </AlertDescription>
                    </Alert>

                    <p className="text-sm text-muted-foreground">
                        Want a copy first?{' '}
                        <Link href="/snapshots" className="text-primary underline-offset-4 hover:underline">
                            Download your snapshots
                        </Link>{' '}
                        before you go on.
                    </p>

                    <Field data-invalid={!!errors.password || !!errors.erase}>
                        <FieldLabel htmlFor="delete-password">Password</FieldLabel>
                        <PasswordInput
                            id="delete-password"
                            value={data.password}
                            placeholder="Enter your password to confirm"
                            autoComplete="current-password"
                            required
                            aria-invalid={!!errors.password || !!errors.erase}
                            onChange={(event) => setData('password', event.target.value)}
                        />
                        <FieldError>{errors.password ?? errors.erase}</FieldError>
                    </Field>

                    <DialogFooter>
                        <Button type="button" variant="outline" onClick={close}>
                            Cancel
                        </Button>
                        <Button type="submit" variant="destructive" disabled={processing}>
                            {processing && <Spinner data-icon="inline-start" />}
                            Delete everything
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
