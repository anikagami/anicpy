import { ChevronRightIcon, InfoIcon } from 'lucide-react';

import { SchedulerDialog, schedulerStatuses } from '@/components/dashboard/scheduler-dialog';
import { Badge } from '@/components/ui/badge';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { formatBytes } from '@/lib/format';
import { cn } from '@/lib/utils';
import type { Scheduler, Stats } from '@/types/dashboard';

export function StatCards({ stats, scheduler }: { stats: Stats; scheduler: Scheduler }) {
    const status = schedulerStatuses[scheduler.status];

    return (
        <div className="grid grid-cols-2 gap-4 lg:grid-cols-4">
            <Stat
                label="Accounts"
                value={stats.accounts.toLocaleString('en')}
                hint={
                    stats.needsAttention > 0
                        ? `${stats.needsAttention} ${stats.needsAttention === 1 ? 'needs' : 'need'} attention`
                        : undefined
                }
                warn={stats.needsAttention > 0}
            />
            <Stat label="Snapshots" value={stats.snapshots.toLocaleString('en')} />
            <Stat label="Snapshot storage" value={formatBytes(stats.storageBytes)} />

            <SchedulerDialog scheduler={scheduler}>
                <Card className="h-full">
                    <CardHeader>
                        <CardDescription className="flex items-center justify-between gap-1.5">
                            <span className="flex items-center gap-1.5">
                                anicpy
                                <InfoIcon className="size-3.5" aria-label="The status updates every minute." />
                            </span>
                            <ChevronRightIcon className="size-4" aria-label="Click for details" />
                        </CardDescription>
                        <CardTitle>
                            <Badge variant={status.variant}>{status.label}</Badge>
                        </CardTitle>
                    </CardHeader>
                </Card>
            </SchedulerDialog>
        </div>
    );
}

function Stat({ label, value, hint, warn = false }: { label: string; value: string; hint?: string; warn?: boolean }) {
    return (
        <Card>
            <CardHeader>
                <CardDescription>{label}</CardDescription>
                <CardTitle className="text-3xl tracking-tight">{value}</CardTitle>
            </CardHeader>
            {hint && (
                <CardContent className={cn('text-xs', warn ? 'text-warning' : 'text-muted-foreground')}>
                    {hint}
                </CardContent>
            )}
        </Card>
    );
}
