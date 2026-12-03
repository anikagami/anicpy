import { Head, Link } from '@inertiajs/react';

import { Button } from '@/components/ui/button';

interface Props {
    error: {
        status: number;
        message: string;
    };
}

export default function Error({ error }: Props) {
    return (
        <>
            <Head title={error.message} />
            <div className="flex min-h-screen flex-col items-center justify-center gap-6 px-6">
                <main className="flex items-center gap-4 text-muted-foreground">
                    <span className="border-r border-border pr-4 text-lg font-medium text-foreground">
                        {error.status}
                    </span>
                    <p className="text-sm">{error.message}</p>
                </main>
                <Button variant="outline" render={<Link href="/dashboard" />} nativeButton={false}>
                    Back to the dashboard
                </Button>
            </div>
        </>
    );
}
