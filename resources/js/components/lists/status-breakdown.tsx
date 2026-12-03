import { statusLabel, statusVariant } from '@/components/lists/entry-status';
import { pluralize } from '@/lib/format';
import type { Media } from '@/types/anicpy';
import type { ListProps } from '@/types/lists';

const colors = {
    success: 'bg-success',
    warning: 'bg-warning',
    info: 'bg-info',
    destructive: 'bg-destructive',
    secondary: 'bg-muted-foreground/40',
} as const;

/** From what is under way to what is not: watching, completed, on hold, dropped, planned. */
const order = ['watching', 'reading', 'current', 'repeating', 'completed', 'on_hold', 'paused', 'dropped', 'planning'];

function rank(status: string) {
    const index = order.indexOf(status);

    return index === -1 ? order.length : index;
}

function percent(count: number, total: number) {
    const share = (count / total) * 100;

    return share > 0 && share < 1 ? '<1%' : `${Math.round(share)}%`;
}

/** One bar split by status in the colors of the status badges, with each status's count and share under it. */
export function StatusBreakdown({ statuses, media }: { statuses: ListProps['statuses']; media: Media }) {
    const total = statuses.reduce((sum, status) => sum + status.count, 0);

    if (total === 0) {
        return null;
    }

    const segments = [...statuses].sort((a, b) => rank(a.value) - rank(b.value) || a.value.localeCompare(b.value));

    return (
        <div className="flex flex-col gap-3">
            <div
                role="img"
                aria-label={`${pluralize(total, 'entry', 'entries')} by status`}
                className="flex h-2 w-full gap-0.5 overflow-hidden rounded-full"
            >
                {segments.map((status) => (
                    <div
                        key={status.value}
                        className={colors[statusVariant(status.value)]}
                        style={{ flex: `${status.count} 1 0` }}
                    />
                ))}
            </div>

            <ul className="flex w-full flex-wrap justify-between gap-x-5 gap-y-1 text-sm">
                {segments.map((status) => (
                    <li key={status.value} className="flex items-center gap-2">
                        <span className={`size-2 rounded-full ${colors[statusVariant(status.value)]}`} />
                        <span>{statusLabel(status.value, media)}</span>
                        <span className="text-muted-foreground tabular-nums">
                            {status.count} · {percent(status.count, total)}
                        </span>
                    </li>
                ))}
            </ul>
        </div>
    );
}
