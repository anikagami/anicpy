import { router } from '@inertiajs/react';

import { SettingsLayout } from '@/components/settings-layout';
import { Field, FieldContent, FieldDescription, FieldLabel, FieldLegend, FieldSet } from '@/components/ui/field';
import { RadioGroup, RadioGroupItem } from '@/components/ui/radio-group';
import { Select, SelectContent, SelectGroup, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';

type ListView = 'paginated' | 'full';
type TitleLanguage = 'english' | 'romaji' | 'japanese';

const views: Array<{ value: ListView; label: string; description: string }> = [
    {
        value: 'paginated',
        label: 'Pages',
        description: 'Moves through the list a page at a time, which stays fast however long the list is.',
    },
    {
        value: 'full',
        label: 'Everything on one page',
        description: 'Shows the whole list on one page, so nothing is split across pages.',
    },
];

const titleLanguages: Array<{ value: TitleLanguage; label: string; description: string }> = [
    {
        value: 'english',
        label: 'English',
        description: 'English title, then romaji, then Japanese when one is missing.',
    },
    {
        value: 'romaji',
        label: 'Romaji',
        description: 'Romaji title, then English, then Japanese when one is missing.',
    },
    {
        value: 'japanese',
        label: 'Japanese',
        description: 'Japanese title, then romaji, then English when one is missing.',
    },
];

interface Props {
    listView: ListView;
    titleLanguage: TitleLanguage;
    pageSize: number;
    pageSizes: number[];
}

export default function Appearance({ listView, titleLanguage, pageSize, pageSizes }: Props) {
    function save(changes: Partial<{ list_view: ListView; title_language: TitleLanguage; page_size: number }>) {
        router.patch('/settings/appearance', changes, { preserveScroll: true });
    }

    const pageSizeItems = pageSizes.map((size) => ({ value: String(size), label: `${size} entries per page` }));

    return (
        <SettingsLayout title="Appearance" description="Update the appearance settings for your account">
            <div className="flex flex-col gap-10">
                <FieldSet>
                    <FieldLegend>Lists</FieldLegend>
                    <FieldDescription>How a list is shown on the Anime list and Manga list pages.</FieldDescription>
                    <RadioGroup value={listView} onValueChange={(value) => save({ list_view: value as ListView })}>
                        {views.map((view) => (
                            <FieldLabel key={view.value} htmlFor={`list-view-${view.value}`}>
                                <Field orientation="horizontal">
                                    <FieldContent>
                                        <span className="text-sm font-medium">{view.label}</span>
                                        <FieldDescription>{view.description}</FieldDescription>
                                        {view.value === 'paginated' && listView === 'paginated' && (
                                            <Select
                                                items={pageSizeItems}
                                                value={String(pageSize)}
                                                onValueChange={(value) => value && save({ page_size: Number(value) })}
                                            >
                                                <SelectTrigger className="mt-2 w-56" aria-label="Entries per page">
                                                    <SelectValue />
                                                </SelectTrigger>
                                                <SelectContent>
                                                    <SelectGroup>
                                                        {pageSizeItems.map((item) => (
                                                            <SelectItem key={item.value} value={item.value}>
                                                                {item.label}
                                                            </SelectItem>
                                                        ))}
                                                    </SelectGroup>
                                                </SelectContent>
                                            </Select>
                                        )}
                                    </FieldContent>
                                    <RadioGroupItem id={`list-view-${view.value}`} value={view.value} />
                                </Field>
                            </FieldLabel>
                        ))}
                    </RadioGroup>
                </FieldSet>

                <FieldSet>
                    <FieldLegend>Titles</FieldLegend>
                    <FieldDescription>
                        Which title the Anime list and Manga list show. Searching matches every title, not only the one
                        shown.
                    </FieldDescription>
                    <RadioGroup
                        value={titleLanguage}
                        onValueChange={(value) => save({ title_language: value as TitleLanguage })}
                    >
                        {titleLanguages.map((language) => (
                            <FieldLabel key={language.value} htmlFor={`title-language-${language.value}`}>
                                <Field orientation="horizontal">
                                    <FieldContent>
                                        <span className="text-sm font-medium">{language.label}</span>
                                        <FieldDescription>{language.description}</FieldDescription>
                                    </FieldContent>
                                    <RadioGroupItem id={`title-language-${language.value}`} value={language.value} />
                                </Field>
                            </FieldLabel>
                        ))}
                    </RadioGroup>
                </FieldSet>
            </div>
        </SettingsLayout>
    );
}
