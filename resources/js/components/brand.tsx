import { Link } from '@inertiajs/react';

export function Brand({ href = '/dashboard' }: { href?: string }) {
    return (
        <Link href={href} className="flex flex-col items-center">
            <img src="/logo.png" alt="" className="-mb-1 size-32" />
            <span className="text-5xl font-extrabold tracking-tighter text-foreground">
                ani<span className="text-primary">cpy</span>
            </span>
        </Link>
    );
}
