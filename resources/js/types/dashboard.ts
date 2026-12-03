import type { AccountLabel, Changes, Media } from './anicpy';

export type SchedulerStatus = 'waiting' | 'healthy' | 'unhealthy';

export type Health =
    | 'healthy'
    | 'backing_up'
    | 'waiting_for_first_backup'
    | 'last_backup_failed'
    | 'needs_reauthorization';

export interface Stats {
    accounts: number;
    needsAttention: number;
    snapshots: number;
    storageBytes: number;
}

export interface Scheduler {
    status: SchedulerStatus;
    lastReport: string | null;
}

export interface LatestVersion {
    media: Media;
    version: number;
    entries: number;
}

export interface Account extends AccountLabel {
    id: string;
    status: 'connected' | 'reauthorization_required';
    health: Health;
    healthDetail: string | null;
    lists: Media[];
    needsListChoice: boolean;
    lastSync: string | null;
    lastChange: string | null;
    nextBackup: string | null;
    latestVersions: LatestVersion[];
}

export interface Run {
    id: number;
    account: AccountLabel;
    media: Media | null;
    trigger: 'manual' | 'scheduled';
    status: 'running' | 'completed' | 'failed';
    startedAt: string;
    error: string | null;
    changes: Changes | null;
}
