<?php

namespace App\Livewire\Concerns;

use App\Enums\MediaType;
use App\Models\ConnectionList;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Url;

/**
 * Lets a page that shows one connection show one of its lists at a time, such as its anime or its manga.
 *
 * The page has a `selected` connection, whose `lists` are loaded. The list is chosen with the `list` parameter of the
 * address, and an unknown or missing one means the first, so a link made before an account had a second list keeps
 * working. A page with only one list to show has nothing to choose, and shows no switch (see the `list-switcher`
 * component).
 */
trait ChoosesList
{
    /**
     * The kind of list shown, such as `anime` or `manga`. Empty means the first one the account has.
     */
    #[Url(as: 'list', except: '')]
    public string $mediaType = '';

    /**
     * Get the lists of the selected connection that are shown: the ones it backs up, and the ones it no longer backs up
     * but still holds a history of.
     *
     * @return Collection<int, ConnectionList>
     */
    #[Computed]
    public function lists(): Collection
    {
        return $this->selected === null
            ? new Collection
            : $this->selected->lists->filter(fn (ConnectionList $list): bool => $list->enabled || $list->current_version_id !== null)->values();
    }

    /**
     * Get the list that is shown: the one chosen, or the first when none or an unknown one was chosen.
     */
    #[Computed]
    public function selectedList(): ?ConnectionList
    {
        return $this->lists->first(fn (ConnectionList $list): bool => $list->media_type->value === $this->mediaType) ?? $this->lists->first();
    }

    /**
     * Get the kind of list that is shown.
     */
    #[Computed]
    public function selectedType(): MediaType
    {
        return $this->selectedList?->media_type ?? MediaType::Anime;
    }
}
