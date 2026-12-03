export type LogLevel = 'trace' | 'debug' | 'info' | 'warning' | 'error';

export interface LogFile {
    name: string;
    size: number;
    modifiedAt: string | null;
    writing: boolean;
}

export interface LogEntry {
    level: LogLevel;
    time: string;
    summary: string;
    details: string | null;
}

export interface LogExcerpt {
    entries: LogEntry[];
    hasMore: boolean;
    partial: boolean;
}

export interface LogsProps {
    files: LogFile[];
    file: string | null;
    filters: { level: LogLevel | null; q: string };
    limit: number;
    excerpt?: LogExcerpt;
}
