import { Badge } from '@/components/ui/badge';
import type { Media } from '@/types/anicpy';

type Variant = 'success' | 'warning' | 'secondary' | 'destructive' | 'info';

const variants: Record<string, Variant> = {
    watching: 'success',
    reading: 'success',
    current: 'success',
    repeating: 'success',
    planning: 'warning',
    on_hold: 'secondary',
    paused: 'secondary',
    dropped: 'destructive',
    completed: 'info',
};

// AniList sends its statuses in capitals (`CURRENT`), the other providers in lower case.
export function statusVariant(status: string): Variant {
    return variants[status.toLowerCase()] ?? 'secondary';
}

/** `current` is Watching or Reading and `repeating` Rewatching or Rereading; the rest read as their raw value. */
export function statusLabel(status: string, media: Media): string {
    const key = status.toLowerCase();

    switch (key) {
        case 'current':
            return media === 'anime' ? 'Watching' : 'Reading';
        case 'repeating':
            return media === 'anime' ? 'Rewatching' : 'Rereading';
        case 'paused':
            return 'On hold';
    }

    const text = key.replaceAll('_', ' ');

    return text.charAt(0).toUpperCase() + text.slice(1);
}

export function EntryStatus({ status, media }: { status: string | null; media: Media }) {
    if (!status) {
        return <span className="text-muted-foreground">—</span>;
    }

    return <Badge variant={statusVariant(status)}>{statusLabel(status, media)}</Badge>;
}
