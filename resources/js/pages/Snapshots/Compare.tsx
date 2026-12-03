import { Deferred, Link, router } from '@inertiajs/react';
import { useState } from 'react';

import { PageHeader } from '@/components/page-header';
import { ChangeList } from '@/components/snapshots/change-list';
import { SnapshotScope } from '@/components/snapshots/scope';
import { Time } from '@/components/time';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Empty, EmptyContent, EmptyDescription, EmptyHeader } from '@/components/ui/empty';
import { Field, FieldGroup, FieldLabel } from '@/components/ui/field';
import { Select, SelectContent, SelectGroup, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { Skeleton } from '@/components/ui/skeleton';
import { absoluteTime, pluralize } from '@/lib/format';
import type { CompareProps, CompareState } from '@/types/snapshots';

const messages: Partial<Record<CompareState, string>> = {
    none: 'No accounts are connected yet, so there is nothing to compare.',
    no_backup: 'This account has not been backed up yet.',
    single_version:
        'This account has only one version so far, so there is nothing to compare yet. A second version appears the first time its list changes.',
    incomplete: 'Choose both snapshots to compare, or go back to the latest two versions.',
    unknown: 'One of the chosen snapshots is not kept for this account. Choose again from the lists.',
    same: 'Choose two different snapshots to compare.',
};

export default function Compare(props: CompareProps) {
    const { state, candidates, connection, lists, media, snapshots = [], header } = props;
    const [from, setFrom] = useState(props.from ?? '');
    const [to, setTo] = useState(props.to ?? '');

    const pageHeader = (
        <PageHeader title="Compare versions" description="What changed between two versions of a list." />
    );

    if (state === 'none' || !connection) {
        return (
            <>
                {pageHeader}
                <Empty className="border">
                    <EmptyHeader>
                        <EmptyDescription>{messages.none}</EmptyDescription>
                    </EmptyHeader>
                    <EmptyContent>
                        <Button render={<Link href="/connections" />} nativeButton={false}>
                            Add a connection
                        </Button>
                    </EmptyContent>
                </Empty>
            </>
        );
    }

    const scope = { connection: connection.id, ...(media && { list: media }) };
    const options = snapshots.map((snapshot) => ({
        value: String(snapshot.number),
        label: `Version ${snapshot.number} · ${absoluteTime(snapshot.createdAt, 'UTC')} · ${pluralize(snapshot.entries, 'entry', 'entries')}`,
    }));

    // Both versions are needed; choosing one waits for the other.
    function choose(next: { from: string; to: string }) {
        setFrom(next.from);
        setTo(next.to);

        if (next.from && next.to) {
            router.get('/snapshots/compare', { ...scope, ...next });
        }
    }

    const picker = (label: string, value: string, change: (value: string) => void) => (
        <Field className="w-full sm:w-80">
            <FieldLabel>{label}</FieldLabel>
            <Select items={options} value={value || null} onValueChange={(next) => next && change(next)}>
                <SelectTrigger className="w-full" aria-label={label}>
                    <SelectValue placeholder="Choose a snapshot" />
                </SelectTrigger>
                <SelectContent>
                    <SelectGroup>
                        {options.map((option) => (
                            <SelectItem key={option.value} value={option.value}>
                                {option.label}
                            </SelectItem>
                        ))}
                    </SelectGroup>
                </SelectContent>
            </Select>
        </Field>
    );

    return (
        <>
            {pageHeader}

            <div className="flex flex-col gap-5">
                <div className="flex flex-wrap items-start gap-3">
                    <SnapshotScope path="/snapshots/compare" {...{ candidates, connection, lists, media }} />
                </div>

                {snapshots.length > 0 && (
                    <FieldGroup className="flex-row flex-wrap items-end gap-3">
                        {picker('From', from, (value) => choose({ from: value, to }))}
                        {picker('To', to, (value) => choose({ from, to: value }))}
                        <Button
                            variant="outline"
                            render={<Link href={`/snapshots/compare?${new URLSearchParams(scope)}`} />}
                            nativeButton={false}
                        >
                            Latest two versions
                        </Button>
                    </FieldGroup>
                )}

                {state !== 'ready' && (
                    <Empty className="border">
                        <EmptyHeader>
                            <EmptyDescription>{messages[state]}</EmptyDescription>
                        </EmptyHeader>
                    </Empty>
                )}

                {state === 'ready' && header && (
                    <>
                        <div className="flex flex-col gap-1 text-sm">
                            <h2 className="text-base font-medium">
                                Version {header.from.number} to version {header.to.number}
                            </h2>
                            <p className="text-muted-foreground">
                                Version {header.from.number} created{' '}
                                <Time value={header.from.createdAt} absolute tooltip={false} />, and version{' '}
                                {header.to.number} created <Time value={header.to.createdAt} absolute tooltip={false} />
                                .{' '}
                                {header.fromFiles
                                    ? 'Read from the snapshot files.'
                                    : 'Read from the working versions in the database.'}
                            </p>
                            <p className="text-muted-foreground">
                                Added means only in version {header.to.number}. Removed means only in version{' '}
                                {header.from.number}.
                            </p>
                        </div>

                        {header.backwards && (
                            <Alert variant="warning">
                                <AlertDescription>
                                    This compares backwards: version {header.from.number} is newer than version{' '}
                                    {header.to.number}.
                                </AlertDescription>
                            </Alert>
                        )}

                        <Deferred
                            data="comparison"
                            fallback={
                                <div className="flex flex-col gap-3" aria-busy="true">
                                    <Skeleton className="h-6 w-48" />
                                    <Skeleton className="h-32 w-full" />
                                    <Skeleton className="h-32 w-full" />
                                </div>
                            }
                        >
                            {props.comparison && <ChangeList comparison={props.comparison} />}
                        </Deferred>
                    </>
                )}
            </div>
        </>
    );
}
