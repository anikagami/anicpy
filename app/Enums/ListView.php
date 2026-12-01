<?php

namespace App\Enums;

/**
 * How a list is shown on the pages that browse it, the anime list and the manga list: in pages, or all at once.
 */
enum ListView: string
{
    case Paginated = 'paginated';
    case Full = 'full';

    /**
     * How many entries a page lists when the list is paginated.
     */
    public const PAGE_SIZE = 25;

    /**
     * Get the view as shown to the administrator.
     */
    public function label(): string
    {
        return match ($this) {
            self::Paginated => __('Pages of :count entries', ['count' => self::PAGE_SIZE]),
            self::Full => __('The full list on one page'),
        };
    }

    /**
     * Get what the view means, as shown to the administrator.
     */
    public function description(): string
    {
        return match ($this) {
            self::Paginated => __('Moves through the list a page at a time, which stays fast however long the list is.'),
            self::Full => __('Shows every entry at once, so nothing is split across pages. A very long list takes longer to load.'),
        };
    }
}
