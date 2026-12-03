import { Link, router } from '@inertiajs/react';
import { ArrowDownIcon, ArrowUpDownIcon, ArrowUpIcon, SearchIcon, XIcon } from 'lucide-react';
import { memo, useCallback, useDeferredValue, useEffect, useState } from 'react';

import { AccountSelect } from '@/components/account-select';
import { EntryDetailsDialog } from '@/components/lists/entry-details-dialog';
import { EntryStatus } from '@/components/lists/entry-status';
import { SlowListNotice } from '@/components/lists/slow-list-notice';
import { StatusBreakdown } from '@/components/lists/status-breakdown';
import { PageHeader } from '@/components/page-header';
import { Pager } from '@/components/pager';
import { ProviderMark, providerName } from '@/components/provider';
import { Time } from '@/components/time';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Empty, EmptyContent, EmptyDescription, EmptyHeader } from '@/components/ui/empty';
import { InputGroup, InputGroupAddon, InputGroupButton, InputGroupInput } from '@/components/ui/input-group';
import { Select, SelectContent, SelectGroup, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { Spinner } from '@/components/ui/spinner';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { pluralize } from '@/lib/format';
import { useSlowListNotice } from '@/lib/list-timing';
import type { Provider } from '@/types/anicpy';
import type { ListEntryRow, ListFilters, ListProps, SortColumn } from '@/types/lists';
import { statusLabel } from '@/components/lists/entry-status';

const ALL_STATUSES = '';
const NO_ROWS: ListEntryRow[] = [];
/** A list up to this long draws almost at once, so a spinner would only make the page jump. */
const DEFER_ABOVE = 500;

function count(value: ListEntryRow['progress']) {
    return value ? `${value.done} / ${value.total ?? '?'}` : '—';
}

export function ListBrowser(props: ListProps) {
    const { mediaType, state, candidates, connection, columns, version, notices, statuses, filters, entries } = props;
    const path = mediaType === 'anime' ? '/anime-list' : '/manga-list';
    const noun = mediaType === 'anime' ? 'anime list' : 'manga list';

    const [search, setSearch] = useState(filters.q);
    const [opened, setOpened] = useState<{ id: number; title: string } | null>(null);
    const [loaded, setLoaded] = useState(false);
    // A long list on one page draws its rows after the rest of the page, as an interruptible update: the header,
    // search and totals show at once and the page stays usable while the table fills in.
    const deferredRows = useDeferredValue(entries?.data ?? NO_ROWS, NO_ROWS);
    const deferring = props.fullView && (entries?.data.length ?? 0) > DEFER_ABOVE;
    const rowData = deferring ? deferredRows : (entries?.data ?? NO_ROWS);
    const drawing = deferring && deferredRows !== entries?.data;
    // Only the one-page view can be slow: a page of 25 rows never is. It is timed until the rows are drawn.
    const slowNotice = useSlowListNotice(rowData, props.fullView && state === 'ready' && !drawing);

    function visit(next: Partial<ListFilters>, options: { connection?: string; keepStatus?: boolean } = {}) {
        const merged = { ...filters, ...next };
        const query: Record<string, string> = {};
        const account = options.connection ?? connection?.id;

        if (account) {
            query.connection = account;
        }
        if (merged.q) {
            query.q = merged.q;
        }
        if (merged.status && options.keepStatus !== false) {
            query.status = merged.status;
        }
        if (merged.sortBy !== 'title') {
            query.sortBy = merged.sortBy;
        }
        if (merged.sortDirection !== 'asc') {
            query.sortDirection = merged.sortDirection;
        }

        router.get(path, query, {
            preserveState: true,
            preserveScroll: true,
            replace: true,
            only: options.connection ? undefined : ['entries', 'filters', 'statuses'],
        });
    }

    // Typing waits 300 ms, then reloads only the entries so the box keeps its focus and the page its place.
    useEffect(() => {
        if (search === filters.q) {
            return;
        }

        const timer = setTimeout(() => visit({ q: search }), 300);

        return () => clearTimeout(timer);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [search]);

    function sortBy(column: SortColumn) {
        visit({
            sortBy: column,
            sortDirection: filters.sortBy === column && filters.sortDirection === 'asc' ? 'desc' : 'asc',
        });
    }

    // Stable, so the rows below are not drawn again each time the dialog changes.
    const open = useCallback((entry: ListEntryRow) => {
        setOpened({ id: entry.id, title: entry.title });
        setLoaded(false);
        router.reload({
            only: ['entry'],
            data: { entry: entry.id },
            preserveUrl: true,
            onFinish: () => setLoaded(true),
        });
    }, []);

    const header = (
        <PageHeader
            title={mediaType === 'anime' ? 'Anime list' : 'Manga list'}
            description="Browse the current backed-up list for each account."
        />
    );

    if (state === 'no_accounts') {
        return (
            <>
                {header}
                <Placeholder
                    action={{ href: '/connections', label: 'Add a connection' }}
                    text="No accounts are connected yet, so there is no list to browse."
                />
            </>
        );
    }

    if (state === 'unsupported') {
        return (
            <>
                {header}
                <Placeholder
                    action={{ href: '/connections', label: 'Manage connections' }}
                    text={`None of the connected accounts supplies a ${noun}. Providers that do: ${props.supporting.join(', ')}.`}
                />
            </>
        );
    }

    const sortable = (column: SortColumn, label: string) => {
        const active = filters.sortBy === column;
        const Icon = !active ? ArrowUpDownIcon : filters.sortDirection === 'asc' ? ArrowUpIcon : ArrowDownIcon;

        return (
            <TableHead aria-sort={active ? (filters.sortDirection === 'asc' ? 'ascending' : 'descending') : undefined}>
                <Button variant="ghost" size="sm" className="-ml-2.5" onClick={() => sortBy(column)}>
                    {label}
                    <Icon data-icon="inline-end" className={active ? undefined : 'text-muted-foreground'} />
                </Button>
            </TableHead>
        );
    };

    const head = (
        <TableHeader>
            <TableRow>
                {sortable('title', 'Title')}
                {columns.status && sortable('status', 'Status')}
                {columns.progress && sortable('progress', 'Progress')}
                {columns.chapters && sortable('chapters', 'Chapters')}
                {columns.volumes && sortable('volumes', 'Volumes')}
                {columns.score && sortable('score', 'Score')}
            </TableRow>
        </TableHeader>
    );

    const statusItems = [
        { value: ALL_STATUSES, label: 'All statuses' },
        ...statuses.map((status) => ({
            value: status.value,
            label: `${statusLabel(status.value, mediaType)} (${status.count})`,
        })),
    ];
    const browsing = state === 'ready';

    return (
        <>
            {header}

            <div className="flex flex-col gap-5">
                <div className="flex flex-wrap items-center gap-3">
                    {candidates.length > 1 && connection && (
                        <AccountSelect
                            accounts={candidates}
                            value={connection.id}
                            onValueChange={(value) => visit({ status: '' }, { connection: value, keepStatus: false })}
                        />
                    )}

                    {browsing && (
                        <InputGroup className="w-full max-w-sm">
                            <InputGroupAddon>
                                <SearchIcon />
                            </InputGroupAddon>
                            <InputGroupInput
                                value={search}
                                placeholder="Search titles and notes"
                                aria-label="Search titles and notes"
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
                    )}

                    {browsing && columns.status && statuses.length > 0 && (
                        <Select
                            items={statusItems}
                            value={filters.status}
                            onValueChange={(value) => visit({ status: value ?? ALL_STATUSES })}
                        >
                            <SelectTrigger className="min-w-44" aria-label="Status">
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectGroup>
                                    {statusItems.map((item) => (
                                        <SelectItem key={item.value} value={item.value}>
                                            {item.label}
                                        </SelectItem>
                                    ))}
                                </SelectGroup>
                            </SelectContent>
                        </Select>
                    )}
                </div>

                {connection && version && (
                    <p className="flex flex-wrap items-center gap-x-2 gap-y-1 text-sm text-muted-foreground">
                        <ProviderMark provider={connection.provider} />
                        <span className="font-medium text-foreground">{connection.username}</span>
                        <span>·</span>
                        <span>
                            Version {version.number} · {pluralize(version.entries, 'entry', 'entries')}
                        </span>
                        <span>·</span>
                        <Time value={version.createdAt} />
                        {props.fullView && slowNotice.slow && slowNotice.milliseconds !== null && (
                            <SlowListNotice
                                entries={version.entries}
                                milliseconds={slowNotice.milliseconds}
                                onDismiss={slowNotice.dismiss}
                            />
                        )}
                    </p>
                )}

                {notices.map((notice) => (
                    <Alert key={notice} variant="warning">
                        <AlertDescription>{notice}</AlertDescription>
                    </Alert>
                ))}

                {state === 'never_backed_up' && (
                    <Placeholder text={`This account's ${noun} has not been backed up yet.`} />
                )}
                {state === 'disabled' && (
                    <Placeholder
                        action={{ href: '/connections', label: 'Manage connections' }}
                        text={`The ${noun} is not backed up for this account. Turn it on in the account's settings.`}
                    />
                )}
                {state === 'empty' && <Placeholder text="This list is empty." />}

                {browsing && entries && entries.total === 0 && <Placeholder text="No entries match the search." />}

                {browsing && entries && entries.total > 0 && (
                    <>
                        {columns.status && statuses.length > 0 && (
                            <StatusBreakdown statuses={statuses} media={mediaType} />
                        )}

                        <div className="relative rounded-xl border" aria-busy={drawing}>
                            {drawing && (
                                <div className="absolute inset-x-0 top-24 z-10 flex justify-center">
                                    <span className="flex items-center gap-2 rounded-full border bg-background px-3 py-1.5 text-sm text-muted-foreground shadow-xs">
                                        <Spinner />
                                        Loading entries…
                                    </span>
                                </div>
                            )}
                            <Table className={drawing ? 'opacity-50 transition-opacity' : undefined}>
                                {head}
                                <TableBody>
                                    <Rows
                                        entries={rowData}
                                        columns={columns}
                                        media={mediaType}
                                        provider={connection?.provider}
                                        onOpen={open}
                                    />
                                </TableBody>
                            </Table>
                            {drawing && rowData.length === 0 && <div className="h-48" />}
                        </div>

                        {!props.fullView && <Pager page={entries} only={['entries']} />}
                    </>
                )}
            </div>

            <EntryDetailsDialog
                open={opened !== null}
                onClose={() => setOpened(null)}
                media={mediaType}
                title={opened?.title ?? ''}
                entry={opened ? (props.entry?.id === opened.id ? props.entry : loaded ? null : undefined) : undefined}
            />
        </>
    );
}

/** Every row of a long list is drawn once, not again when only the details dialog changes. */
const Rows = memo(function Rows({
    entries,
    columns,
    media,
    provider,
    onOpen,
}: {
    entries: ListEntryRow[];
    columns: ListProps['columns'];
    media: ListProps['mediaType'];
    provider?: Provider;
    onOpen: (entry: ListEntryRow) => void;
}) {
    return entries.map((entry) => (
        <TableRow key={entry.id}>
            <TableCell className="max-w-md whitespace-normal">
                <button type="button" className="entry-title" onClick={() => onOpen(entry)}>
                    {entry.title}
                </button>
                {entry.url && provider && (
                    <a
                        href={entry.url}
                        target="_blank"
                        rel="noopener noreferrer"
                        aria-label={`Open ${entry.title} on ${providerName(provider)}`}
                        title={`Open on ${providerName(provider)}`}
                        className="icon-external-link ml-2 inline-block size-3.5 align-middle text-muted-foreground hover:text-foreground"
                    />
                )}
            </TableCell>
            {columns.status && (
                <TableCell>
                    <EntryStatus status={entry.status} media={media} />
                </TableCell>
            )}
            {columns.progress && <TableCell className="tabular-nums">{count(entry.progress)}</TableCell>}
            {columns.chapters && <TableCell className="tabular-nums">{count(entry.chapters)}</TableCell>}
            {columns.volumes && <TableCell className="tabular-nums">{count(entry.volumes)}</TableCell>}
            {columns.score && <TableCell className="tabular-nums">{entry.score ?? '—'}</TableCell>}
        </TableRow>
    ));
});

function Placeholder({ text, action }: { text: string; action?: { href: string; label: string } }) {
    return (
        <Empty className="border">
            <EmptyHeader>
                <EmptyDescription>{text}</EmptyDescription>
            </EmptyHeader>
            {action && (
                <EmptyContent>
                    <Button render={<Link href={action.href} />} nativeButton={false}>
                        {action.label}
                    </Button>
                </EmptyContent>
            )}
        </Empty>
    );
}
