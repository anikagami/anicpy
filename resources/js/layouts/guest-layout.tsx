import type { ReactNode } from 'react';

import { Brand } from '@/components/brand';

export default function GuestLayout({ children }: { children: ReactNode }) {
    return (
        <main className="flex min-h-screen flex-col items-center justify-center gap-6 px-4 py-10">
            <Brand href="/" />
            <div className="w-full max-w-sm">{children}</div>
        </main>
    );
}
