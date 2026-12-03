import { ChevronRightIcon } from 'lucide-react';

import { Time } from '@/components/time';
import { Badge } from '@/components/ui/badge';
import { Collapsible, CollapsibleContent, CollapsibleTrigger } from '@/components/ui/collapsible';
import { ScrollArea } from '@/components/ui/scroll-area';
import type { LogEntry, LogLevel } from '@/types/logs';

export const levels: Array<{ value: LogLevel; label: string }> = [
    { value: 'error', label: 'Error' },
    { value: 'warning', label: 'Warning' },
    { value: 'info', label: 'Info' },
    { value: 'debug', label: 'Debug' },
    { value: 'trace', label: 'Trace' },
];

const variants: Record<LogLevel, 'destructive' | 'warning' | 'info' | 'secondary' | 'outline'> = {
    error: 'destructive',
    warning: 'warning',
    info: 'info',
    debug: 'secondary',
    trace: 'outline',
};

export function LogEntries({ entries }: { entries: LogEntry[] }) {
    return (
        <ul className="flex flex-col divide-y rounded-xl border">
            {entries.map((entry, index) => (
                <li key={`${entry.time}-${index}`}>
                    <Collapsible>
                        <div className="flex items-start gap-3 px-4 py-3">
                            <Badge variant={variants[entry.level]} className="mt-0.5 w-16 justify-center">
                                {levels.find((level) => level.value === entry.level)?.label}
                            </Badge>
                            <div className="flex min-w-0 flex-1 flex-col gap-1">
                                <span className="text-xs text-muted-foreground">
                                    <Time value={entry.time} absolute />
                                </span>
                                <span className="text-sm break-words">{entry.summary}</span>
                            </div>
                            {entry.details && (
                                <CollapsibleTrigger
                                    className="group mt-0.5 shrink-0 rounded-md p-1 text-muted-foreground hover:bg-muted"
                                    aria-label="Show details"
                                >
                                    <ChevronRightIcon className="size-4 transition-transform group-data-[panel-open]:rotate-90" />
                                </CollapsibleTrigger>
                            )}
                        </div>
                        {entry.details && (
                            <CollapsibleContent>
                                <ScrollArea className="mx-4 mb-3 max-h-96 rounded-md border bg-muted/40">
                                    <pre className="max-h-96 overflow-auto p-3 font-mono text-xs break-words whitespace-pre-wrap">
                                        {entry.details}
                                    </pre>
                                </ScrollArea>
                            </CollapsibleContent>
                        )}
                    </Collapsible>
                </li>
            ))}
        </ul>
    );
}
