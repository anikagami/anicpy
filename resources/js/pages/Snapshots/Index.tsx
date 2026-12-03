import { Link } from '@inertiajs/react';
import { DownloadIcon, GitCompareIcon, Trash2Icon } from 'lucide-react';
import { useState } from 'react';

import { ChangeCounts } from '@/components/change-counts';
import { PageHeader } from '@/components/page-header';
import { Pager } from '@/components/pager';
import { ProviderMark } from '@/components/provider';
import { DeleteSnapshotDialog, PruneDialog } from '@/components/snapshots/delete-dialogs';
import { mediaName, SnapshotScope } from '@/components/snapshots/scope';
import { Time } from '@/components/time';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Empty, EmptyContent, EmptyDescription, EmptyHeader } from '@/components/ui/empty';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { formatBytes, pluralize } from '@/lib/format';
import type { SnapshotRow, SnapshotsIndexProps } from '@/types/snapshots';

export default function Index(props: SnapshotsIndexProps) {
    const { candidates, connection, lists, media, snapshots, highlight } = props;
    const [deleting, setDeleting] = useState<SnapshotRow | null>(null);
    const [pruning, setPruning] = useState(false);

    const header = <PageHeader title="Snapshots" description="Historical backup snapshots and comparisons." />;

    if (!connection) {
        return (
            <>
                {header}
                <Empty className="border">
                    <EmptyHeader>
                        <EmptyDescription>No accounts are connected yet, so there are no snapshots.</EmptyDescription>
                    </EmptyHeader>
                    <EmptyContent>
                        <Button render={<Link href="/connections" />} nativeButton={false}>
                            Add a connection
                        </Button>
                    </EmptyContent>
                </Empty>
            </>
        );
    }

    const expiredCount = props.expiredCount ?? 0;
    const compare = new URLSearchParams({ connection: connection.id, ...(media && { list: media }) });

    return (
        <>
            {header}

            <div className="flex flex-col gap-5">
                <div className="flex flex-wrap items-start gap-3">
                    <SnapshotScope path="/snapshots" {...{ candidates, connection, lists, media }} />
                </div>

                <div className="flex flex-wrap items-center justify-between gap-3">
                    <p className="flex flex-wrap items-center gap-x-2 gap-y-1 text-sm text-muted-foreground">
                        <ProviderMark provider={connection.provider} />
                        <span className="font-medium text-foreground">
                            {connection.displayName ?? connection.username}
                        </span>
                        {media && lists.length > 1 && <span>· {mediaName[media]}</span>}
                        {snapshots && <span>· {pluralize(props.total ?? 0, 'snapshot')}</span>}
                        <span>· {connection.retention}</span>
                    </p>

                    <div className="flex flex-wrap items-center gap-2">
                        {props.hasPrevious && (
                            <Button
                                variant="outline"
                                render={<Link href={`/snapshots/compare?${compare}`} />}
                                nativeButton={false}
                            >
                                <GitCompareIcon data-icon="inline-start" />
                                Compare the latest two versions
                            </Button>
                        )}
                        {expiredCount > 0 && (
                            <Button variant="outline" onClick={() => setPruning(true)}>
                                <Trash2Icon data-icon="inline-start" />
                                Delete {pluralize(expiredCount, 'snapshot')} outside retention
                            </Button>
                        )}
                    </div>
                </div>

                {(!snapshots || snapshots.total === 0) && (
                    <Empty className="border">
                        <EmptyHeader>
                            <EmptyDescription>No snapshots have been created for this account yet.</EmptyDescription>
                        </EmptyHeader>
                    </Empty>
                )}

                {snapshots && snapshots.total > 0 && (
                    <>
                        <div className="rounded-xl border">
                            <Table>
                                <TableHeader>
                                    <TableRow>
                                        <TableHead>Version</TableHead>
                                        <TableHead>Created</TableHead>
                                        <TableHead>Entries</TableHead>
                                        <TableHead>Changes</TableHead>
                                        <TableHead>Size</TableHead>
                                        <TableHead className="text-right">Actions</TableHead>
                                    </TableRow>
                                </TableHeader>
                                <TableBody>
                                    {snapshots.data.map((snapshot) => (
                                        <TableRow
                                            key={snapshot.id}
                                            data-state={snapshot.version === highlight ? 'selected' : undefined}
                                        >
                                            <TableCell>
                                                <span className="flex items-center gap-2">
                                                    <span className="font-medium">Version {snapshot.version}</span>
                                                    {snapshot.current && <Badge variant="success">Current</Badge>}
                                                    {snapshot.previous && <Badge variant="info">Previous</Badge>}
                                                </span>
                                            </TableCell>
                                            <TableCell>
                                                <Time value={snapshot.createdAt} absolute tooltip={false} />
                                            </TableCell>
                                            <TableCell className="tabular-nums">
                                                {snapshot.entries.toLocaleString('en')}
                                            </TableCell>
                                            <TableCell>
                                                <ChangeCounts changes={snapshot.changes} />
                                            </TableCell>
                                            <TableCell className="tabular-nums">
                                                {formatBytes(snapshot.sizeBytes)}
                                            </TableCell>
                                            <TableCell>
                                                <div className="flex items-center justify-end gap-1">
                                                    {snapshot.fileMissing ? (
                                                        <Badge variant="destructive">File missing</Badge>
                                                    ) : (
                                                        <>
                                                            <Button
                                                                variant="outline"
                                                                size="sm"
                                                                render={
                                                                    <a href={`/snapshots/${snapshot.id}/download`} />
                                                                }
                                                                nativeButton={false}
                                                            >
                                                                <DownloadIcon data-icon="inline-start" />
                                                                .json.gz
                                                            </Button>
                                                            <Button
                                                                variant="outline"
                                                                size="sm"
                                                                render={
                                                                    <a
                                                                        href={`/snapshots/${snapshot.id}/download.json`}
                                                                    />
                                                                }
                                                                nativeButton={false}
                                                            >
                                                                <DownloadIcon data-icon="inline-start" />
                                                                .json
                                                            </Button>
                                                        </>
                                                    )}
                                                    <Button
                                                        variant="ghost"
                                                        size="icon-sm"
                                                        aria-label={`Delete version ${snapshot.version}`}
                                                        onClick={() => setDeleting(snapshot)}
                                                    >
                                                        <Trash2Icon />
                                                    </Button>
                                                </div>
                                            </TableCell>
                                        </TableRow>
                                    ))}
                                </TableBody>
                            </Table>
                        </div>

                        <Pager page={snapshots} />
                    </>
                )}
            </div>

            {media && (
                <>
                    <DeleteSnapshotDialog
                        snapshot={deleting}
                        page={snapshots?.current_page ?? 1}
                        scope={{ connection: connection.id, media }}
                        onClose={() => setDeleting(null)}
                    />
                    <PruneDialog
                        open={pruning}
                        count={expiredCount}
                        scope={{ connection: connection.id, media }}
                        onClose={() => setPruning(false)}
                    />
                </>
            )}
        </>
    );
}
