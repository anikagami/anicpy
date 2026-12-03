import type { Changes } from '@/types/anicpy';

export function ChangeCounts({ changes }: { changes: Changes | null }) {
    if (!changes) {
        return <span className="text-sm text-muted-foreground">—</span>;
    }

    if (changes.added + changes.removed + changes.updated === 0) {
        return <span className="text-sm text-muted-foreground">No changes</span>;
    }

    return (
        <span className="flex gap-2 text-sm font-medium tabular-nums">
            <span className="text-success">+{changes.added}</span>
            <span className="text-destructive">−{changes.removed}</span>
            <span className="text-warning">~{changes.updated}</span>
        </span>
    );
}
