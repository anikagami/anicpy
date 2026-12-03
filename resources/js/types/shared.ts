export type ToastKind = 'success' | 'warning' | 'danger';

export interface Toast {
    kind: ToastKind;
    message: string;
}

export type SharedProps = {
    name: string;
    appVersion: string;
    status?: string | null;
    providerApps: {
        myanimelist: boolean;
        anilist: boolean;
    };
    timezone: string;
    timezones?: string[];
    accountsEnabled: boolean;
    auth: {
        user: { name: string; email: string } | null;
    };
};
