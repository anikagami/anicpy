import { usePage } from '@inertiajs/react';
import { useEffect } from 'react';

import { toast } from '@/components/ui/toast';
import type { Toast, ToastKind } from '@/types/shared';

const types = { success: 'success', warning: 'warning', danger: 'error' } as const satisfies Record<ToastKind, string>;

function isToast(value: unknown): value is Toast {
    return (
        typeof value === 'object' &&
        value !== null &&
        'message' in value &&
        typeof value.message === 'string' &&
        'kind' in value &&
        typeof value.kind === 'string' &&
        value.kind in types
    );
}

// Render this after the `Toaster`, not inside it: effects run children first, and a toast added before the
// provider has subscribed to the manager is lost...
export function FlashToast() {
    const flashed = usePage().flash.toast;

    useEffect(() => {
        if (isToast(flashed)) {
            toast.add({ title: flashed.message, type: types[flashed.kind] });
        }
    }, [flashed]);

    return null;
}
