<?php

namespace App\Integrations\MyAnimeList;

use App\Enums\MediaType;
use App\Integrations\Contracts\EntryFormat;
use App\Integrations\Contracts\MediaProvider;
use App\Integrations\Data\MediaEntry;
use App\Integrations\Data\MediaList;
use App\Integrations\Data\ProviderCapabilities;
use App\Integrations\Data\ProviderCredentials;
use App\Integrations\Data\RemoteAccount;
use App\Integrations\Enums\AuthenticationFeature;
use App\Integrations\Enums\ListField;
use App\Integrations\Exceptions\ProviderException;

/**
 * Read-only retrieval of a MyAnimeList account's identity and its anime and manga lists.
 *
 * Every MyAnimeList HTTP call, response key and pagination detail stays inside App\Integrations\MyAnimeList, so the
 * backup engine only ever sees the MediaProvider contract. The two lists are read the same way, from the same
 * authorization, and differ in the endpoint, the fields asked for and the mapping of an element to an entry.
 */
final readonly class MyAnimeListProvider implements MediaProvider
{
    /**
     * Entries requested per page, the most MyAnimeList allows, to keep the number of requests low.
     */
    private const PAGE_SIZE = 1000;

    /**
     * What to include with every anime. MyAnimeList leaves most of it out unless it is asked for, and the account's own
     * dates, comments, tags and rewatch details are only returned when `list_status` names them.
     */
    private const ANIME_FIELDS = 'alternative_titles,media_type,num_episodes,nsfw,list_status{status,score,num_episodes_watched,is_rewatching,start_date,finish_date,priority,num_times_rewatched,rewatch_value,tags,comments,updated_at}';

    /**
     * What to include with every manga, which is the anime's fields with volumes and chapters in place of episodes.
     */
    private const MANGA_FIELDS = 'alternative_titles,media_type,num_volumes,num_chapters,nsfw,list_status{status,score,num_volumes_read,num_chapters_read,is_rereading,start_date,finish_date,priority,num_times_reread,reread_value,tags,comments,updated_at}';

    /**
     * The most pages a single retrieval reads, which at the page size covers 200,000 entries and keeps a faulty
     * response from keeping the backup requesting pages forever.
     */
    private const MAX_PAGES = 200;

    public function __construct(
        private MyAnimeListApi $api,
        private MyAnimeListEntryMapper $animeMapper,
        private MyAnimeListMangaEntryMapper $mangaMapper,
    ) {}

    public function identifier(): string
    {
        return MyAnimeListAuthentication::PROVIDER;
    }

    public function name(): string
    {
        return 'MyAnimeList';
    }

    /**
     * Describe what MyAnimeList supplies.
     */
    public function capabilities(): ProviderCapabilities
    {
        return new ProviderCapabilities(
            listFields: [
                ListField::Status,
                ListField::Score,
                ListField::EpisodesWatched,
                ListField::EpisodesTotal,
                ListField::ChaptersRead,
                ListField::ChaptersTotal,
                ListField::VolumesRead,
                ListField::VolumesTotal,
                ListField::StartedAt,
                ListField::CompletedAt,
                ListField::Notes,
            ],
            authenticationFeatures: [AuthenticationFeature::CredentialRenewal, AuthenticationFeature::ExpiryReporting],
            mediaTypes: [MediaType::Anime, MediaType::Manga],
        );
    }

    public function entryFormat(MediaType $type = MediaType::Anime): EntryFormat
    {
        return match ($type) {
            MediaType::Anime => new MyAnimeListEntryFormat,
            MediaType::Manga => new MyAnimeListMangaEntryFormat,
        };
    }

    /**
     * Look up the account that owns the access token.
     *
     * `GET /users/@me` returns the account's integer `id` and its `name`. The ID is the identifier MyAnimeList never
     * changes and keys the connection and its history, so it is never taken from the name, which can be changed. A
     * response that lacks either value is rejected rather than guessed at, so a malformed profile fails the pairing
     * loudly instead of attaching credentials to the wrong identity.
     */
    public function fetchAccount(ProviderCredentials $credentials): RemoteAccount
    {
        $body = $this->api->get('users/@me', $credentials);

        $id = $body['id'] ?? null;
        $name = $body['name'] ?? null;

        if (! is_int($id) || ! is_string($name) || trim($name) === '') {
            throw new ProviderException('MyAnimeList returned a profile without an account ID and name.');
        }

        return new RemoteAccount((string) $id, trim($name));
    }

    /**
     * Retrieve the account's list from `GET /users/@me/animelist` or `GET /users/@me/mangalist`, one page after
     * another.
     *
     * Adult-rated entries are asked for explicitly, because MyAnimeList leaves them out otherwise and a backup that
     * dropped them would show them as removed. The optional `status` filter is never sent, so the backup covers every
     * status. Entries are matched by their stable ID, never by position.
     *
     * MyAnimeList reports no total, only whether another page follows (`paging.next`). That link is not followed,
     * because it comes from a response and the access token must only ever go to MyAnimeList's API. Its `offset`
     * says where the next page starts, and the walk continues from there.
     *
     * A list is only returned once it is verifiably complete: every page was read and well formed, each next
     * page started further on than the one before, and no anime or manga appeared twice. Anything else throws, so a partial or
     * inconsistent retrieval can never be mistaken for the real list. An account with no entries is a real state and
     * is accepted: its first page is empty and has no next page.
     */
    public function fetchList(ProviderCredentials $credentials, MediaType $type = MediaType::Anime): MediaList
    {
        $this->capabilities()->assertSupportsMediaType($type);

        $entries = [];
        $seen = [];
        $offset = 0;

        for ($page = 1; $page <= self::MAX_PAGES; $page++) {
            $body = $this->api->get($this->endpoint($type), $credentials, [
                'fields' => $this->fields($type),
                'limit' => self::PAGE_SIZE,
                'offset' => $offset,
                'nsfw' => 'true',
            ]);

            $items = $body['data'] ?? null;
            $paging = $body['paging'] ?? null;

            if (! is_array($items) || ! array_is_list($items) || ! is_array($paging)) {
                throw new ProviderException('MyAnimeList returned a list page that could not be read.');
            }

            foreach ($items as $item) {
                $entry = $this->map($type, $item);

                if (isset($seen[$entry->providerMediaId])) {
                    throw $this->inconsistent($this->noun($type).' appears more than once');
                }

                $seen[$entry->providerMediaId] = true;
                $entries[] = $entry;
            }

            $next = $paging['next'] ?? null;

            if ($next === null) {
                return new MediaList($entries);
            }

            $offset = $this->nextOffset($next, $offset);
        }

        throw $this->inconsistent('there are more pages than a backup will read');
    }

    /**
     * Get the endpoint that lists an account's anime or manga.
     */
    private function endpoint(MediaType $type): string
    {
        return match ($type) {
            MediaType::Anime => 'users/@me/animelist',
            MediaType::Manga => 'users/@me/mangalist',
        };
    }

    /**
     * Get what to include with every anime or manga.
     */
    private function fields(MediaType $type): string
    {
        return match ($type) {
            MediaType::Anime => self::ANIME_FIELDS,
            MediaType::Manga => self::MANGA_FIELDS,
        };
    }

    /**
     * Map one element of the list to an entry.
     *
     * @throws ProviderException
     */
    private function map(MediaType $type, mixed $item): MediaEntry
    {
        return match ($type) {
            MediaType::Anime => $this->animeMapper->map($item),
            MediaType::Manga => $this->mangaMapper->map($item),
        };
    }

    /**
     * Get the words that name one anime or manga in an error.
     */
    private function noun(MediaType $type): string
    {
        return match ($type) {
            MediaType::Anime => 'an anime',
            MediaType::Manga => 'a manga',
        };
    }

    /**
     * Read where the next page starts from the `next` link, which must lead further on than the page just read.
     *
     * @throws ProviderException
     */
    private function nextOffset(mixed $next, int $current): int
    {
        $query = is_string($next) ? parse_url($next, PHP_URL_QUERY) : null;

        if (! is_string($query)) {
            throw new ProviderException('MyAnimeList returned a list page that could not be read.');
        }

        parse_str($query, $parameters);

        $offset = $parameters['offset'] ?? null;

        if (! is_string($offset) || ! ctype_digit($offset) || (int) $offset <= $current) {
            throw $this->inconsistent('the next page does not start further on');
        }

        return (int) $offset;
    }

    /**
     * Build the error for pagination that does not add up. The reason is fixed text, never response content.
     */
    private function inconsistent(string $reason): ProviderException
    {
        return new ProviderException("MyAnimeList returned an incomplete or inconsistent list: {$reason}.");
    }
}
