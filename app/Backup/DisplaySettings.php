<?php

namespace App\Backup;

use App\Enums\ListView;
use App\Models\Setting;

/**
 * The administrator's settings for how backed-up data is shown, with the default of each.
 *
 * A stored value that is no longer valid reads as the default instead of breaking the screens that depend on it.
 */
final class DisplaySettings
{
    /**
     * The anime list was the only list for a while, so its name is still the one the choice is stored under.
     */
    private const LIST_VIEW = 'anime_list_view';

    /**
     * Get how a list is shown, whichever kind it is: in pages until the administrator chooses otherwise.
     */
    public function listView(): ListView
    {
        $value = Setting::query()->where('key', self::LIST_VIEW)->first()?->value;

        return is_string($value) ? (ListView::tryFrom($value) ?? ListView::Paginated) : ListView::Paginated;
    }

    /**
     * Store how a list is shown.
     */
    public function saveListView(ListView $view): void
    {
        Setting::query()->updateOrCreate(['key' => self::LIST_VIEW], ['value' => $view->value]);
    }

    /**
     * Put every one of these settings back to its default.
     */
    public function reset(): void
    {
        Setting::query()->where('key', self::LIST_VIEW)->delete();
    }
}
