import { useForm, usePage } from '@inertiajs/react';
import { TriangleAlertIcon } from 'lucide-react';
import { useEffect, useMemo, useState } from 'react';

import { SettingsLayout } from '@/components/settings-layout';
import { DeleteAllDataDialog } from '@/components/settings/delete-all-data-dialog';
import { TimezoneCombobox } from '@/components/timezone-combobox';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { SaveButton } from '@/components/save-button';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import {
    Field,
    FieldContent,
    FieldDescription,
    FieldError,
    FieldGroup,
    FieldLabel,
    FieldLegend,
    FieldSeparator,
    FieldSet,
} from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import { Select, SelectContent, SelectGroup, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { Switch } from '@/components/ui/switch';
import { AccountName } from '@/components/provider';
import { cn } from '@/lib/utils';
import { schedules } from '@/lib/schedules';
import { timezoneOptions } from '@/lib/timezones';
import type { Schedule } from '@/types/connections';
import type { BackupSettingsProps } from '@/types/settings';
import type { SharedProps } from '@/types/shared';

export default function Backups({ settings, accountsToReconnect, erasure }: BackupSettingsProps) {
    const { timezones = [] } = usePage<SharedProps>().props;
    const form = useForm({
        timezone: settings.timezone,
        schedule: settings.schedule as Schedule,
        keep_last: settings.keepLast === null ? '' : String(settings.keepLast),
        max_age_days: settings.maxAgeDays === null ? '' : String(settings.maxAgeDays),
        report_status: settings.reportStatus,
        history_months: settings.historyMonths,
    });
    const { data, setData, errors, processing } = form;
    const zones = useMemo(() => timezoneOptions(timezones), [timezones]);
    const historyChoices = settings.historyMonthChoices.map((months) => ({
        value: String(months),
        label: months === 12 ? '12 months (1 year)' : `${months} months`,
    }));
    const [erasing, setErasing] = useState(false);
    const [highlighted, setHighlighted] = useState(false);

    // Arriving from the Connections button (`#reporting`): bring the setting into view and run a shimmer round its border.
    useEffect(() => {
        if (window.location.hash !== '#reporting') {
            return;
        }

        document.getElementById('reporting')?.scrollIntoView({ behavior: 'smooth', block: 'center' });
        setHighlighted(true);
    }, []);

    function submit(event: React.FormEvent) {
        event.preventDefault();
        form.patch('/settings/backups', { preserveScroll: true });
    }

    return (
        <SettingsLayout title="Backups" description="How backups are timed and how long snapshots are kept">
            <form onSubmit={submit} data-test="backup-settings">
                <FieldGroup>
                    <Field data-invalid={!!errors.timezone}>
                        <FieldLabel>Default timezone</FieldLabel>
                        <TimezoneCombobox
                            options={zones}
                            value={data.timezone}
                            invalid={!!errors.timezone}
                            onChange={(value) => setData('timezone', value)}
                        />
                        <FieldDescription>
                            Times are shown in this timezone on every screen. Each account backs up in it too, unless
                            you choose another timezone for that account in its Options.
                        </FieldDescription>
                        <FieldError>{errors.timezone}</FieldError>
                    </Field>

                    <FieldSet>
                        <FieldLegend>Defaults for new accounts</FieldLegend>
                        <FieldDescription>
                            An account takes these when it is connected. Each account can change its own afterwards, and
                            accounts that are already connected keep theirs. Every new account is given its own random
                            backup time, to spread the load on the provider.
                        </FieldDescription>
                        <FieldGroup>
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

                            <Field data-invalid={!!errors.keep_last}>
                                <FieldLabel htmlFor="keep_last">Keep only the latest snapshots</FieldLabel>
                                <Input
                                    id="keep_last"
                                    type="number"
                                    min={1}
                                    max={100000}
                                    value={data.keep_last}
                                    placeholder="All of them"
                                    aria-invalid={!!errors.keep_last}
                                    onChange={(event) => setData('keep_last', event.target.value)}
                                />
                                <FieldDescription>Leave empty to keep every snapshot indefinitely.</FieldDescription>
                                <FieldError>{errors.keep_last}</FieldError>
                            </Field>

                            <Field data-invalid={!!errors.max_age_days}>
                                <FieldLabel htmlFor="max_age_days">Delete snapshots older than, in days</FieldLabel>
                                <Input
                                    id="max_age_days"
                                    type="number"
                                    min={1}
                                    max={36500}
                                    value={data.max_age_days}
                                    placeholder="Never"
                                    aria-invalid={!!errors.max_age_days}
                                    onChange={(event) => setData('max_age_days', event.target.value)}
                                />
                                <FieldDescription>
                                    Leave empty to never delete by age. With both set, a snapshot goes once it falls
                                    outside either. The current and previous versions are always kept.
                                </FieldDescription>
                                <FieldError>{errors.max_age_days}</FieldError>
                            </Field>
                        </FieldGroup>
                    </FieldSet>

                    <FieldSet>
                        <FieldLegend>Synchronization history</FieldLegend>
                        <FieldDescription>
                            Once a week, the entries of the synchronization history older than this are removed. The
                            latest entry of each list always stays. Snapshots are not affected.
                        </FieldDescription>
                        <Field data-invalid={!!errors.history_months}>
                            <FieldLabel>Keep the history for</FieldLabel>
                            <Select
                                items={historyChoices}
                                value={String(data.history_months)}
                                onValueChange={(value) => value && setData('history_months', Number(value))}
                            >
                                <SelectTrigger className="w-full" aria-invalid={!!errors.history_months}>
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectGroup>
                                        {historyChoices.map((choice) => (
                                            <SelectItem key={choice.value} value={choice.value}>
                                                {choice.label}
                                            </SelectItem>
                                        ))}
                                    </SelectGroup>
                                </SelectContent>
                            </Select>
                            <FieldError>{errors.history_months}</FieldError>
                        </Field>
                    </FieldSet>

                    <div className={cn(highlighted && 'shimmer-ring')}>
                        <Card id="reporting" className="relative">
                            <CardHeader>
                                <CardTitle className="flex items-center gap-2">
                                    <img src="/anica.png" alt="" className="size-5" />
                                    Set &amp; Forget
                                </CardTitle>
                                <CardDescription>
                                    Set the container once, see your backup status directly on anica.jp
                                </CardDescription>
                            </CardHeader>
                            <CardContent className="flex flex-col gap-4">
                                <Field orientation="horizontal">
                                    <FieldContent>
                                        <FieldLabel htmlFor="report_status">Report backup status to Anica</FieldLabel>
                                        <FieldDescription>
                                            Only your backup status is reported. No data, personal information or
                                            container diagnostics are sent to Anica. It starts with the next backup.
                                        </FieldDescription>
                                    </FieldContent>
                                    <Switch
                                        id="report_status"
                                        checked={data.report_status}
                                        onCheckedChange={(checked) => setData('report_status', checked)}
                                    />
                                </Field>
                                <p className="text-sm text-muted-foreground">
                                    Both, this and anicpy status in your account settings on anica.jp have to be turned
                                    on. Works only for accounts connected through Anica, not for other providers.
                                </p>

                                {accountsToReconnect.length > 0 && (
                                    <Alert variant="warning">
                                        <TriangleAlertIcon />
                                        <AlertTitle>Reconnect these Anica accounts</AlertTitle>
                                        <AlertDescription>
                                            <span className="flex flex-col gap-2">
                                                <span>
                                                    They must be connected again once before they can report, because
                                                    they were connected before reporting existed.
                                                </span>
                                                {accountsToReconnect.map((account) => (
                                                    <AccountName key={account.username} account={account} />
                                                ))}
                                            </span>
                                        </AlertDescription>
                                    </Alert>
                                )}
                            </CardContent>
                        </Card>
                    </div>

                    <div>
                        <SaveButton processing={processing} saved={form.recentlySuccessful} />
                    </div>
                </FieldGroup>
            </form>

            {erasure && (
                <>
                    <FieldSeparator className="my-8" />
                    <Field>
                        <FieldLabel>Danger zone</FieldLabel>
                        <FieldDescription>
                            Start over: delete every connected account, all of its snapshots and files and the apps
                            saved for the providers, and put every setting back to its default.
                        </FieldDescription>
                        <div>
                            <Button variant="destructive" onClick={() => setErasing(true)}>
                                Delete all data
                            </Button>
                        </div>
                    </Field>
                    <DeleteAllDataDialog open={erasing} onClose={() => setErasing(false)} erasure={erasure} />
                </>
            )}
        </SettingsLayout>
    );
}
