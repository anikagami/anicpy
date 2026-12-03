import { ProviderAppForm } from '@/components/connections/provider-app-form';
import { PageHeader } from '@/components/page-header';
import type { ProviderAppProps } from '@/types/connections';

const config = {
    provider: 'myanimelist',
    name: 'MyAnimeList',
    noun: 'app',
    developerUrl: 'https://myanimelist.net/apiconfig',
    hasAppType: true,
} as const;

export default function MyAnimeList(app: ProviderAppProps) {
    return (
        <>
            <PageHeader
                title="MyAnimeList API settings"
                description={
                    app.reconnecting
                        ? `Reconnect ${app.reconnecting.username} with your own app.`
                        : 'Connect a MyAnimeList account with your own app.'
                }
            />
            <ProviderAppForm config={config} app={app} />
        </>
    );
}
