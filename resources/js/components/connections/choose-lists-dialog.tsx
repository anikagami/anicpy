import { useForm } from '@inertiajs/react';
import { BookOpenIcon, TvIcon } from 'lucide-react';

import { AccountName } from '@/components/provider';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Field, FieldContent, FieldDescription, FieldError, FieldLabel } from '@/components/ui/field';
import { Spinner } from '@/components/ui/spinner';
import type { Media } from '@/types/anicpy';
import type { ConnectionRow } from '@/types/connections';

const lists: Record<Media, { label: string; description: string; icon: typeof TvIcon }> = {
    anime: { label: 'Anime', description: 'Your anime list: statuses, progress, scores.', icon: TvIcon },
    manga: { label: 'Manga', description: 'Your manga list: statuses, chapters, volumes, scores.', icon: BookOpenIcon },
};

/** Not dismissible: a new account is only backed up once it is answered, so it asks again until then. */
export function ChooseListsDialog({ account }: { account: ConnectionRow | null }) {
    return (
        <Dialog open={account !== null} disablePointerDismissal>
            <DialogContent showCloseButton={false}>
                {account && <ChooseListsForm key={account.id} account={account} />}
            </DialogContent>
        </Dialog>
    );
}

function ChooseListsForm({ account }: { account: ConnectionRow }) {
    const form = useForm<{ lists: Media[] }>({ lists: ['anime'] });
    const { data, setData, errors, processing } = form;

    function toggle(media: Media, checked: boolean) {
        setData('lists', checked ? [...data.lists, media] : data.lists.filter((current) => current !== media));
    }

    function submit(event: React.FormEvent) {
        event.preventDefault();
        form.put(`/connections/${account.id}/lists`, { preserveScroll: true });
    }

    return (
        <form onSubmit={submit} className="flex flex-col gap-6">
            <DialogHeader>
                <DialogTitle>What should be backed up?</DialogTitle>
                <DialogDescription>
                    Choose the lists to back up for this account. You can change it later in its settings.
                </DialogDescription>
            </DialogHeader>

            <div className="rounded-lg border bg-muted/40 px-3 py-2">
                <AccountName account={account} />
            </div>

            <div className="flex flex-col gap-2" data-invalid={!!errors.lists}>
                {account.availableLists.map((media) => {
                    const { label, description, icon: Icon } = lists[media];
                    const checked = data.lists.includes(media);

                    return (
                        <FieldLabel key={media} htmlFor={`choose-${media}`}>
                            <Field orientation="horizontal">
                                <span className="flex size-9 shrink-0 items-center justify-center rounded-lg bg-primary/10 text-primary">
                                    <Icon className="size-5" />
                                </span>
                                <FieldContent>
                                    <span className="text-sm font-medium">{label}</span>
                                    <FieldDescription>{description}</FieldDescription>
                                </FieldContent>
                                <Checkbox
                                    id={`choose-${media}`}
                                    checked={checked}
                                    onCheckedChange={(value) => toggle(media, value)}
                                />
                            </Field>
                        </FieldLabel>
                    );
                })}
                <FieldError>{errors.lists}</FieldError>
            </div>

            <DialogFooter>
                <Button type="submit" disabled={processing || data.lists.length === 0}>
                    {processing && <Spinner data-icon="inline-start" />}
                    Start backup
                </Button>
            </DialogFooter>
        </form>
    );
}
