import { Link, router } from '@inertiajs/react';

import { ChangeCounts } from '@/components/change-counts';
import { AccountSelect } from '@/components/account-select';
import { PageHeader } from '@/components/page-header';
import { Pager } from '@/components/pager';
import { AccountName } from '@/components/provider';
import { RunStatusBadge, triggerLabel } from '@/components/run-status';
import { Time } from '@/components/time';
import { Badge } from '@/components/ui/badge';
import { Empty, EmptyDescription, EmptyHeader } from '@/components/ui/empty';
import { Select, SelectContent, SelectGroup, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { useLivePolling } from '@/hooks/use-live-polling';
import { formatDuration } from '@/lib/format';
import type { HistoryProps } from '@/types/history';

const ANY = '';

const statuses = [
    { value: ANY, label: 'Any status' },
    { value: 'running', label: 'Running' },
    { value: 'completed', label: 'Completed' },
    { value: 'failed', label: 'Failed' },
];

export default function Index({ candidates, filters, runs, any }: HistoryProps) {
    // A run in progress finishes in front of you.
    useLivePolling({ busy: runs.data.some((run) => run.status === 'running'), only: ['runs', 'any'] });

    function filter(next: Partial<HistoryProps['filters']>) {
        const merged = { ...filters, ...next };
        const query: Record<string, string> = {};

        if (merged.connection) {
            query.connection = merged.connection;
        }
        if (merged.status) {
            query.status = merged.status;
        }

        router.get('/sync-history', query, {
            preserveState: true,
            preserveScroll: true,
            replace: true,
            only: ['runs', 'filters', 'any'],
        });
    }

    return (
        <>
            <PageHeader
                title="Synchronization history"
                description="Every backup attempt, with its outcome and changes."
            />

            <div className="flex flex-col gap-5">
                {any && (
                    <div className="flex flex-wrap items-center gap-3">
                        <AccountSelect
                            accounts={candidates}
                            value={filters.connection}
                            all={{ value: ANY, label: 'All accounts' }}
                            onValueChange={(value) => filter({ connection: value })}
                        />

                        <Select
                            items={statuses}
                            value={filters.status}
                            onValueChange={(value) => filter({ status: value ?? ANY })}
                        >
                            <SelectTrigger className="min-w-40" aria-label="Status">
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectGroup>
                                    {statuses.map((status) => (
                                        <SelectItem key={status.value} value={status.value}>
                                            {status.label}
                                        </SelectItem>
                                    ))}
                                </SelectGroup>
                            </SelectContent>
                        </Select>
                    </div>
                )}

                {runs.total === 0 ? (
                    <Empty className="border">
                        <EmptyHeader>
                            <EmptyDescription>
                                {any ? 'No synchronizations match.' : 'No synchronizations have run yet.'}
                            </EmptyDescription>
                        </EmptyHeader>
                    </Empty>
                ) : (
                    <>
                        <div className="rounded-xl border">
                            <Table>
                                <TableHeader>
                                    <TableRow>
                                        <TableHead>Account</TableHead>
                                        <TableHead>Trigger</TableHead>
                                        <TableHead>Started</TableHead>
                                        <TableHead>Duration</TableHead>
                                        <TableHead>Status</TableHead>
                                        <TableHead>Changes</TableHead>
                                        <TableHead>Snapshot</TableHead>
                                    </TableRow>
                                </TableHeader>
                                <TableBody>
                                    {runs.data.map((run) => (
                                        <TableRow key={run.id}>
                                            <TableCell>
                                                <span className="flex items-center gap-2">
                                                    <AccountName account={run.account} />
                                                    {run.media && (
                                                        <Badge variant="secondary" className="capitalize">
                                                            {run.media}
                                                        </Badge>
                                                    )}
                                                </span>
                                            </TableCell>
                                            <TableCell>{triggerLabel[run.trigger]}</TableCell>
                                            <TableCell>
                                                <span className="flex flex-col">
                                                    <Time value={run.startedAt} absolute tooltip={false} />
                                                    <span className="text-xs text-muted-foreground">
                                                        {run.finishedAt ? (
                                                            <>
                                                                Finished{' '}
                                                                <Time value={run.finishedAt} absolute tooltip={false} />
                                                            </>
                                                        ) : (
                                                            'Not finished'
                                                        )}
                                                    </span>
                                                </span>
                                            </TableCell>
                                            <TableCell className="tabular-nums">
                                                {run.finishedAt && run.status !== 'running'
                                                    ? formatDuration(run.startedAt, run.finishedAt)
                                                    : '—'}
                                            </TableCell>
                                            <TableCell className="whitespace-normal">
                                                <span className="flex max-w-xs flex-col items-start gap-1">
                                                    <RunStatusBadge status={run.status} />
                                                    {run.error && (
                                                        <span className="text-xs text-destructive">{run.error}</span>
                                                    )}
                                                </span>
                                            </TableCell>
                                            <TableCell>
                                                <ChangeCounts changes={run.changes} />
                                            </TableCell>
                                            <TableCell>
                                                {run.snapshot && (
                                                    <Link
                                                        className="text-primary underline-offset-4 hover:underline"
                                                        href={`/snapshots?${new URLSearchParams({
                                                            connection: run.snapshot.connection,
                                                            list: run.snapshot.media,
                                                            version: String(run.snapshot.version),
                                                        })}`}
                                                    >
                                                        Version {run.snapshot.version}
                                                    </Link>
                                                )}
                                            </TableCell>
                                        </TableRow>
                                    ))}
                                </TableBody>
                            </Table>
                        </div>

                        <Pager page={runs} only={['runs', 'filters', 'any']} />
                    </>
                )}
            </div>
        </>
    );
}
