import { usePage } from '@inertiajs/react';

import { Tooltip, TooltipContent, TooltipTrigger } from '@/components/ui/tooltip';
import { absoluteTime, relativeTime } from '@/lib/format';
import type { SharedProps } from '@/types/shared';

/** Reads as "2 minutes ago", or as `M j, Y H:i` with `absolute`; the tooltip has the exact time unless `tooltip` is off. */
export function Time({
    value,
    absolute = false,
    tooltip = true,
}: {
    value: string | null;
    absolute?: boolean;
    tooltip?: boolean;
}) {
    const { timezone } = usePage<SharedProps>().props;

    if (!value) {
        return <span className="text-muted-foreground">—</span>;
    }

    const text = absolute ? absoluteTime(value, timezone) : relativeTime(value);

    if (!tooltip) {
        return <time dateTime={value}>{text}</time>;
    }

    return (
        <Tooltip>
            <TooltipTrigger render={<time dateTime={value} />}>{text}</TooltipTrigger>
            <TooltipContent>{absoluteTime(value, timezone, true)}</TooltipContent>
        </Tooltip>
    );
}
