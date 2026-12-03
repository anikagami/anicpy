import type { AccountLabel, Media } from './anicpy';
import type { ConnectionStatus } from './connections';
import type { SnapshotCandidate } from './snapshots';

export type ListState = 'no_accounts' | 'unsupported' | 'never_backed_up' | 'disabled' | 'empty' | 'ready';

export interface Count {
    done: number;
    total: number | null;
}

export interface ListEntryRow {
    id: number;
    title: string;
    url: string | null;
    status: string | null;
    progress: Count | null;
    chapters: Count | null;
    volumes: Count | null;
    score: string | null;
}

export interface PaginationLinkData {
    url: string | null;
    label: string;
    page?: number;
    active: boolean;
}

export interface Paginated<T> {
    data: T[];
    links: PaginationLinkData[];
    from: number | null;
    to: number | null;
    total: number;
    current_page: number;
    last_page: number;
}

export interface Fact {
    label: string;
    value: string;
}

export interface EntryDetails {
    id: number;
    title: string;
    status: string | null;
    progress: Fact[];
    score: string | null;
    started: string | null;
    completed: string | null;
    personal: Fact[];
    notes: string | null;
    more: Fact[];
}

export type SortColumn = 'title' | 'status' | 'progress' | 'chapters' | 'volumes' | 'score';

export interface ListFilters {
    q: string;
    status: string;
    sortBy: SortColumn;
    sortDirection: 'asc' | 'desc';
}

export interface ListProps {
    mediaType: Media;
    state: ListState;
    supporting: string[];
    candidates: SnapshotCandidate[];
    connection: ({ id: string; status: ConnectionStatus } & AccountLabel) | null;
    columns: { status: boolean; progress: boolean; chapters: boolean; volumes: boolean; score: boolean };
    version: { number: number; entries: number; createdAt: string } | null;
    notices: string[];
    statuses: Array<{ value: string; count: number }>;
    filters: ListFilters;
    fullView: boolean;
    entries?: Paginated<ListEntryRow>;
    entry?: EntryDetails | null;
}
