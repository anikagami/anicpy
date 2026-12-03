import {
    Combobox,
    ComboboxContent,
    ComboboxEmpty,
    ComboboxInput,
    ComboboxItem,
    ComboboxList,
    ComboboxTrigger,
    ComboboxValue,
} from '@/components/ui/combobox';
import type { TimezoneOption } from '@/lib/timezones';

interface Props {
    options: TimezoneOption[];
    value: string;
    onChange: (value: string) => void;
    invalid?: boolean;
}

/** A timezone picker shown like a select; the search box is inside the list, empty until you type. */
export function TimezoneCombobox({ options, value, onChange, invalid }: Props) {
    const selected = options.find((option) => option.value === value) ?? options[0];

    return (
        <Combobox
            items={options}
            value={selected}
            itemToStringLabel={(option) => option.label}
            itemToStringValue={(option) => option.value}
            onValueChange={(option) => option && onChange(option.value)}
        >
            <ComboboxTrigger
                aria-label="Timezone"
                aria-invalid={invalid}
                className="flex h-9 w-full items-center justify-between gap-1.5 rounded-md border border-input bg-transparent py-2 pr-2 pl-2.5 text-left text-sm shadow-xs transition-[color,box-shadow] outline-none focus-visible:border-ring focus-visible:ring-3 focus-visible:ring-ring/50 aria-invalid:border-destructive aria-invalid:ring-3 aria-invalid:ring-destructive/20 dark:bg-input/30 dark:hover:bg-input/50"
            >
                <span className="truncate">
                    <ComboboxValue>{(option: TimezoneOption | null) => option?.label}</ComboboxValue>
                </span>
            </ComboboxTrigger>
            <ComboboxContent>
                <ComboboxInput showTrigger={false} placeholder="Search timezones" />
                <ComboboxEmpty>No timezone found.</ComboboxEmpty>
                <ComboboxList>
                    {(option: TimezoneOption) => (
                        <ComboboxItem key={option.value} value={option}>
                            {option.label}
                        </ComboboxItem>
                    )}
                </ComboboxList>
            </ComboboxContent>
        </Combobox>
    );
}
