import { Form } from '@inertiajs/react';

import { PasswordInput } from '@/components/password-input';
import { SettingsLayout } from '@/components/settings-layout';
import { SaveButton } from '@/components/save-button';
import { Field, FieldDescription, FieldError, FieldGroup, FieldLabel } from '@/components/ui/field';

export default function Security() {
    return (
        <SettingsLayout
            title="Update password"
            description="Ensure your account is using a long, random password to stay secure"
        >
            <Form
                action="/settings/password"
                method="put"
                options={{ preserveScroll: true }}
                resetOnError
                resetOnSuccess
                disableWhileProcessing
            >
                {({ errors, processing, recentlySuccessful }) => (
                    <FieldGroup>
                        <Field data-invalid={!!errors.current_password}>
                            <FieldLabel htmlFor="current_password">Current password</FieldLabel>
                            <PasswordInput
                                id="current_password"
                                name="current_password"
                                autoComplete="current-password"
                                required
                                aria-invalid={!!errors.current_password}
                            />
                            <FieldError>{errors.current_password}</FieldError>
                        </Field>

                        <Field data-invalid={!!errors.password}>
                            <FieldLabel htmlFor="password">New password</FieldLabel>
                            <PasswordInput
                                id="password"
                                name="password"
                                autoComplete="new-password"
                                minLength={8}
                                required
                                aria-invalid={!!errors.password}
                            />
                            <FieldDescription>
                                At least 8 characters, with upper and lower case letters and a number. Changing it signs
                                every other device out.
                            </FieldDescription>
                            <FieldError>{errors.password}</FieldError>
                        </Field>

                        <Field data-invalid={!!errors.password_confirmation}>
                            <FieldLabel htmlFor="password_confirmation">Confirm password</FieldLabel>
                            <PasswordInput
                                id="password_confirmation"
                                name="password_confirmation"
                                autoComplete="new-password"
                                required
                                aria-invalid={!!errors.password_confirmation}
                            />
                            <FieldError>{errors.password_confirmation}</FieldError>
                        </Field>

                        <div>
                            <SaveButton
                                processing={processing}
                                saved={recentlySuccessful}
                                data-test="update-password-button"
                            />
                        </div>
                    </FieldGroup>
                )}
            </Form>
        </SettingsLayout>
    );
}
