import { ThumbsUpIcon } from 'lucide-react';
import type { ComponentProps } from 'react';

import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { cn } from '@/lib/utils';

interface Props extends Omit<ComponentProps<typeof Button>, 'children'> {
    processing: boolean;
    /** True for a moment after the save succeeded. */
    saved: boolean;
}

/** "Save" that morphs into a spinner while saving and a thumbs up once saved, without the button changing size. */
export function SaveButton({ processing, saved, className, ...props }: Props) {
    const layer = 'col-start-1 row-start-1 transition-all duration-300';

    return (
        <Button
            type="submit"
            disabled={processing}
            className={cn(
                'grid place-items-center disabled:opacity-100',
                saved && 'bg-success text-success-foreground hover:bg-success',
                className,
            )}
            {...props}
        >
            <span className={cn(layer, (processing || saved) && 'scale-75 opacity-0 blur-sm')}>Save</span>
            <Spinner className={cn(layer, !processing && 'scale-50 opacity-0')} />
            <ThumbsUpIcon aria-label="Saved" className={cn(layer, saved ? 'animate-thumb-pop' : 'scale-0 opacity-0')} />
        </Button>
    );
}
