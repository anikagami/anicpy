import { useForm, usePage } from '@inertiajs/react';
import { useState } from 'react';

import { SettingsLayout } from '@/components/settings-layout';
import { DeleteAccountDialog } from '@/components/settings/delete-account-dialog';
import { SaveButton } from '@/components/save-button';
import { Button } from '@/components/ui/button';
import { Field, FieldDescription, FieldError, FieldGroup, FieldLabel, FieldSeparator } from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import type { Erasure } from '@/types/settings';
import type { SharedProps } from '@/types/shared';

export default function Profile({ erasure }: { erasure: Erasure }) {
    const { auth } = usePage<SharedProps>().props;
    const form = useForm({ name: auth.user?.name ?? '', email: auth.user?.email ?? '' });
    const { data, setData, errors, processing } = form;
    const [deleting, setDeleting] = useState(false);

    function submit(event: React.FormEvent) {
        event.preventDefault();
        form.patch('/settings/profile', { preserveScroll: true });
    }

    return (
        <SettingsLayout title="Profile" description="Update your name and email address">
            <FieldGroup>
                <form onSubmit={submit}>
                    <FieldGroup>
                        <Field data-invalid={!!errors.name}>
                            <FieldLabel htmlFor="name">Name</FieldLabel>
                            <Input
                                id="name"
                                value={data.name}
                                autoComplete="name"
                                autoFocus
                                required
                                aria-invalid={!!errors.name}
                                onChange={(event) => setData('name', event.target.value)}
                            />
                            <FieldError>{errors.name}</FieldError>
                        </Field>

                        <Field data-invalid={!!errors.email}>
                            <FieldLabel htmlFor="email">Email address</FieldLabel>
                            <Input
                                id="email"
                                type="email"
                                value={data.email}
                                autoComplete="email"
                                required
                                aria-invalid={!!errors.email}
                                onChange={(event) => setData('email', event.target.value)}
                            />
                            <FieldError>{errors.email}</FieldError>
                        </Field>

                        <div>
                            <SaveButton
                                processing={processing}
                                saved={form.recentlySuccessful}
                                data-test="update-profile-button"
                            />
                        </div>
                    </FieldGroup>
                </form>

                <FieldSeparator />

                <Field>
                    <FieldLabel>Delete account</FieldLabel>
                    <FieldDescription>
                        Permanently delete your login, every connected account and all of their snapshots and files.
                    </FieldDescription>
                    <div>
                        <Button variant="destructive" onClick={() => setDeleting(true)}>
                            Delete account
                        </Button>
                    </div>
                </Field>
            </FieldGroup>

            <DeleteAccountDialog open={deleting} onClose={() => setDeleting(false)} erasure={erasure} />
        </SettingsLayout>
    );
}
