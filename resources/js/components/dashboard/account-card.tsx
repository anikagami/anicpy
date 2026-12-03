import { Link } from '@inertiajs/react';
import { BookOpenIcon, Link2Icon, ListIcon, ListChecksIcon, TriangleAlertIcon } from 'lucide-react';
import type { ReactNode } from 'react';

import { BackUpNowButton } from '@/components/back-up-now-button';
import { AccountName } from '@/components/provider';
import { Time } from '@/components/time';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardAction, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Empty, EmptyContent, EmptyDescription, EmptyHeader, EmptyTitle } from '@/components/ui/empty';
import { pluralize } from '@/lib/format';
import { cn } from '@/lib/utils';
import type { Media } from '@/types/anicpy';
import type { Account, Health } from '@/types/dashboard';

const healths: Record<
    Health,
    { label: string; variant: 'success' | 'info' | 'secondary' | 'destructive' | 'warning' }
> = {
    healthy: { label: 'Healthy', variant: 'success' },
    backing_up: { label: 'Backing up', variant: 'info' },
    waiting_for_first_backup: { label: 'Waiting for first backup', variant: 'secondary' },
    last_backup_failed: { label: 'Last backup failed', variant: 'destructive' },
    needs_reauthorization: { label: 'Needs reauthorization', variant: 'warning' },
};

const mediaLabels: Record<Media, string> = { anime: 'Anime', manga: 'Manga' };

export function AccountCard({ account, onRequested }: { account: Account; onRequested?: () => void }) {
    const health = healths[account.health];
    const connected = account.status === 'connected';
    const needsAttention = account.health === 'last_backup_failed' || account.health === 'needs_reauthorization';
    const multipleLists = account.lists.length > 1;

    return (
        <Card>
            <CardHeader>
                <CardTitle className="flex flex-wrap items-center gap-3">
                    <AccountName account={account} />
                    <Badge variant={health.variant}>{health.label}</Badge>
                </CardTitle>

                <CardAction className="flex flex-wrap items-center justify-end gap-2">
                    {account.lists.map((media) => (
                        <Button
                            key={media}
                            variant="outline"
                            render={<Link href={`/${media}-list?connection=${account.id}`} />}
                            nativeButton={false}
                        >
                            {media === 'anime' ? (
                                <ListIcon data-icon="inline-start" />
                            ) : (
                                <BookOpenIcon data-icon="inline-start" />
                            )}
                            {multipleLists ? `${mediaLabels[media]} list` : 'Browse list'}
                        </Button>
                    ))}
                    {account.needsListChoice ? (
                        <Button render={<Link href="/connections" />} nativeButton={false}>
                            <ListChecksIcon data-icon="inline-start" />
                            Choose lists
                        </Button>
                    ) : connected ? (
                        <BackUpNowButton connectionId={account.id} onRequested={onRequested} />
                    ) : (
                        <Button render={<Link href="/connections" />} nativeButton={false}>
                            <Link2Icon data-icon="inline-start" />
                            Reconnect
                        </Button>
                    )}
                </CardAction>
            </CardHeader>

            <CardContent className="flex flex-col gap-4">
                {account.needsListChoice && (
                    <Alert variant="warning">
                        <TriangleAlertIcon />
                        <AlertDescription>Choose lists to start automatic backups.</AlertDescription>
                    </Alert>
                )}

                {account.healthDetail && (
                    <p className={cn('text-sm', needsAttention ? 'text-destructive' : 'text-muted-foreground')}>
                        {account.healthDetail}
                    </p>
                )}

                <dl className="grid grid-cols-2 gap-x-6 gap-y-3 text-sm lg:grid-cols-4">
                    <Fact label="Last sync">
                        <Time value={account.lastSync} />
                    </Fact>
                    <Fact label="Last change">
                        <Time value={account.lastChange} />
                    </Fact>
                    <Fact label="Next backup">
                        {!connected || account.needsListChoice ? (
                            <span className="text-muted-foreground">Paused</span>
                        ) : account.nextBackup ? (
                            <Time value={account.nextBackup} />
                        ) : (
                            <span className="text-muted-foreground">Manual only</span>
                        )}
                    </Fact>
                    <Fact label="Latest version">
                        {account.latestVersions.length === 0 ? (
                            <span className="text-muted-foreground">—</span>
                        ) : (
                            <span className="flex flex-col">
                                {account.latestVersions.map((latest) => (
                                    <span key={latest.media}>
                                        {account.latestVersions.length > 1 && (
                                            <span className="text-muted-foreground">{mediaLabels[latest.media]} </span>
                                        )}
                                        v{latest.version} · {pluralize(latest.entries, 'entry', 'entries')}
                                    </span>
                                ))}
                            </span>
                        )}
                    </Fact>
                </dl>
            </CardContent>
        </Card>
    );
}

export function NoAccounts() {
    return (
        <Empty className="border">
            <EmptyHeader>
                <EmptyTitle>No accounts yet</EmptyTitle>
                <EmptyDescription>
                    No accounts are connected yet. Connect one to start backing up its list.
                </EmptyDescription>
            </EmptyHeader>
            <EmptyContent>
                <Button render={<Link href="/connections" />} nativeButton={false}>
                    Add a connection
                </Button>
            </EmptyContent>
        </Empty>
    );
}

function Fact({ label, children }: { label: string; children: ReactNode }) {
    return (
        <div className="flex flex-col gap-0.5">
            <dt className="text-muted-foreground">{label}</dt>
            <dd>{children}</dd>
        </div>
    );
}
