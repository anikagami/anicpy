import { router } from '@inertiajs/react';

import {
    Pagination,
    PaginationContent,
    PaginationEllipsis,
    PaginationItem,
    PaginationLink,
    PaginationNext,
    PaginationPrevious,
} from '@/components/ui/pagination';
import type { Paginated } from '@/types/lists';

/** The built-in paginator's links as shadcn's `Pagination`, loading only the props that change with the page. */
export function Pager({ page, only }: { page: Paginated<unknown>; only?: string[] }) {
    const go = (url: string | null) => (event: React.MouseEvent) => {
        event.preventDefault();

        if (url) {
            router.visit(url, { preserveState: true, preserveScroll: false, only });
        }
    };
    const previous = page.links[0];
    const next = page.links[page.links.length - 1];
    const numbers = page.links.slice(1, -1);

    return (
        <div className="flex flex-col items-center justify-between gap-3 sm:flex-row">
            <p className="text-sm text-muted-foreground">
                Showing {page.from?.toLocaleString('en')} to {page.to?.toLocaleString('en')} of{' '}
                {page.total.toLocaleString('en')} results
            </p>
            {page.last_page > 1 && (
                <Pagination className="mx-0 w-auto">
                    <PaginationContent>
                        <PaginationItem>
                            <PaginationPrevious
                                href={previous.url ?? '#'}
                                aria-disabled={!previous.url}
                                onClick={go(previous.url)}
                            />
                        </PaginationItem>
                        {numbers.map((link, index) => (
                            <PaginationItem key={`${link.label}-${index}`}>
                                {link.url ? (
                                    <PaginationLink href={link.url} isActive={link.active} onClick={go(link.url)}>
                                        {link.label}
                                    </PaginationLink>
                                ) : (
                                    <PaginationEllipsis />
                                )}
                            </PaginationItem>
                        ))}
                        <PaginationItem>
                            <PaginationNext href={next.url ?? '#'} aria-disabled={!next.url} onClick={go(next.url)} />
                        </PaginationItem>
                    </PaginationContent>
                </Pagination>
            )}
        </div>
    );
}
