import { Form, Head } from '@inertiajs/react';

import { PasswordInput } from '@/components/password-input';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { Field, FieldDescription, FieldError, FieldGroup, FieldLabel } from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';

export default function Register() {
    return (
        <>
            <Head title="Create the administrator account" />
            <Card>
                <CardHeader>
                    <CardTitle>Create the administrator account</CardTitle>
                    <CardDescription>
                        This installation has no account yet. The one you create here is its only administrator, and
                        registration closes as soon as it exists.
                    </CardDescription>
                </CardHeader>
                <CardContent>
                    <Form
                        action="/register"
                        method="post"
                        resetOnError={['password', 'password_confirmation']}
                        disableWhileProcessing
                    >
                        {({ errors, processing }) => (
                            <FieldGroup>
                                <Field data-invalid={!!errors.name}>
                                    <FieldLabel htmlFor="name">Name</FieldLabel>
                                    <Input
                                        id="name"
                                        name="name"
                                        placeholder="Your name"
                                        autoComplete="name"
                                        autoFocus
                                        required
                                        aria-invalid={!!errors.name}
                                    />
                                    <FieldError>{errors.name}</FieldError>
                                </Field>

                                <Field data-invalid={!!errors.email}>
                                    <FieldLabel htmlFor="email">Email address</FieldLabel>
                                    <Input
                                        id="email"
                                        name="email"
                                        type="email"
                                        placeholder="email@example.com"
                                        autoComplete="email"
                                        required
                                        aria-invalid={!!errors.email}
                                    />
                                    <FieldError>{errors.email}</FieldError>
                                </Field>

                                <Field data-invalid={!!errors.password}>
                                    <FieldLabel htmlFor="password">Password</FieldLabel>
                                    <PasswordInput
                                        id="password"
                                        name="password"
                                        placeholder="Password"
                                        autoComplete="new-password"
                                        minLength={8}
                                        required
                                        aria-invalid={!!errors.password}
                                    />
                                    <FieldDescription>
                                        At least 8 characters, with upper and lower case letters and a number.
                                    </FieldDescription>
                                    <FieldError>{errors.password}</FieldError>
                                </Field>

                                <Field data-invalid={!!errors.password_confirmation}>
                                    <FieldLabel htmlFor="password_confirmation">Confirm password</FieldLabel>
                                    <PasswordInput
                                        id="password_confirmation"
                                        name="password_confirmation"
                                        placeholder="Confirm password"
                                        autoComplete="new-password"
                                        required
                                        aria-invalid={!!errors.password_confirmation}
                                    />
                                    <FieldError>{errors.password_confirmation}</FieldError>
                                </Field>

                                <Button
                                    type="submit"
                                    className="w-full"
                                    disabled={processing}
                                    data-test="register-button"
                                >
                                    {processing && <Spinner data-icon="inline-start" />}
                                    Create account
                                </Button>
                            </FieldGroup>
                        )}
                    </Form>
                </CardContent>
            </Card>
        </>
    );
}
