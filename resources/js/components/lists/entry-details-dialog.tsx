import { ChevronDownIcon } from 'lucide-react';
import type { ReactNode } from 'react';

import { EntryStatus } from '@/components/lists/entry-status';
import { Collapsible, CollapsibleContent, CollapsibleTrigger } from '@/components/ui/collapsible';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { ScrollArea } from '@/components/ui/scroll-area';
import { Skeleton } from '@/components/ui/skeleton';
import type { Media } from '@/types/anicpy';
import type { EntryDetails, Fact } from '@/types/lists';

interface Props {
    open: boolean;
    onClose: () => void;
    media: Media;
    title: string;
    /** `undefined` while it loads, `null` when the entry is not part of the list shown. */
    entry: EntryDetails | null | undefined;
}

export function EntryDetailsDialog({ open, onClose, media, title, entry }: Props) {
    return (
        <Dialog open={open} onOpenChange={(next) => !next && onClose()}>
            <DialogContent className="sm:max-w-lg">
                <DialogHeader>
                    <DialogTitle>{entry?.title ?? title}</DialogTitle>
                    <DialogDescription className="sr-only">
                        Details of this entry in the backed-up list.
                    </DialogDescription>
                </DialogHeader>

                {entry === undefined && (
                    <div className="flex flex-col gap-3">
                        <Skeleton className="h-5 w-1/3" />
                        <Skeleton className="h-5 w-1/2" />
                        <Skeleton className="h-5 w-2/3" />
                    </div>
                )}

                {entry === null && (
                    <p className="text-sm text-muted-foreground">This entry is not part of the list shown any more.</p>
                )}

                {entry && (
                    <ScrollArea className="max-h-[60vh]">
                        <div className="flex flex-col gap-5 pr-3">
                            <dl className="flex flex-col gap-3 text-sm">
                                {entry.status && (
                                    <Row label="Status">
                                        <EntryStatus status={entry.status} media={media} />
                                    </Row>
                                )}
                                {entry.progress.map((fact) => (
                                    <Row key={fact.label} label={fact.label}>
                                        {fact.value}
                                    </Row>
                                ))}
                                {entry.score && <Row label="Score">{entry.score}</Row>}
                                {entry.started && <Row label="Started">{entry.started}</Row>}
                                {entry.completed && <Row label="Completed">{entry.completed}</Row>}
                                {entry.personal.map((fact) => (
                                    <Row key={fact.label} label={fact.label}>
                                        {fact.value}
                                    </Row>
                                ))}
                            </dl>

                            {entry.notes && (
                                <section className="flex flex-col gap-1">
                                    <h3 className="text-sm font-medium">Notes</h3>
                                    <p className="text-sm whitespace-pre-wrap text-muted-foreground">{entry.notes}</p>
                                </section>
                            )}

                            {entry.more.length > 0 && <MoreDetails facts={entry.more} />}
                        </div>
                    </ScrollArea>
                )}
            </DialogContent>
        </Dialog>
    );
}

function Row({ label, children }: { label: string; children: ReactNode }) {
    return (
        <div className="grid grid-cols-3 gap-3">
            <dt className="text-muted-foreground">{label}</dt>
            <dd className="col-span-2 break-words">{children}</dd>
        </div>
    );
}

function MoreDetails({ facts }: { facts: Fact[] }) {
    return (
        <Collapsible>
            <CollapsibleTrigger render={<Button variant="ghost" size="sm" className="-ml-2" />}>
                More details
                <ChevronDownIcon data-icon="inline-end" />
            </CollapsibleTrigger>
            <CollapsibleContent>
                <dl className="mt-2 flex flex-col gap-3 text-sm">
                    {facts.map((fact) => (
                        <Row key={fact.label} label={fact.label}>
                            {fact.value}
                        </Row>
                    ))}
                </dl>
            </CollapsibleContent>
        </Collapsible>
    );
}
