import { Form, router } from '@inertiajs/react';

import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Field, FieldError, FieldGroup, FieldLabel } from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';
import type { Awaiting } from '@/types/connections';

/**
 * Shown while an authorization was started and not finished. When the page the provider sent the browser to
 * would not load, its address still holds everything needed to finish the pairing.
 */
export function AwaitingAlert({ awaiting }: { awaiting: Awaiting }) {
    return (
        <Alert variant="info">
            <AlertTitle>
                {awaiting.reconnecting
                    ? `You started reconnecting ${awaiting.reconnecting} in ${awaiting.providerName} but have not come back.`
                    : `You started connecting your ${awaiting.providerName} account but have not come back.`}
            </AlertTitle>
            <AlertDescription className="flex flex-col gap-3">
                <p>
                    If the page you landed on after approving did not load, copy its address from the browser and paste
                    it here.
                </p>
                <Form action="/connections/pending-pairing" method="post" resetOnSuccess>
                    {({ errors, processing }) => (
                        <FieldGroup>
                            <Field data-invalid={!!errors.address}>
                                <FieldLabel htmlFor="address">Address of the page you landed on</FieldLabel>
                                <Input
                                    id="address"
                                    name="address"
                                    placeholder="https://…?code=…&state=…"
                                    aria-invalid={!!errors.address}
                                />
                                <FieldError>{errors.address}</FieldError>
                            </Field>
                            <div className="flex flex-wrap gap-2">
                                <Button type="submit" disabled={processing}>
                                    {processing && <Spinner data-icon="inline-start" />}
                                    Finish connecting
                                </Button>
                                <Button
                                    type="button"
                                    variant="outline"
                                    onClick={() => router.delete('/connections/pending-pairing')}
                                >
                                    Cancel
                                </Button>
                            </div>
                        </FieldGroup>
                    )}
                </Form>
            </AlertDescription>
        </Alert>
    );
}
