import { router } from '@inertiajs/react';

import { AccountSelect } from '@/components/account-select';
import { Time } from '@/components/time';
import { Badge } from '@/components/ui/badge';
import { ToggleGroup, ToggleGroupItem } from '@/components/ui/toggle-group';
import { pluralize } from '@/lib/format';
import type { Media } from '@/types/anicpy';
import type { SnapshotScopeProps } from '@/types/snapshots';

export const mediaName: Record<Media, string> = { anime: 'Anime', manga: 'Manga' };

/** The account select and the list switcher both snapshot pages open with. Either choice starts over: no page, no versions. */
export function SnapshotScope({ path, candidates, connection, lists, media }: SnapshotScopeProps & { path: string }) {
    function choose(query: { connection: string; list?: Media }) {
        router.get(path, query);
    }

    return (
        <div className="flex w-full flex-col gap-3">
            {candidates.length > 1 && connection && (
                <AccountSelect
                    accounts={candidates}
                    className="w-full max-w-md"
                    value={connection.id}
                    onValueChange={(value) => choose({ connection: value })}
                />
            )}

            {lists.length > 1 && connection && (
                <ToggleGroup
                    aria-label="List"
                    value={media ? [media] : []}
                    onValueChange={([next]) => next && choose({ connection: connection.id, list: next as Media })}
                    variant="outline"
                    spacing={2}
                    className="grid w-full max-w-md grid-cols-2 items-stretch"
                >
                    {lists.map((list) => (
                        <ToggleGroupItem
                            key={list.media}
                            value={list.media}
                            className="h-auto w-full flex-col items-start gap-1 px-4 py-2 text-left aria-pressed:border-primary aria-pressed:ring-1 aria-pressed:ring-primary"
                        >
                            <span className="flex items-center gap-2 font-medium">
                                {mediaName[list.media]}
                                {!list.enabled && <Badge variant="secondary">Not backed up</Badge>}
                            </span>
                            <span className="text-xs font-normal text-muted-foreground">
                                {list.version
                                    ? `v${list.version.number} · ${pluralize(list.version.entries, 'entry', 'entries')}`
                                    : 'Not backed up yet'}
                            </span>
                            {list.changedAt && (
                                <span className="text-xs font-normal text-muted-foreground">
                                    Changed <Time value={list.changedAt} />
                                </span>
                            )}
                        </ToggleGroupItem>
                    ))}
                </ToggleGroup>
            )}
        </div>
    );
}
