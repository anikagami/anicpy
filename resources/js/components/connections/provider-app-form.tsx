import { Link, router, useForm } from '@inertiajs/react';
import { ExternalLinkIcon, InfoIcon } from 'lucide-react';
import type { ReactNode } from 'react';
import { useState } from 'react';

import { CopyField } from '@/components/connections/copy-field';
import { PasswordInput } from '@/components/password-input';
import { AccountName } from '@/components/provider';
import { Alert, AlertDescription } from '@/components/ui/alert';
import {
    AlertDialog,
    AlertDialogCancel,
    AlertDialogContent,
    AlertDialogDescription,
    AlertDialogFooter,
    AlertDialogHeader,
    AlertDialogTitle,
} from '@/components/ui/alert-dialog';
import { SaveButton } from '@/components/save-button';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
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
import { RadioGroup, RadioGroupItem } from '@/components/ui/radio-group';
import { Spinner } from '@/components/ui/spinner';
import type { ProviderAppProps } from '@/types/connections';

export interface ProviderAppConfig {
    provider: 'myanimelist' | 'anilist';
    name: string;
    /** What the saved thing is called: MyAnimeList has an app, AniList a client. */
    noun: 'app' | 'client';
    developerUrl: string;
    hasAppType: boolean;
}

type AppType = 'web' | 'other';

export function ProviderAppForm({ config, app }: { config: ProviderAppConfig; app: ProviderAppProps }) {
    const form = useForm<{ app_type: AppType; client_id: string; client_secret: string; callback_url: string }>({
        app_type: app.appType,
        client_id: app.clientId ?? '',
        client_secret: '',
        callback_url: app.callbackUrl,
    });
    const { data, setData, errors, processing } = form;

    const [confirming, setConfirming] = useState(false);
    const [resetting, setResetting] = useState(false);
    const [resetProcessing, setResetProcessing] = useState(false);

    const needsSecret = !config.hasAppType || data.app_type === 'web';
    const replacesClientId = app.clientId !== null && data.client_id.trim() !== app.clientId;
    const url = `/connections/${config.provider}`;
    const subject = `${config.name} ${config.noun}`;

    function save() {
        setConfirming(false);
        form.transform((current) => ({
            ...current,
            app_type: config.hasAppType ? current.app_type : undefined,
            client_secret: needsSecret ? current.client_secret : '',
        }));
        form.put(url, {
            preserveScroll: true,
            onSuccess: () => form.setData('client_secret', ''),
        });
    }

    function submit(event: React.FormEvent) {
        event.preventDefault();

        if (replacesClientId && app.affected.length > 0) {
            setConfirming(true);
        } else {
            save();
        }
    }

    function reset() {
        router.delete(url, {
            preserveScroll: true,
            onStart: () => setResetProcessing(true),
            onFinish: () => {
                setResetProcessing(false);
                setResetting(false);
                form.setData({
                    app_type: 'other',
                    client_id: '',
                    client_secret: '',
                    callback_url: app.defaultCallbackUrl,
                });
            },
        });
    }

    return (
        <div className="flex max-w-3xl flex-col gap-6">
            <h2 className="text-lg font-semibold">
                Set up your {config.name} {config.noun}
            </h2>

            <Card>
                <CardHeader>
                    <CardTitle className="flex items-center gap-3">
                        <StepNumber n={1} />
                        Create the {config.noun} on {config.name}
                    </CardTitle>
                    <CardDescription>
                        Open{' '}
                        <a
                            href={config.developerUrl}
                            target="_blank"
                            rel="noopener noreferrer"
                            className="inline-flex items-center gap-1 underline underline-offset-3"
                        >
                            {config.developerUrl.replace('https://', '')}
                            <ExternalLinkIcon className="size-3" />
                        </a>{' '}
                        and create {config.noun === 'app' ? 'an app' : 'a client'}. The values below are only an example
                        to help get you started, you can pick whatever name/description you want.
                    </CardDescription>
                </CardHeader>
                <CardContent>
                    {config.provider === 'myanimelist' ? (
                        <FieldGroup>
                            <CopyField label="App Name" value="My backup app" />
                            <CopyField
                                label="App Type"
                                value={data.app_type === 'web' ? 'web' : 'other'}
                                hint="Other needs no client secret and it's simpler to set up. If it won't work for you, then try creating a web app."
                            />
                            <CopyField
                                label="App Description"
                                value="My self hosted animelist backup app for my own use"
                            />
                            <CopyField
                                label="App Redirect URL"
                                value={data.callback_url}
                                hint="If this is wrong, copy the address from the browser bar and replace /connections/myanimelist with /oauth/mal/callback."
                            />
                            <CopyField label="Homepage URL" value={app.homepageUrl} />
                            <p className="text-sm text-muted-foreground">
                                For the other required fields choose "non-commercial and hobbyist". The logo, privacy
                                and terms URLs may stay empty.
                            </p>
                        </FieldGroup>
                    ) : (
                        <FieldGroup>
                            <CopyField label="Name" value="My backup app" />
                            <CopyField
                                label="Redirect URL"
                                value={data.callback_url}
                                hint="AniList only accepts it character for character."
                            />
                        </FieldGroup>
                    )}
                </CardContent>
            </Card>

            {config.provider === 'anilist' && (
                <Alert variant="info">
                    <InfoIcon />
                    <AlertDescription>
                        AniList access tokens last a year and cannot be renewed. When one expires, the account is shown
                        as needing reauthorization, and reconnecting it takes one click.
                    </AlertDescription>
                </Alert>
            )}

            <Card>
                <CardHeader>
                    <CardTitle className="flex items-center gap-3">
                        <StepNumber n={2} />
                        Enter the {config.noun}'s details here
                    </CardTitle>
                </CardHeader>
                <CardContent>
                    <form onSubmit={submit} className="flex flex-col gap-6">
                        <FieldGroup>
                            {config.hasAppType && (
                                <FieldSet data-invalid={!!errors.app_type}>
                                    <FieldLegend variant="label">App type</FieldLegend>
                                    <RadioGroup
                                        value={data.app_type}
                                        onValueChange={(value) => setData('app_type', value as AppType)}
                                    >
                                        <Field orientation="horizontal">
                                            <RadioGroupItem id="app-type-other" value="other" />
                                            <FieldLabel
                                                htmlFor="app-type-other"
                                                className="flex-col items-start gap-0.5"
                                            >
                                                Other
                                                <FieldDescription>
                                                    A public app with a client ID only, and no client secret.
                                                </FieldDescription>
                                            </FieldLabel>
                                        </Field>
                                        <Field orientation="horizontal">
                                            <RadioGroupItem id="app-type-web" value="web" />
                                            <FieldLabel htmlFor="app-type-web" className="flex-col items-start gap-0.5">
                                                Web
                                                <FieldDescription>
                                                    A confidential app with a client ID and a client secret.
                                                </FieldDescription>
                                            </FieldLabel>
                                        </Field>
                                    </RadioGroup>
                                    <FieldError>{errors.app_type}</FieldError>
                                </FieldSet>
                            )}

                            <Field data-invalid={!!errors.callback_url}>
                                <FieldLabel htmlFor="callback_url">Redirect URL</FieldLabel>
                                <Input
                                    id="callback_url"
                                    type="url"
                                    value={data.callback_url}
                                    aria-invalid={!!errors.callback_url}
                                    onChange={(event) => setData('callback_url', event.target.value)}
                                />
                                <FieldError>{errors.callback_url}</FieldError>
                            </Field>

                            <Field data-invalid={!!errors.client_id}>
                                <FieldLabel htmlFor="client_id">Client ID</FieldLabel>
                                <PasswordInput
                                    id="client_id"
                                    value={data.client_id}
                                    autoComplete="off"
                                    aria-invalid={!!errors.client_id}
                                    onChange={(event) => setData('client_id', event.target.value)}
                                />
                                <FieldError>{errors.client_id}</FieldError>
                            </Field>

                            {needsSecret && (
                                <Field data-invalid={!!errors.client_secret}>
                                    <FieldLabel htmlFor="client_secret">Client secret</FieldLabel>
                                    <PasswordInput
                                        id="client_secret"
                                        value={data.client_secret}
                                        autoComplete="off"
                                        placeholder={app.hasSecret ? 'Secret saved' : ''}
                                        aria-invalid={!!errors.client_secret}
                                        onChange={(event) => setData('client_secret', event.target.value)}
                                    />
                                    {app.hasSecret && (
                                        <FieldDescription>
                                            A secret is saved and never shown again. Leave this blank to keep it.
                                        </FieldDescription>
                                    )}
                                    <FieldError>{errors.client_secret}</FieldError>
                                </Field>
                            )}
                        </FieldGroup>

                        <div className="flex flex-wrap items-center gap-2">
                            <Button
                                type="button"
                                variant="outline"
                                render={<Link href="/connections" />}
                                nativeButton={false}
                            >
                                Cancel
                            </Button>
                            <SaveButton processing={processing} saved={form.recentlySuccessful} />
                            {app.saved && (
                                <>
                                    <Button type="button" variant="destructive" onClick={() => setResetting(true)}>
                                        Reset
                                    </Button>
                                    <Button
                                        type="button"
                                        variant="outline"
                                        className="ml-auto"
                                        render={<Link href="/connections?add=1" />}
                                        nativeButton={false}
                                    >
                                        Add account
                                    </Button>
                                </>
                            )}
                        </div>
                    </form>
                </CardContent>
            </Card>

            <AlertDialog open={confirming} onOpenChange={setConfirming}>
                <AlertDialogContent>
                    <AlertDialogHeader>
                        <AlertDialogTitle>Change the client ID?</AlertDialogTitle>
                        <AlertDialogDescription>
                            Accounts connected with the previous {config.noun} have to be reconnected after its client
                            ID changes.
                        </AlertDialogDescription>
                    </AlertDialogHeader>
                    <AffectedAccounts accounts={app.affected} />
                    <AlertDialogFooter>
                        <AlertDialogCancel>Cancel</AlertDialogCancel>
                        <Button onClick={save}>Save anyway</Button>
                    </AlertDialogFooter>
                </AlertDialogContent>
            </AlertDialog>

            <AlertDialog open={resetting} onOpenChange={setResetting}>
                <AlertDialogContent>
                    <AlertDialogHeader>
                        <AlertDialogTitle>Are you sure you want to reset?</AlertDialogTitle>
                        <AlertDialogDescription>
                            This deletes the {subject} saved in anicpy: its client ID, client secret and redirect URL.
                        </AlertDialogDescription>
                    </AlertDialogHeader>
                    {app.affected.length > 0 && (
                        <>
                            <p className="text-sm text-muted-foreground">
                                The connections to these accounts stop working and each has to be reconnected.
                            </p>
                            <AffectedAccounts accounts={app.affected} />
                        </>
                    )}
                    <p className="text-sm text-muted-foreground">
                        Your lists, snapshots and run history are kept. Nothing is deleted on {config.name}'s side
                        either, so the {config.noun} still exists there.
                    </p>
                    <AlertDialogFooter>
                        <AlertDialogCancel>Cancel</AlertDialogCancel>
                        <Button variant="destructive" disabled={resetProcessing} onClick={reset}>
                            {resetProcessing && <Spinner data-icon="inline-start" />}
                            Reset
                        </Button>
                    </AlertDialogFooter>
                </AlertDialogContent>
            </AlertDialog>
        </div>
    );
}

function StepNumber({ n }: { n: number }) {
    return (
        <span className="flex size-6 shrink-0 items-center justify-center rounded-full bg-primary text-xs font-semibold text-primary-foreground">
            {n}
        </span>
    );
}

function AffectedAccounts({ accounts }: { accounts: ProviderAppProps['affected'] }): ReactNode {
    if (accounts.length === 0) {
        return null;
    }

    return (
        <ul className="flex flex-col gap-2 rounded-lg border p-3">
            {accounts.map((account) => (
                <li key={account.username}>
                    <AccountName account={account} />
                </li>
            ))}
        </ul>
    );
}
