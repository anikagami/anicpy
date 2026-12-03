import { useForm, usePage } from '@inertiajs/react';
import { useMemo } from 'react';

import { TimezoneCombobox } from '@/components/timezone-combobox';
import { SaveButton } from '@/components/save-button';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import {
    Field,
    FieldDescription,
    FieldError,
    FieldGroup,
    FieldLabel,
    FieldLegend,
    FieldSet,
} from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import { Select, SelectContent, SelectGroup, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { schedules } from '@/lib/schedules';
import { timezoneOptions } from '@/lib/timezones';
import type { Media } from '@/types/anicpy';
import type { ConnectionRow, Schedule } from '@/types/connections';
import type { SharedProps } from '@/types/shared';

const mediaLabels: Record<Media, string> = { anime: 'Anime', manga: 'Manga' };

const DEFAULT_ZONE = '';

export function SettingsDialog({ account, onClose }: { account: ConnectionRow | null; onClose: () => void }) {
    return (
        <Dialog open={account !== null} onOpenChange={(open) => !open && onClose()}>
            <DialogContent className="max-h-[90vh] overflow-y-auto sm:max-w-lg">
                {account && <SettingsForm key={account.id} account={account} onClose={onClose} />}
            </DialogContent>
        </Dialog>
    );
}

function SettingsForm({ account, onClose }: { account: ConnectionRow; onClose: () => void }) {
    const { timezone, timezones = [] } = usePage<SharedProps>().props;
    const form = useForm({
        display_name: account.displayName ?? '',
        lists: account.lists,
        schedule: account.schedule,
        schedule_time: account.scheduleTime,
        schedule_timezone: account.scheduleTimezone ?? DEFAULT_ZONE,
        retention_keep_last: account.keepLast === null ? '' : String(account.keepLast),
        retention_max_age_days: account.maxAgeDays === null ? '' : String(account.maxAgeDays),
    });
    const { data, setData, errors, processing } = form;

    const zones = useMemo(
        () => [
            { value: DEFAULT_ZONE, label: `Default timezone (${timezone})`, offset: 0 },
            ...timezoneOptions(timezones),
        ],
        [timezone, timezones],
    );
    const manual = data.schedule === 'manual';
    const multipleLists = account.availableLists.length > 1;

    function toggle(media: Media, checked: boolean) {
        setData('lists', checked ? [...data.lists, media] : data.lists.filter((current) => current !== media));
    }

    function submit(event: React.FormEvent) {
        event.preventDefault();

        form.transform((current) => ({
            ...current,
            schedule_timezone: current.schedule_timezone === DEFAULT_ZONE ? null : current.schedule_timezone,
        }));
        form.patch(`/connections/${account.id}`, { preserveScroll: true, onSuccess: onClose });
    }

    return (
        <form onSubmit={submit} className="flex flex-col gap-6">
            <DialogHeader>
                <DialogTitle>Options</DialogTitle>
                <DialogDescription>{account.username}</DialogDescription>
            </DialogHeader>

            <FieldGroup>
                <Field data-invalid={!!errors.display_name}>
                    <FieldLabel htmlFor="display_name">Display name</FieldLabel>
                    <Input
                        id="display_name"
                        value={data.display_name}
                        placeholder={account.username}
                        maxLength={100}
                        aria-invalid={!!errors.display_name}
                        onChange={(event) => setData('display_name', event.target.value)}
                    />
                    <FieldDescription>Optional. Shown instead of the username.</FieldDescription>
                    <FieldError>{errors.display_name}</FieldError>
                </Field>

                {multipleLists && (
                    <FieldSet data-invalid={!!errors.lists}>
                        <FieldLegend variant="label">Lists to back up</FieldLegend>
                        <FieldDescription>
                            Each list has its own snapshots, kept apart from the others. Keep at least one.
                        </FieldDescription>
                        <FieldGroup className="gap-3">
                            {account.availableLists.map((media) => {
                                const checked = data.lists.includes(media);

                                return (
                                    <Field key={media} orientation="horizontal">
                                        <Checkbox
                                            id={`list-${media}`}
                                            checked={checked}
                                            disabled={checked && data.lists.length === 1}
                                            onCheckedChange={(value) => toggle(media, value)}
                                        />
                                        <FieldLabel htmlFor={`list-${media}`}>{mediaLabels[media]}</FieldLabel>
                                    </Field>
                                );
                            })}
                        </FieldGroup>
                        <FieldError>{errors.lists}</FieldError>
                    </FieldSet>
                )}

                <Field data-invalid={!!errors.schedule}>
                    <FieldLabel>Backup schedule</FieldLabel>
                    <Select
                        items={schedules}
                        value={data.schedule}
                        onValueChange={(value) => value && setData('schedule', value as Schedule)}
                    >
                        <SelectTrigger className="w-full" aria-invalid={!!errors.schedule}>
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                            <SelectGroup>
                                {schedules.map((schedule) => (
                                    <SelectItem key={schedule.value} value={schedule.value}>
                                        {schedule.label}
                                    </SelectItem>
                                ))}
                            </SelectGroup>
                        </SelectContent>
                    </Select>
                    <FieldError>{errors.schedule}</FieldError>
                </Field>

                {!manual && (
                    <>
                        <Field data-invalid={!!errors.schedule_time}>
                            <FieldLabel htmlFor="schedule_time">Backup time</FieldLabel>
                            <Input
                                id="schedule_time"
                                type="time"
                                value={data.schedule_time}
                                aria-invalid={!!errors.schedule_time}
                                onChange={(event) => setData('schedule_time', event.target.value)}
                            />
                            <FieldDescription>Backups run at this time of day.</FieldDescription>
                            <FieldError>{errors.schedule_time}</FieldError>
                        </Field>

                        <Field data-invalid={!!errors.schedule_timezone}>
                            <FieldLabel>Timezone</FieldLabel>
                            <TimezoneCombobox
                                options={zones}
                                value={data.schedule_timezone}
                                invalid={!!errors.schedule_timezone}
                                onChange={(value) => setData('schedule_timezone', value)}
                            />
                            <FieldError>{errors.schedule_timezone}</FieldError>
                        </Field>
                    </>
                )}

                <FieldSet>
                    <FieldLegend variant="label">Retention</FieldLegend>
                    <FieldGroup>
                        <Field data-invalid={!!errors.retention_keep_last}>
                            <FieldLabel htmlFor="retention_keep_last">Keep only the latest snapshots</FieldLabel>
                            <Input
                                id="retention_keep_last"
                                type="number"
                                min={1}
                                max={100000}
                                value={data.retention_keep_last}
                                placeholder="All of them"
                                aria-invalid={!!errors.retention_keep_last}
                                onChange={(event) => setData('retention_keep_last', event.target.value)}
                            />
                            <FieldDescription>Leave empty to keep every snapshot.</FieldDescription>
                            <FieldError>{errors.retention_keep_last}</FieldError>
                        </Field>

                        <Field data-invalid={!!errors.retention_max_age_days}>
                            <FieldLabel htmlFor="retention_max_age_days">
                                Delete snapshots older than, in days
                            </FieldLabel>
                            <Input
                                id="retention_max_age_days"
                                type="number"
                                min={1}
                                max={36500}
                                value={data.retention_max_age_days}
                                placeholder="Never"
                                aria-invalid={!!errors.retention_max_age_days}
                                onChange={(event) => setData('retention_max_age_days', event.target.value)}
                            />
                            <FieldDescription>
                                Leave empty to never delete by age. With both set, a snapshot goes once it falls outside
                                either. The current and previous versions are always kept.
                            </FieldDescription>
                            <FieldError>{errors.retention_max_age_days}</FieldError>
                        </Field>
                    </FieldGroup>
                </FieldSet>
            </FieldGroup>

            <DialogFooter>
                <Button type="button" variant="outline" onClick={onClose}>
                    Cancel
                </Button>
                <SaveButton processing={processing} saved={form.recentlySuccessful} />
            </DialogFooter>
        </form>
    );
}
