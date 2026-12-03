import { Link, router, usePage } from '@inertiajs/react';
import { CircleAlertIcon, CircleCheckIcon, PlusIcon, SparklesIcon } from 'lucide-react';
import { useEffect, useState } from 'react';

import { AccountsTable } from '@/components/connections/accounts-table';
import { AddAccountDialog } from '@/components/connections/add-account-dialog';
import { AwaitingAlert } from '@/components/connections/awaiting-alert';
import { ChooseListsDialog } from '@/components/connections/choose-lists-dialog';
import { DisconnectDialog, RemoveDialog } from '@/components/connections/confirm-dialogs';
import { PairingPanel } from '@/components/connections/pairing-panel';
import { SettingsDialog } from '@/components/connections/settings-dialog';
import { PageHeader } from '@/components/page-header';
import { providerName } from '@/components/provider';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { useLivePolling } from '@/hooks/use-live-polling';
import { useStartPairing } from '@/hooks/use-start-pairing';
import type { Provider } from '@/types/anicpy';
import type { Awaiting, ConnectionRow, Pairing, ProviderNote } from '@/types/connections';

interface Props {
    accounts: ConnectionRow[];
    notes: ProviderNote[];
    setAndForget: boolean;
    awaiting: Awaiting | null;
    addOpen: boolean;
    pairing: Pairing | null;
}

interface Outcome {
    kind: 'success' | 'error';
    message: string;
}

export default function Index({ accounts, notes, setAndForget, awaiting, addOpen, pairing }: Props) {
    const flash = usePage().flash;
    const starter = useStartPairing();

    const [adding, setAdding] = useState(addOpen);
    const [editing, setEditing] = useState<ConnectionRow | null>(null);
    const [disconnecting, setDisconnecting] = useState<ConnectionRow | null>(null);
    const [removing, setRemoving] = useState<ConnectionRow | null>(null);
    const [outcome, setOutcome] = useState<Outcome | null>(null);

    useLivePolling({ busy: accounts.some((account) => account.health === 'backing_up'), only: ['accounts'] });

    // `?add=1` opens the dialog once and then goes back to the plain address.
    useEffect(() => {
        if (addOpen) {
            router.replace({ url: '/connections', preserveState: true, preserveScroll: true });
        }
    }, [addOpen]);

    // Back from the provider's page, this page is restored as it was before the pairing began: close the dialog
    // and ask again, so the callout for the unfinished pairing appears.
    useEffect(() => {
        const restored = (event: PageTransitionEvent) => {
            if (event.persisted) {
                setAdding(false);
                router.reload({ only: ['awaiting', 'accounts', 'notes', 'setAndForget'] });
            }
        };

        window.addEventListener('pageshow', restored);

        return () => window.removeEventListener('pageshow', restored);
    }, []);

    // A pairing that ended: show how, and drop it from the address so the panel doesn't come back.
    const ended = pairing && pairing.state !== 'pending' ? pairing : null;

    useEffect(() => {
        if (!ended) {
            return;
        }

        setOutcome({ kind: ended.state === 'completed' ? 'success' : 'error', message: ended.message ?? '' });
        router.get(
            '/connections',
            {},
            { replace: true, preserveState: true, only: ['accounts', 'notes', 'setAndForget', 'pairing'] },
        );
    }, [ended]);

    function startFromDialog(provider: Provider) {
        starter.start(provider);
    }

    useEffect(() => {
        if (pairing?.state === 'pending') {
            setAdding(false);
        }
    }, [pairing?.state]);

    const choosing = accounts.find((account) => account.needsListChoice) ?? null;
    const notice = flash.pairingNotice;
    const failure = flash.pairingError;

    return (
        <>
            <PageHeader
                title="Connections"
                description="Anime provider accounts that are backed up."
                actions={
                    <div className="flex flex-wrap items-center gap-3">
                        {setAndForget && (
                            <Button
                                variant="outline"
                                render={<Link href="/settings/backups#reporting" />}
                                nativeButton={false}
                            >
                                <SparklesIcon data-icon="inline-start" className="text-primary" />
                                Turn on Set &amp; Forget
                            </Button>
                        )}
                        <Button onClick={() => setAdding(true)}>
                            <PlusIcon data-icon="inline-start" />
                            Add account
                        </Button>
                    </div>
                }
            />

            <div className="flex flex-col gap-6">
                {typeof failure === 'string' && (
                    <Alert variant="destructive" data-test="pairing-error">
                        <CircleAlertIcon />
                        <AlertDescription>{failure}</AlertDescription>
                    </Alert>
                )}
                {typeof notice === 'string' && (
                    <Alert variant="success" data-test="pairing-notice">
                        <CircleCheckIcon />
                        <AlertDescription>{notice}</AlertDescription>
                    </Alert>
                )}
                {outcome && (
                    <Alert variant={outcome.kind === 'success' ? 'success' : 'destructive'}>
                        {outcome.kind === 'success' ? <CircleCheckIcon /> : <CircleAlertIcon />}
                        <AlertDescription>{outcome.message}</AlertDescription>
                    </Alert>
                )}

                {awaiting && <AwaitingAlert awaiting={awaiting} />}

                <AccountsTable
                    accounts={accounts}
                    onEdit={setEditing}
                    onReconnect={(account) => starter.start(account.provider, account.id)}
                    onDisconnect={setDisconnecting}
                    onRemove={setRemoving}
                    onAdd={() => setAdding(true)}
                />

                {notes.map((note) => (
                    <Alert key={note.provider}>
                        <AlertTitle>About {note.name} backups</AlertTitle>
                        <AlertDescription>{note.note}</AlertDescription>
                    </Alert>
                ))}
            </div>

            <AddAccountDialog
                open={adding && pairing?.state !== 'pending'}
                onClose={() => setAdding(false)}
                pending={starter.pending}
                onStart={startFromDialog}
            />
            {pairing && <PairingPanel pairing={pairing} />}

            <ChooseListsDialog account={adding || pairing?.state === 'pending' ? null : choosing} />
            <SettingsDialog account={editing} onClose={() => setEditing(null)} />
            <DisconnectDialog account={disconnecting} onClose={() => setDisconnecting(null)} />
            <RemoveDialog account={removing} onClose={() => setRemoving(null)} />

            {starter.pending && !adding && (
                <div
                    role="status"
                    className="fixed inset-0 z-50 flex flex-col items-center justify-center gap-3 bg-background/80"
                >
                    <Spinner className="size-6" />
                    <p className="text-sm font-medium">
                        {starter.pending === 'anica'
                            ? `Contacting ${providerName(starter.pending)}…`
                            : `Taking you to ${providerName(starter.pending)}…`}
                    </p>
                </div>
            )}
        </>
    );
}
