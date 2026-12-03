import { Link, usePage } from '@inertiajs/react';
import {
    Archive,
    BookOpen,
    History,
    LayoutDashboard,
    Link2,
    List,
    LogOut,
    Settings,
    type LucideIcon,
} from 'lucide-react';
import type { ReactNode } from 'react';

import { Brand } from '@/components/brand';
import { ThemeSwitch } from '@/components/theme-switch';
import { cn } from '@/lib/utils';
import type { SharedProps } from '@/types/shared';

interface NavItem {
    label: string;
    href: string;
    icon?: LucideIcon;
    activePrefix?: string;
}

interface ParentItem extends NavItem {
    children?: Array<NavItem & { app: keyof SharedProps['providerApps'] }>;
}

const backup: ParentItem[] = [
    { label: 'Dashboard', href: '/dashboard', icon: LayoutDashboard },
    {
        label: 'Connections',
        href: '/connections',
        icon: Link2,
        children: [
            { label: 'MyAnimeList', href: '/connections/myanimelist', app: 'myanimelist' },
            { label: 'AniList', href: '/connections/anilist', app: 'anilist' },
        ],
    },
    { label: 'Anime list', href: '/anime-list', icon: List },
    { label: 'Manga list', href: '/manga-list', icon: BookOpen },
    { label: 'Snapshots', href: '/snapshots', icon: Archive, activePrefix: '/snapshots' },
    { label: 'Synchronization history', href: '/sync-history', icon: History },
];

export function AppSidebar() {
    const { url, props } = usePage<SharedProps>();
    const path = url.split('?')[0];

    const isActive = (item: NavItem) =>
        path === item.href || (item.activePrefix !== undefined && path.startsWith(item.activePrefix));

    const settings: NavItem = {
        label: 'Settings',
        href: props.accountsEnabled ? '/settings/profile' : '/settings/backups',
        icon: Settings,
        activePrefix: '/settings',
    };

    return (
        <div className="flex flex-col gap-6 p-3">
            <ThemeSwitch className="ml-auto" />

            <Brand />

            <nav className="flex flex-col gap-6" aria-label="Main">
                <div className="flex flex-col gap-1">
                    <p className="px-2 pb-1 text-xs font-medium tracking-wide text-muted-foreground uppercase">
                        Backup
                    </p>
                    {backup.map((item) => {
                        const children = item.children?.filter((child) => props.providerApps[child.app]) ?? [];

                        return (
                            <div key={item.href} className="flex flex-col">
                                <NavLink item={item} active={isActive(item)} />
                                {children.map((child, index) => (
                                    <TreeChild key={child.href} last={index === children.length - 1}>
                                        <NavLink item={child} active={isActive(child)} />
                                    </TreeChild>
                                ))}
                            </div>
                        );
                    })}
                </div>

                <div className="flex flex-col gap-1">
                    {props.accountsEnabled && (
                        <p className="px-2 pb-1 text-xs font-medium tracking-wide text-muted-foreground uppercase">
                            Account
                        </p>
                    )}
                    <NavLink item={settings} active={isActive(settings)} />
                    {props.accountsEnabled && (
                        <Link href="/logout" method="post" as="button" className={cn(navLinkClass(false), 'w-full')}>
                            <LogOut className="size-4 shrink-0" />
                            Log out
                        </Link>
                    )}
                </div>
            </nav>

            <footer className="flex flex-col gap-2 border-t px-2 pt-3 text-xs text-muted-foreground">
                <a
                    href="https://anica.jp"
                    target="_blank"
                    rel="noopener noreferrer"
                    className="flex items-center gap-2 hover:text-foreground"
                >
                    <img src="/anica.png" alt="" className="size-5 shrink-0" />
                    anica.jp
                </a>
                <p>
                    anicpy v{props.appVersion} · © {new Date().getFullYear()} anicpy
                </p>
            </footer>
        </div>
    );
}

function TreeChild({ last, children }: { last: boolean; children: ReactNode }) {
    return (
        <div className="relative pt-1 pl-7">
            <span
                aria-hidden
                className="absolute top-0 left-4 h-[1.375rem] w-3 rounded-bl-lg border-b border-l border-muted-foreground/40"
            />
            {!last && (
                <span
                    aria-hidden
                    className="absolute top-[1.375rem] bottom-0 left-4 border-l border-muted-foreground/40"
                />
            )}
            {children}
        </div>
    );
}

function navLinkClass(active: boolean) {
    return cn(
        'flex items-center gap-2.5 rounded-lg px-2 py-1.5 text-[13px] font-medium transition-colors',
        active
            ? 'bg-sidebar-accent text-sidebar-accent-foreground'
            : 'text-muted-foreground hover:bg-accent hover:text-foreground',
    );
}

function NavLink({ item, active }: { item: NavItem; active: boolean }) {
    const Icon = item.icon;

    return (
        <Link href={item.href} aria-current={active ? 'page' : undefined} className={navLinkClass(active)}>
            {Icon && <Icon className="size-4 shrink-0" />}
            {item.label}
        </Link>
    );
}
