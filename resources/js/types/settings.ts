import type { AccountLabel } from './anicpy';
import type { Schedule } from './connections';

export interface Erasure {
    accounts: number;
    snapshots: number;
    storageBytes: number;
}

export interface BackupSettingsForm {
    timezone: string;
    schedule: Schedule;
    keepLast: number | null;
    maxAgeDays: number | null;
    reportStatus: boolean;
    historyMonths: number;
    historyMonthChoices: number[];
}

export interface BackupSettingsProps {
    settings: BackupSettingsForm;
    accountsToReconnect: AccountLabel[];
    erasure: Erasure | null;
}
