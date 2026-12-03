import type { ReactNode } from 'react';

import { Time } from '@/components/time';
import { Badge } from '@/components/ui/badge';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
    DialogTrigger,
} from '@/components/ui/dialog';
import { Item, ItemContent, ItemDescription, ItemGroup, ItemTitle } from '@/components/ui/item';
import type { Scheduler, SchedulerStatus } from '@/types/dashboard';

export const schedulerStatuses: Record<
    SchedulerStatus,
    { label: string; variant: 'secondary' | 'success' | 'destructive'; description: string }
> = {
    waiting: {
        label: 'Waiting',
        variant: 'secondary',
        description:
            'anicpy has not reported in yet. This is normal right after the container starts, and it should turn healthy within a minute or two.',
    },
    healthy: {
        label: 'Healthy',
        variant: 'success',
        description: 'anicpy reported in within the last 3 minutes, so scheduled backups are being queued.',
    },
    unhealthy: {
        label: 'Unhealthy',
        variant: 'destructive',
        description:
            'anicpy has not reported in for more than 3 minutes, so no scheduled backups are being queued. The status updates every minute, so wait at least a couple of minutes first. If it does not change, try restarting the container.',
    },
};

export function SchedulerDialog({ scheduler, children }: { scheduler: Scheduler; children: ReactNode }) {
    return (
        <Dialog>
            <DialogTrigger className="rounded-xl text-left transition-shadow hover:shadow-md">{children}</DialogTrigger>

            <DialogContent>
                <DialogHeader>
                    <DialogTitle>anicpy status</DialogTitle>
                    <DialogDescription>
                        anicpy queues every scheduled backup. It reports in every minute, and this status updates with
                        it.
                    </DialogDescription>
                </DialogHeader>

                <p className="text-sm">
                    Last report: <Time value={scheduler.lastReport} />
                </p>

                <ItemGroup className="gap-3">
                    {(
                        Object.entries(schedulerStatuses) as Array<
                            [SchedulerStatus, (typeof schedulerStatuses)[SchedulerStatus]]
                        >
                    ).map(([key, status]) => (
                        <Item key={key} variant="outline" size="sm">
                            <ItemContent>
                                <ItemTitle>
                                    <Badge variant={status.variant}>{status.label}</Badge>
                                    {key === scheduler.status && <span className="text-xs font-semibold">Current</span>}
                                </ItemTitle>
                                <ItemDescription className="line-clamp-none">{status.description}</ItemDescription>
                            </ItemContent>
                        </Item>
                    ))}
                </ItemGroup>
            </DialogContent>
        </Dialog>
    );
}
