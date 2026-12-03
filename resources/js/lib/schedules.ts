import type { Schedule } from '@/types/connections';

export const schedules: Array<{ value: Schedule; label: string }> = [
    { value: 'manual', label: 'Manual only' },
    { value: 'weekly', label: 'Weekly' },
    { value: 'every_2_weeks', label: 'Every two weeks' },
    { value: 'monthly', label: 'Monthly (every 30 days)' },
];
