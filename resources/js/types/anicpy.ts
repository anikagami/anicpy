export type Provider = 'anica' | 'anilist' | 'myanimelist';

export type Media = 'anime' | 'manga';

export interface AccountLabel {
    provider: Provider;
    username: string;
    displayName: string | null;
}

export interface Changes {
    added: number;
    removed: number;
    updated: number;
}
