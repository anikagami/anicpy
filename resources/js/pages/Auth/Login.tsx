import { Form, Head, Link, usePage } from '@inertiajs/react';

import { PasswordInput } from '@/components/password-input';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardFooter, CardHeader, CardTitle } from '@/components/ui/card';
import { Checkbox } from '@/components/ui/checkbox';
import { Field, FieldError, FieldGroup, FieldLabel } from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';
import type { SharedProps } from '@/types/shared';

interface Props {
    canRegister: boolean;
}

export default function Login({ canRegister }: Props) {
    const { status } = usePage<SharedProps>().props;

    return (
        <>
            <Head title="Log in" />
            <Card>
                <CardHeader>
                    <CardTitle>Log in</CardTitle>
                </CardHeader>
                <CardContent className="flex flex-col gap-4">
                    {status && (
                        <Alert variant="info">
                            <AlertDescription>{status}</AlertDescription>
                        </Alert>
                    )}

                    <Form action="/login" method="post" resetOnError={['password']}>
                        {({ errors, processing }) => (
                            <FieldGroup>
                                <Field data-invalid={!!errors.email}>
                                    <FieldLabel htmlFor="email">Email address</FieldLabel>
                                    <Input
                                        id="email"
                                        name="email"
                                        type="email"
                                        placeholder="email@example.com"
                                        autoComplete="email"
                                        autoFocus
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
                                        autoComplete="current-password"
                                        required
                                        aria-invalid={!!errors.password}
                                    />
                                    <FieldError>{errors.password}</FieldError>
                                </Field>

                                <Field orientation="horizontal">
                                    <Checkbox id="remember" name="remember" />
                                    <FieldLabel htmlFor="remember" className="font-normal">
                                        Remember me
                                    </FieldLabel>
                                </Field>

                                <Button type="submit" className="w-full" disabled={processing} data-test="login-button">
                                    {processing && <Spinner data-icon="inline-start" />}
                                    Log in
                                </Button>
                            </FieldGroup>
                        )}
                    </Form>
                </CardContent>

                {canRegister && (
                    <CardFooter className="justify-center text-center text-sm text-muted-foreground">
                        <p>
                            No account exists yet.{' '}
                            <Link
                                href="/register"
                                className="font-medium text-primary underline-offset-4 hover:underline"
                            >
                                Create the administrator account
                            </Link>
                        </p>
                    </CardFooter>
                )}
            </Card>
        </>
    );
}
