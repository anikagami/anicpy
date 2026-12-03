import { Form } from '@inertiajs/react';
import { RefreshCwIcon } from 'lucide-react';

import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';

/** Asks for a backup without leaving the page; the answer arrives as a toast. */
export function BackUpNowButton({ connectionId, onRequested }: { connectionId: string; onRequested?: () => void }) {
    return (
        <Form
            action={`/connections/${connectionId}/backups`}
            method="post"
            options={{ preserveScroll: true }}
            onSuccess={onRequested}
        >
            {({ processing }) => (
                <Button type="submit" variant="outline" disabled={processing}>
                    {processing ? <Spinner data-icon="inline-start" /> : <RefreshCwIcon data-icon="inline-start" />}
                    Back up now
                </Button>
            )}
        </Form>
    );
}
