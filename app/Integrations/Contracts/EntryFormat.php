<?php

namespace App\Integrations\Contracts;

use App\Integrations\Enums\ListField;
use InvalidArgumentException;

/**
 * The shape of one provider's list entries, in the form they are compared, stored and exported in.
 *
 * Every provider keeps its entries as one flat record in its own vocabulary, so MyAnimeList's records use the names
 * MyAnimeList's API gives them and Anica's use Anica's. A provider has a format for each kind of media it supplies,
 * because an anime and a manga have different fields. Entries are only ever compared with entries of the same list
 * of the same account, so two providers, or two kinds of list, never need the same fields. A format is the one place that knows its provider's record:
 * how its values are normalized, which of them are the account's own data and so take part in change detection, and
 * where the list page finds the values it shows.
 *
 * Changing what a format normalizes or compares is a new canonical format version (see ListCanonicalizer).
 */
interface EntryFormat
{
    /**
     * Get the record in its canonical form: every value normalized, so that two records that mean the same thing are
     * identical, and the fields in the order they are exported.
     *
     * The record must be accepted again as it is returned, because stored entries are normalized again whenever they
     * are read.
     *
     * @param  array<string, mixed>  $fields  The entry's fields, without its provider's ID of it and its title.
     * @return array<string, mixed>
     *
     * @throws InvalidArgumentException When a value cannot be normalized.
     */
    public function normalize(array $fields): array;

    /**
     * Get the fields of a canonical record that change detection compares, by name.
     *
     * Only the account's own data belongs here. The details of the anime or manga itself and the times a provider edited
     * something stay out, so that an edit at the provider never creates a version.
     *
     * @param  array<string, mixed>  $fields  A record as normalize() returns it.
     * @return array<string, mixed>
     */
    public function comparedFields(array $fields): array;

    /**
     * Get where a record holds a list field, as a dotted path into the record such as "status" or "note.body".
     *
     * @return string|null The path, or null when the provider has no such field.
     */
    public function path(ListField $field): ?string;

    /**
     * Get the account's own details that the list shows besides its list fields, by path, with the label to show.
     *
     * @return array<string, string>
     */
    public function personalDetails(): array;

    /**
     * Get the details of the anime or manga itself that the list shows, by path, with the label to show.
     *
     * @return array<string, string>
     */
    public function mediaDetails(): array;
}
