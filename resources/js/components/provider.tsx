import { cn } from '@/lib/utils';
import type { AccountLabel, Provider } from '@/types/anicpy';

const providers: Record<Provider, { name: string; logo: string }> = {
    anica: { name: 'Anica', logo: '/anica.png' },
    anilist: { name: 'AniList', logo: '/anilist.png' },
    myanimelist: { name: 'MyAnimeList', logo: '/mal.png' },
};

export function providerName(provider: Provider): string {
    return providers[provider].name;
}

export function ProviderMark({ provider, className }: { provider: Provider; className?: string }) {
    const { name, logo } = providers[provider];

    return (
        <img
            src={logo}
            alt={name}
            title={name}
            className={cn('size-5 shrink-0', provider !== 'anica' && 'rounded-md', className)}
        />
    );
}

export function AccountName({ account }: { account: AccountLabel }) {
    return (
        <span className="flex min-w-0 flex-col">
            {account.displayName && <span className="truncate font-semibold">{account.displayName}</span>}
            <span
                className={cn(
                    'flex items-center gap-1.5',
                    account.displayName ? 'text-sm text-muted-foreground' : 'font-semibold',
                )}
            >
                <ProviderMark provider={account.provider} />
                <span className="truncate">{account.username}</span>
            </span>
        </span>
    );
}
