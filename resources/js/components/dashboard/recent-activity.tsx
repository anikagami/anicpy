import { Fragment } from 'react';

import { ChangeCounts } from '@/components/change-counts';
import { AccountName } from '@/components/provider';
import { RunStatusBadge, triggerLabel } from '@/components/run-status';
import { Time } from '@/components/time';
import { Card, CardContent } from '@/components/ui/card';
import { Empty, EmptyDescription, EmptyHeader } from '@/components/ui/empty';
import { Item, ItemActions, ItemContent, ItemGroup, ItemSeparator } from '@/components/ui/item';
import type { Run } from '@/types/dashboard';

export function RecentActivity({ runs }: { runs: Run[] }) {
    if (runs.length === 0) {
        return (
            <Empty className="border">
                <EmptyHeader>
                    <EmptyDescription>No synchronizations have run yet.</EmptyDescription>
                </EmptyHeader>
            </Empty>
        );
    }

    return (
        <Card className="py-0">
            <CardContent className="px-0">
                <ItemGroup className="gap-0">
                    {runs.map((run, index) => (
                        <Fragment key={run.id}>
                            {index > 0 && <ItemSeparator className="my-0" />}
                            <Item className="justify-between">
                                <ItemContent className="gap-1">
                                    <AccountName account={run.account} />
                                    <span className="text-xs text-muted-foreground">
                                        {run.media && <span className="capitalize">{run.media} · </span>}
                                        {triggerLabel[run.trigger]} · <Time value={run.startedAt} />
                                    </span>
                                    {run.error && <span className="text-xs text-destructive">{run.error}</span>}
                                </ItemContent>

                                <ItemActions className="gap-4">
                                    <ChangeCounts changes={run.changes} />
                                    <RunStatusBadge status={run.status} />
                                </ItemActions>
                            </Item>
                        </Fragment>
                    ))}
                </ItemGroup>
            </CardContent>
        </Card>
    );
}
