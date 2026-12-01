<?php

namespace App\Enums;

use App\Integrations\Enums\ListField;

/**
 * The kind of list an account keeps at its provider, and so the kind of list that is backed up.
 *
 * An account has one list for each kind, with its own entries, its own versions and its own snapshot files, so that
 * changing one never creates a version of the other. What differs between the kinds in a snapshot file, the names it
 * gives the list and the ID of an entry, is kept here, so that nothing else has to know which kind it is handling.
 */
enum MediaType: string
{
    case Anime = 'anime';
    case Manga = 'manga';

    /**
     * Get the kind as shown to the administrator.
     */
    public function label(): string
    {
        return match ($this) {
            self::Anime => __('Anime'),
            self::Manga => __('Manga'),
        };
    }

    /**
     * Get the name of the page that browses the list, which is also the list's name in the menu.
     */
    public function listLabel(): string
    {
        return match ($this) {
            self::Anime => __('Anime list'),
            self::Manga => __('Manga list'),
        };
    }

    /**
     * Get the name of the route of the page that browses the list.
     */
    public function listRoute(): string
    {
        return match ($this) {
            self::Anime => 'anime-list.index',
            self::Manga => 'manga-list.index',
        };
    }

    /**
     * Get what progress through an entry counts, by the name of the column that shows it.
     *
     * Each count holds the list field of how far the account got and of how many there are, and the label of its column
     * and the noun for what it counts. An anime counts episodes. A manga counts chapters and volumes, which readers
     * follow separately, so each has a column of its own.
     *
     * @return array<string, array{label: string, unit: string, done: ListField, total: ListField}>
     */
    public function progressCounts(): array
    {
        return match ($this) {
            self::Anime => [
                'progress' => ['label' => __('Progress'), 'unit' => __('episodes'), 'done' => ListField::EpisodesWatched, 'total' => ListField::EpisodesTotal],
            ],
            self::Manga => [
                'chapters' => ['label' => __('Chapters'), 'unit' => __('chapters'), 'done' => ListField::ChaptersRead, 'total' => ListField::ChaptersTotal],
                'volumes' => ['label' => __('Volumes'), 'unit' => __('volumes'), 'done' => ListField::VolumesRead, 'total' => ListField::VolumesTotal],
            ],
        };
    }

    /**
     * Get the name a status has for this kind of list when the provider says the account is going through it now,
     * which is "watching" for an anime and "reading" for a manga.
     */
    public function currentStatusLabel(): string
    {
        return match ($this) {
            self::Anime => __('Watching'),
            self::Manga => __('Reading'),
        };
    }

    /**
     * Get the name a status has for this kind of list when the provider says the account is going through it again.
     */
    public function repeatingStatusLabel(): string
    {
        return match ($this) {
            self::Anime => __('Rewatching'),
            self::Manga => __('Rereading'),
        };
    }

    /**
     * Get the name the list has in a snapshot file.
     */
    public function listKey(): string
    {
        return match ($this) {
            self::Anime => 'animelist',
            self::Manga => 'mangalist',
        };
    }

    /**
     * Get the name the ID of an entry has in a snapshot file, which is the provider's own ID of the anime or manga.
     */
    public function idKey(): string
    {
        return match ($this) {
            self::Anime => 'provider_anime_id',
            self::Manga => 'provider_manga_id',
        };
    }

    /**
     * Get the directory, inside an account's own on the backups disk, that holds the snapshot files of the list, or
     * null when they sit in the account's directory itself.
     *
     * Anime was the only kind of list for a while, and its files stay where they were first written. The same word
     * names the kind in the name of a file that is downloaded.
     */
    public function archiveDirectory(): ?string
    {
        return match ($this) {
            self::Anime => null,
            self::Manga => 'manga',
        };
    }
}
