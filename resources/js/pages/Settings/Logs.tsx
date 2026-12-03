import { Deferred, router } from '@inertiajs/react';
import { DownloadIcon, RefreshCwIcon, SearchIcon, Trash2Icon, XIcon } from 'lucide-react';
import { useEffect, useState } from 'react';

import { LogEntries, levels } from '@/components/logs/log-entries';
import { DeleteLogDialog } from '@/components/logs/delete-log-dialog';
import { SettingsLayout } from '@/components/settings-layout';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Empty, EmptyDescription, EmptyHeader } from '@/components/ui/empty';
import { InputGroup, InputGroupAddon, InputGroupButton, InputGroupInput } from '@/components/ui/input-group';
import { Select, SelectContent, SelectGroup, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { Skeleton } from '@/components/ui/skeleton';
import { Spinner } from '@/components/ui/spinner';
import { formatBytes } from '@/lib/format';
import type { LogsProps } from '@/types/logs';

const ANY = '';
const PAGE = 50;
const WINDOW_BYTES = 5 * 1024 * 1024;

export default function Logs({ files, file, filters, limit, excerpt }: LogsProps) {
    const [search, setSearch] = useState(filters.q);
    const [deleting, setDeleting] = useState(false);
    const [loadingMore, setLoadingMore] = useState(false);
    const selected = files.find((candidate) => candidate.name === file) ?? null;

    function visit(next: { file?: string; level?: string; q?: string; limit?: number }, keep = false) {
        const merged = { file: file ?? '', level: filters.level ?? ANY, q: filters.q, limit: PAGE, ...next };
        const query: Record<string, string | number> = {};

        if (merged.file) {
            query.file = merged.file;
        }
        if (merged.level) {
            query.level = merged.level;
        }
        if (merged.q) {
            query.q = merged.q;
        }
        if (merged.limit !== PAGE) {
            query.limit = merged.limit;
        }

        router.get('/settings/logs', query, {
            preserveState: true,
            preserveScroll: true,
            replace: true,
            only: keep ? ['excerpt', 'filters', 'limit'] : undefined,
            onFinish: () => setLoadingMore(false),
        });
    }

    // Typing waits 300 ms before the file is read again.
    useEffect(() => {
        if (search === filters.q) {
            return;
        }

        const timer = setTimeout(() => visit({ q: search }, true), 300);

        return () => clearTimeout(timer);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [search]);

    function refresh() {
        router.reload({ only: ['files', 'excerpt'] });
    }

    function showMore() {
        setLoadingMore(true);
        visit({ limit: limit + PAGE }, true);
    }

    const fileItems = files.map((candidate) => ({
        value: candidate.name,
        label: `${candidate.name} (${formatBytes(candidate.size)})`,
    }));
    const levelItems = [{ value: ANY, label: 'Any level' }, ...levels];
    const filtered = !!filters.level || !!filters.q;

    return (
        <SettingsLayout wide title="Logs" description="What anicpy has recorded, newest first.">
            {files.length === 0 ? (
                <Empty className="border">
                    <EmptyHeader>
                        <EmptyDescription>
                            There are no log files yet. One appears as soon as anicpy has something to record.
                        </EmptyDescription>
                    </EmptyHeader>
                </Empty>
            ) : (
                <div className="flex flex-col gap-5">
                    <div className="flex flex-wrap items-center gap-3">
                        <Select
                            items={fileItems}
                            value={file}
                            onValueChange={(value) => value && visit({ file: value, level: ANY, q: '' })}
                        >
                            <SelectTrigger className="min-w-72" aria-label="Log file">
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectGroup>
                                    {fileItems.map((item) => (
                                        <SelectItem key={item.value} value={item.value}>
                                            {item.label}
                                        </SelectItem>
                                    ))}
                                </SelectGroup>
                            </SelectContent>
                        </Select>

                        <Select
                            items={levelItems}
                            value={filters.level ?? ANY}
                            onValueChange={(value) => visit({ level: value ?? ANY }, true)}
                        >
                            <SelectTrigger className="min-w-36" aria-label="Level">
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectGroup>
                                    {levelItems.map((item) => (
                                        <SelectItem key={item.value} value={item.value}>
                                            {item.label}
                                        </SelectItem>
                                    ))}
                                </SelectGroup>
                            </SelectContent>
                        </Select>

                        <InputGroup className="w-full max-w-xs">
                            <InputGroupAddon>
                                <SearchIcon />
                            </InputGroupAddon>
                            <InputGroupInput
                                value={search}
                                placeholder="Search"
                                aria-label="Search the log"
                                onChange={(event) => setSearch(event.target.value)}
                            />
                            {search && (
                                <InputGroupAddon align="inline-end">
                                    <InputGroupButton
                                        size="icon-xs"
                                        aria-label="Clear search"
                                        onClick={() => setSearch('')}
                                    >
                                        <XIcon />
                                    </InputGroupButton>
                                </InputGroupAddon>
                            )}
                        </InputGroup>

                        <div className="ml-auto flex items-center gap-2">
                            <Button variant="outline" onClick={refresh}>
                                <RefreshCwIcon data-icon="inline-start" />
                                Refresh
                            </Button>
                            {selected && (
                                <Button
                                    variant="outline"
                                    render={<a href={`/settings/logs/${selected.name}/download`} />}
                                    nativeButton={false}
                                >
                                    <DownloadIcon data-icon="inline-start" />
                                    Download
                                </Button>
                            )}
                            <Button variant="destructive" onClick={() => setDeleting(true)}>
                                <Trash2Icon data-icon="inline-start" />
                                Delete
                            </Button>
                        </div>
                    </div>

                    <Deferred
                        data="excerpt"
                        fallback={
                            <div className="flex flex-col gap-2" aria-busy="true">
                                {Array.from({ length: 6 }, (_, index) => (
                                    <Skeleton key={index} className="h-14 w-full" />
                                ))}
                            </div>
                        }
                    >
                        {excerpt && (
                            <>
                                {excerpt.partial && (
                                    <Alert variant="warning">
                                        <AlertDescription>
                                            This file is large, so only its last {formatBytes(WINDOW_BYTES)} are listed.
                                            Download it to read the rest.
                                        </AlertDescription>
                                    </Alert>
                                )}

                                {excerpt.entries.length === 0 ? (
                                    <Empty className="border">
                                        <EmptyHeader>
                                            <EmptyDescription>
                                                {filtered ? 'No entries match.' : 'This file has no entries.'}
                                            </EmptyDescription>
                                        </EmptyHeader>
                                    </Empty>
                                ) : (
                                    <LogEntries entries={excerpt.entries} />
                                )}

                                {excerpt.hasMore && (
                                    <div className="flex justify-center">
                                        <Button variant="outline" disabled={loadingMore} onClick={showMore}>
                                            {loadingMore && <Spinner data-icon="inline-start" />}
                                            Show more
                                        </Button>
                                    </div>
                                )}
                            </>
                        )}
                    </Deferred>
                </div>
            )}

            <DeleteLogDialog file={selected} open={deleting} onClose={() => setDeleting(false)} />
        </SettingsLayout>
    );
}
