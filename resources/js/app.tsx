import '../css/app.css';
import { createInertiaApp, router } from '@inertiajs/react';

import AppLayout from '@/layouts/app-layout';
import GuestLayout from '@/layouts/guest-layout';
import '@/lib/list-timing';

void createInertiaApp({
    title: (title) => (title ? `${title} · anicpy` : 'anicpy'),
    layout: (name) => {
        if (name === 'Error') {
            return null;
        }

        return name.startsWith('Auth/') ? GuestLayout : AppLayout;
    },
    serverHead: true,
    progress: {
        color: '#7c3aed',
    },
});

if (import.meta.env.DEV && typeof document !== 'undefined') {
    document.addEventListener('laravel:restarted', (event) => {
        event.preventDefault();
        router.reload();
    });
}
