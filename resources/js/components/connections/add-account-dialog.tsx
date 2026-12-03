import { SparklesIcon } from 'lucide-react';

import { ProviderMark, providerName } from '@/components/provider';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Spinner } from '@/components/ui/spinner';
import { cn } from '@/lib/utils';
import type { Provider } from '@/types/anicpy';

const providers: Provider[] = ['anica', 'myanimelist', 'anilist'];

interface Props {
    open: boolean;
    onClose: () => void;
    pending: Provider | null;
    onStart: (provider: Provider) => void;
}

/** Not dismissible by Escape or a click outside: only Close leaves it, so a pairing is never abandoned by accident. */
export function AddAccountDialog({ open, onClose, pending, onStart }: Props) {
    return (
        <Dialog
            open={open}
            onOpenChange={(next, details) => {
                if (!next && details.reason === 'close-press') {
                    onClose();
                }
            }}
            disablePointerDismissal
        >
            <DialogContent className="sm:max-w-xl">
                <DialogHeader>
                    <DialogTitle>Add an account</DialogTitle>
                    <DialogDescription>Choose where the account is.</DialogDescription>
                </DialogHeader>

                <div className="grid grid-cols-1 gap-3 sm:grid-cols-3">
                    {providers.map((provider) => {
                        const featured = provider === 'anica';

                        return (
                            <button
                                key={provider}
                                type="button"
                                disabled={pending !== null}
                                onClick={() => onStart(provider)}
                                className={cn(
                                    'group relative flex flex-col items-center gap-3 rounded-xl border bg-card p-5 text-center shadow-xs transition',
                                    'hover:-translate-y-0.5 hover:border-primary/60 hover:shadow-md disabled:pointer-events-none disabled:opacity-60',
                                    'focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50 focus-visible:outline-none',
                                    featured && 'border-primary/50 bg-primary/5',
                                )}
                            >
                                <span className="relative">
                                    <ProviderMark
                                        provider={provider}
                                        className={cn(
                                            'size-14 object-contain transition-transform group-hover:scale-105',
                                            provider !== 'anica' && 'rounded-xl',
                                        )}
                                    />
                                    {featured && (
                                        <>
                                            <SparklesIcon
                                                aria-hidden
                                                className="absolute -top-2 -right-3 size-5 animate-pulse fill-current text-warning motion-reduce:animate-none"
                                            />
                                            <SparklesIcon
                                                aria-hidden
                                                className="absolute bottom-0 -left-3 size-3.5 animate-pulse fill-current text-warning [animation-delay:500ms] motion-reduce:animate-none"
                                            />
                                        </>
                                    )}
                                </span>
                                <span className="flex flex-col items-center gap-0.5">
                                    <span className={cn('text-sm', featured ? 'font-bold' : 'font-medium')}>
                                        {providerName(provider)}
                                    </span>
                                    {featured && (
                                        <span className="text-xs font-medium text-primary">Easy Connect!</span>
                                    )}
                                </span>
                            </button>
                        );
                    })}
                </div>

                <DialogFooter>
                    <DialogClose render={<Button variant="outline" disabled={pending !== null} />}>Close</DialogClose>
                </DialogFooter>

                {pending && (
                    <div
                        role="status"
                        className="absolute inset-0 flex flex-col items-center justify-center gap-3 rounded-xl bg-popover/90"
                    >
                        <Spinner className="size-6" />
                        <p className="text-sm font-medium">
                            {pending === 'anica'
                                ? `Contacting ${providerName(pending)}…`
                                : `Taking you to ${providerName(pending)}…`}
                        </p>
                    </div>
                )}
            </DialogContent>
        </Dialog>
    );
}
