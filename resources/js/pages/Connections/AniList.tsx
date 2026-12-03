import { ProviderAppForm } from '@/components/connections/provider-app-form';
import { PageHeader } from '@/components/page-header';
import type { ProviderAppProps } from '@/types/connections';

const config = {
    provider: 'anilist',
    name: 'AniList',
    noun: 'client',
    developerUrl: 'https://anilist.co/settings/developer',
    hasAppType: false,
} as const;

export default function AniList(app: ProviderAppProps) {
    return (
        <>
            <PageHeader
                title="AniList API settings"
                description={
                    app.reconnecting
                        ? `Reconnect ${app.reconnecting.username} with your own client.`
                        : 'Connect an AniList account with your own client.'
                }
            />
            <ProviderAppForm config={config} app={app} />
        </>
    );
}
