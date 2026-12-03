import { Link, usePage } from '@inertiajs/react';
import type { ReactNode } from 'react';

import { cn } from '@/lib/utils';
import { PageHeader } from '@/components/page-header';
import { Tabs, TabsList, TabsTrigger } from '@/components/ui/tabs';
import type { SharedProps } from '@/types/shared';

const tabs = [
    { label: 'Profile', href: '/settings/profile', account: true },
    { label: 'Backups', href: '/settings/backups', account: false },
    { label: 'Security', href: '/settings/security', account: true },
    { label: 'Appearance', href: '/settings/appearance', account: false },
    { label: 'Logs', href: '/settings/logs', account: false },
];

interface Props {
    title: string;
    description: string;
    /** The Logs page needs the room; the others are forms. */
    wide?: boolean;
    children: ReactNode;
}

export function SettingsLayout({ title, description, wide = false, children }: Props) {
    const { url, props } = usePage<SharedProps>();
    const path = url.split('?')[0];
    const visibleTabs = tabs.filter((tab) => props.accountsEnabled || !tab.account);

    return (
        <>
            <PageHeader
                title="Settings"
                documentTitle={`${title} · Settings`}
                description={
                    props.accountsEnabled
                        ? 'Manage your profile and account settings'
                        : 'Manage how anicpy backs up and shows your lists'
                }
            />

            <Tabs orientation="vertical" value={path} className="flex-col gap-8 md:flex-row">
                <TabsList aria-label="Settings" className="w-full shrink-0 md:w-48">
                    {visibleTabs.map((tab) => (
                        <TabsTrigger
                            key={tab.href}
                            value={tab.href}
                            render={<Link href={tab.href} />}
                            nativeButton={false}
                        >
                            {tab.label}
                        </TabsTrigger>
                    ))}
                </TabsList>

                <section className={cn('min-w-0 flex-1', wide ? 'max-w-4xl' : 'max-w-lg')}>
                    <h2 className="text-lg font-semibold">{title}</h2>
                    <p className="mt-1 mb-6 text-sm text-muted-foreground">{description}</p>
                    {children}
                </section>
            </Tabs>
        </>
    );
}
