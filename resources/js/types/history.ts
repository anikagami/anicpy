import type { RunStatus, RunTrigger } from '@/components/run-status';

import type { AccountLabel, Changes, Media } from './anicpy';
import type { Paginated } from './lists';
import type { SnapshotCandidate } from './snapshots';

export interface HistoryRun {
    id: number;
    account: AccountLabel;
    media: Media | null;
    trigger: RunTrigger;
    status: RunStatus;
    startedAt: string;
    finishedAt: string | null;
    error: string | null;
    changes: Changes | null;
    snapshot: { connection: string; media: Media; version: number } | null;
}

export interface HistoryProps {
    candidates: SnapshotCandidate[];
    filters: { connection: string; status: string };
    runs: Paginated<HistoryRun>;
    any: boolean;
}
