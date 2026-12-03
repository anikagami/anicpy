const units: Array<[Intl.RelativeTimeFormatUnit, number]> = [
    ['year', 365 * 24 * 60 * 60],
    ['month', 30 * 24 * 60 * 60],
    ['week', 7 * 24 * 60 * 60],
    ['day', 24 * 60 * 60],
    ['hour', 60 * 60],
    ['minute', 60],
];

const relative = new Intl.RelativeTimeFormat('en', { numeric: 'auto' });

export function relativeTime(iso: string, now = Date.now()): string {
    const seconds = Math.round((new Date(iso).getTime() - now) / 1000);

    if (Math.abs(seconds) < 60) {
        return seconds < 0 ? 'just now' : 'in a moment';
    }

    const [unit, size] = units.find(([, size]) => Math.abs(seconds) >= size) ?? units[units.length - 1];

    return relative.format(Math.trunc(seconds / size), unit);
}

/** `M j, Y H:i` in the given zone, such as `Dec 2, 2026 17:44`, with the zone's abbreviation when asked. */
export function absoluteTime(iso: string, timeZone = 'UTC', withZone = false): string {
    const parts = new Intl.DateTimeFormat('en', {
        timeZone,
        month: 'short',
        day: 'numeric',
        year: 'numeric',
        hour: '2-digit',
        minute: '2-digit',
        hourCycle: 'h23',
        ...(withZone && { timeZoneName: 'short' as const }),
    }).formatToParts(new Date(iso));
    const part = (type: Intl.DateTimeFormatPartTypes) => parts.find((entry) => entry.type === type)?.value;
    const time = `${part('month')} ${part('day')}, ${part('year')} ${part('hour')}:${part('minute')}`;

    return withZone ? `${time} ${part('timeZoneName')}` : time;
}

export function formatBytes(bytes: number): string {
    if (bytes < 1024) {
        return `${bytes} B`;
    }

    const suffixes = ['KB', 'MB', 'GB', 'TB'];
    let value = bytes / 1024;
    let index = 0;

    while (value >= 1024 && index < suffixes.length - 1) {
        value /= 1024;
        index++;
    }

    return `${value.toFixed(1)} ${suffixes[index]}`;
}

export function pluralize(count: number, singular: string, plural = `${singular}s`): string {
    return `${count.toLocaleString('en')} ${count === 1 ? singular : plural}`;
}

/** The two largest units of the time between two instants: `3s`, `1m 12s`, `2h 5m`, `1d 3h`. */
export function formatDuration(from: string, to: string): string {
    let seconds = Math.max(0, Math.round((new Date(to).getTime() - new Date(from).getTime()) / 1000));
    const parts: string[] = [];

    for (const [unit, size] of [
        ['d', 86_400],
        ['h', 3_600],
        ['m', 60],
        ['s', 1],
    ] as const) {
        const amount = Math.floor(seconds / size);

        seconds -= amount * size;

        if (amount > 0 || (parts.length > 0 && parts.length < 2)) {
            parts.push(`${amount}${unit}`);
        }
        if (parts.length === 2) {
            break;
        }
    }

    return parts.length > 0 ? parts.join(' ') : '0s';
}
