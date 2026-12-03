import type { AccountLabel, Changes, Media, Provider } from './anicpy';
import type { Paginated } from './lists';

export interface SnapshotCandidate {
    id: string;
    label: string;
    name: string;
    provider: Provider;
}

export interface SnapshotConnection extends AccountLabel {
    id: string;
    retention: string;
}

export interface ListCard {
    media: Media;
    enabled: boolean;
    version: { number: number; entries: number } | null;
    changedAt: string | null;
}

export interface SnapshotScopeProps {
    candidates: SnapshotCandidate[];
    connection: SnapshotConnection | null;
    lists: ListCard[];
    media: Media | null;
}

export interface SnapshotRow {
    id: string;
    version: number;
    current: boolean;
    previous: boolean;
    createdAt: string;
    entries: number;
    changes: Changes | null;
    sizeBytes: number;
    fileMissing: boolean;
}

export interface SnapshotsIndexProps extends SnapshotScopeProps {
    total?: number;
    expiredCount?: number;
    hasPrevious?: boolean;
    highlight?: number | null;
    snapshots: Paginated<SnapshotRow> | null;
}

export type CompareState = 'none' | 'no_backup' | 'single_version' | 'incomplete' | 'unknown' | 'same' | 'ready';

export interface SnapshotChoice {
    number: number;
    createdAt: string;
    entries: number;
}

export interface CompareSide {
    number: number;
    createdAt: string;
}

export interface TitleRow {
    id: string;
    title: string;
}

export interface Titles {
    shown: TitleRow[];
    total: number;
}

export interface Modified {
    id: string;
    title: string;
    fields: Array<{ field: string; before: string; after: string; delta: string | null }>;
}

export interface Comparison {
    error: string | null;
    summary: Changes;
    identical: boolean;
    added: Titles;
    removed: Titles;
    updated: Modified[];
}

export interface CompareProps extends SnapshotScopeProps {
    state: CompareState;
    snapshots?: SnapshotChoice[];
    from?: string | null;
    to?: string | null;
    header?: { from: CompareSide; to: CompareSide; fromFiles: boolean; backwards: boolean } | null;
    comparison?: Comparison;
}
