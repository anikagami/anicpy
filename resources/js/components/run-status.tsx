import { Badge } from '@/components/ui/badge';

export type RunStatus = 'running' | 'completed' | 'failed';
export type RunTrigger = 'manual' | 'scheduled';

const statuses: Record<RunStatus, { label: string; variant: 'info' | 'success' | 'destructive' }> = {
    running: { label: 'Running', variant: 'info' },
    completed: { label: 'Completed', variant: 'success' },
    failed: { label: 'Failed', variant: 'destructive' },
};

export const triggerLabel: Record<RunTrigger, string> = { manual: 'Manual', scheduled: 'Scheduled' };

export function RunStatusBadge({ status }: { status: RunStatus }) {
    return <Badge variant={statuses[status].variant}>{statuses[status].label}</Badge>;
}
