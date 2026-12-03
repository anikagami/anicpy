import type { AccountLabel, Media, Provider } from './anicpy';

export type ConnectionStatus = 'connected' | 'reauthorization_required' | 'disconnected';

export type Schedule = 'manual' | 'weekly' | 'every_2_weeks' | 'monthly';

export interface ConnectionRow extends AccountLabel {
    id: string;
    providerName: string;
    status: ConnectionStatus;
    health: string;
    healthDetail: string | null;
    needsAttention: boolean;
    /** The lists backed up, and the lists the provider could supply. */
    lists: Media[];
    availableLists: Media[];
    /** A connected account that supplies several lists and has not been asked which to back up yet. */
    needsListChoice: boolean;
    schedule: Schedule;
    scheduleLabel: string;
    scheduleTime: string;
    scheduleTimezone: string | null;
    timezone: string;
    keepLast: number | null;
    maxAgeDays: number | null;
    retention: string;
    nextBackup: string | null;
    snapshots: number;
    snapshotBytes: number;
}

export interface ProviderNote {
    provider: Provider;
    name: string;
    note: string;
}

export interface Awaiting {
    provider: Provider;
    providerName: string;
    reconnecting: string | null;
}

export interface Pairing {
    id: number;
    state: 'pending' | 'completed' | 'denied' | 'expired' | 'failed';
    userCode: string | null;
    verificationUri: string | null;
    verificationUriComplete: string | null;
    expiresAt: string | null;
    interval: number;
    reconnecting: string | null;
    message: string | null;
}

export interface ProviderAppProps {
    saved: boolean;
    clientId: string | null;
    hasSecret: boolean;
    appType: 'web' | 'other';
    callbackUrl: string;
    defaultCallbackUrl: string;
    homepageUrl: string;
    affected: AccountLabel[];
    reconnecting: { id: string; username: string } | null;
}
