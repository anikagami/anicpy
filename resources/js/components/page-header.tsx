import { Head } from '@inertiajs/react';
import type { ReactNode } from 'react';

interface Props {
    title: string;
    description: string;
    documentTitle?: string;
    actions?: ReactNode;
}

export function PageHeader({ title, description, documentTitle = title, actions }: Props) {
    return (
        <>
            <Head title={documentTitle} />
            <header className="mb-8 flex flex-wrap items-end justify-between gap-4 border-b pb-6">
                <div>
                    <h1 className="text-2xl font-semibold tracking-tight">{title}</h1>
                    <p className="mt-1 text-sm text-muted-foreground">{description}</p>
                </div>
                {actions}
            </header>
        </>
    );
}
