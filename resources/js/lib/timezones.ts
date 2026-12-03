export interface TimezoneOption {
    value: string;
    label: string;
    offset: number;
}

function offsetMinutes(timeZone: string): number | null {
    let name: string | undefined;

    try {
        name = new Intl.DateTimeFormat('en', { timeZone, timeZoneName: 'longOffset' })
            .formatToParts(new Date())
            .find((part) => part.type === 'timeZoneName')?.value;
    } catch {
        return null; // A name the browser does not know cannot be offered.
    }

    const match = name?.match(/GMT([+-])(\d{2}):(\d{2})/);

    if (!match) {
        return 0;
    }

    return (match[1] === '-' ? -1 : 1) * (Number(match[2]) * 60 + Number(match[3]));
}

function gmt(offset: number): string {
    const sign = offset < 0 ? '-' : '+';
    const absolute = Math.abs(offset);

    return `GMT ${sign}${String(Math.floor(absolute / 60)).padStart(2, '0')}:${String(absolute % 60).padStart(2, '0')}`;
}

/** `(GMT +09:00) Asia/Tokyo`, sorted by offset and then name. */
export function timezoneOptions(zones: string[]): TimezoneOption[] {
    return zones
        .flatMap((value) => {
            const offset = offsetMinutes(value);

            return offset === null ? [] : [{ value, offset, label: `(${gmt(offset)}) ${value}` }];
        })
        .sort((a, b) => a.offset - b.offset || a.value.localeCompare(b.value));
}
