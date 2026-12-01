<?php

namespace App\Integrations\AniList;

use App\Enums\MediaType;
use App\Integrations\Contracts\EntryFormat;
use App\Integrations\Contracts\MediaProvider;
use App\Integrations\Data\MediaList;
use App\Integrations\Data\ProviderCapabilities;
use App\Integrations\Data\ProviderCredentials;
use App\Integrations\Data\RemoteAccount;
use App\Integrations\Enums\AuthenticationFeature;
use App\Integrations\Enums\ListField;
use App\Integrations\Exceptions\ProviderException;
use App\Integrations\Exceptions\ReauthorizationRequiredException;
use Carbon\CarbonInterface;
use Illuminate\Support\Sleep;

/**
 * Read-only retrieval of an AniList account's identity and its anime and manga lists.
 *
 * Every AniList HTTP call, GraphQL query and pagination detail stays inside App\Integrations\AniList, so the backup
 * engine only ever sees the MediaProvider contract. AniList serves both lists from one query and one authorization,
 * told which it is for by `type`, so the two are read the same way and differ in the fields asked for.
 */
final readonly class AniListProvider implements MediaProvider
{
    /**
     * Entries requested per chunk, the most AniList allows, to keep the number of requests low: AniList limits an
     * address to about 90 requests a minute, and sometimes to 30.
     */
    private const CHUNK_SIZE = 500;

    /**
     * The most chunks a single retrieval reads, which at the chunk size covers 200,000 entries and keeps a faulty
     * response from keeping the backup requesting chunks forever.
     */
    private const MAX_CHUNKS = 400;

    /**
     * Milliseconds to wait before each chunk is requested, so that a long list is read at a pace well under the limit
     * rather than all at once. A minute of them stays below even the lower limit of 30 requests.
     */
    private const REQUEST_INTERVAL_MILLISECONDS = 1000;

    /**
     * Seconds that reading a list may take, waiting for AniList included. A request that failed is not repeated when
     * waiting for it would pass this, so that a retrieval always ends well before the backup's own time limit and
     * fails with what AniList said instead of being cut off.
     */
    private const RETRIEVAL_BUDGET_SECONDS = 180;

    private const VIEWER_QUERY = 'query { Viewer { id name } }';

    /**
     * The account's anime or manga list, a chunk at a time.
     *
     * Every list is read, status lists and custom lists alike, but only the entries are kept, once each: an entry that
     * is in custom lists as well is returned once for each of them, and an entry that is hidden from the status lists
     * is only in its custom lists, where a backup that skipped them would miss it. What the lists are called is not
     * kept. Which of them an entry is in is kept for a manga and not for an anime, whose record stays as it was first
     * stored (see AniListEntryFormat). The scores are asked for on the 100 point scale, whichever scoring system the
     * account uses, so that they read the same on every list.
     *
     * The fields that only one kind of list has are the `%placeholders%`, which listQuery() fills in, so that each kind
     * asks for its own fields and nothing else.
     */
    private const LIST_QUERY = <<<'GRAPHQL'
        query ($userId: Int!, $type: MediaType!, $chunk: Int, $perChunk: Int) {
          MediaListCollection(userId: $userId, type: $type, chunk: $chunk, perChunk: $perChunk) {
            hasNextChunk
            lists {
              entries {
                status
                score(format: POINT_100)
                progress
                %volumesRead%
                repeat
                priority
                private
                hiddenFromStatusLists
                %customLists%
                advancedScores
                notes
                createdAt
                updatedAt
                startedAt { year month day }
                completedAt { year month day }
                media { id idMal title { romaji english native } synonyms format %totals% isAdult }
              }
            }
          }
        }
        GRAPHQL;

    public function __construct(private AniListApi $api, private AniListEntryMapper $mapper) {}

    public function identifier(): string
    {
        return AniListAuthentication::PROVIDER;
    }

    public function name(): string
    {
        return 'AniList';
    }

    /**
     * Describe what AniList supplies.
     *
     * Its access tokens cannot be renewed, so the account is reconnected when its token expires after a year.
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
            authenticationFeatures: [AuthenticationFeature::ExpiryReporting],
            mediaTypes: [MediaType::Anime, MediaType::Manga],
        );
    }

    public function entryFormat(MediaType $type = MediaType::Anime): EntryFormat
    {
        $this->capabilities()->assertSupportsMediaType($type);

        return new AniListEntryFormat($type);
    }

    /**
     * Look up the account that owns the access token.
     *
     * The ID is the identifier AniList never changes and keys the connection and its history, so it is never taken
     * from the name, which can be changed. A response that lacks either value is rejected rather than guessed at.
     */
    public function fetchAccount(ProviderCredentials $credentials): RemoteAccount
    {
        $viewer = $this->viewer($credentials);

        return new RemoteAccount((string) $viewer['id'], $viewer['name']);
    }

    /**
     * Retrieve the account's anime or manga list with `MediaListCollection`, one chunk after another.
     *
     * A list is only returned once it is verifiably complete: every chunk was read and well formed, AniList said
     * that no chunk follows the last one, and an anime or manga that came back more than once came back identical.
     * Anything else throws, so a partial or inconsistent retrieval can never be mistaken for the real list. An
     * account with no entries is a real state and is accepted: its first chunk has no lists and no chunk follows it.
     *
     * The chunks are requested one second apart, and a request that fails because AniList could not be reached,
     * answered with a server error or limited the rate of requests is made again where it stopped, never from the first
     * chunk (see AniListApi). All of it has to fit the retrieval budget, which keeps it inside the backup's time limit.
     */
    public function fetchList(ProviderCredentials $credentials, MediaType $type = MediaType::Anime): MediaList
    {
        $this->capabilities()->assertSupportsMediaType($type);

        $giveUpAt = now()->addSeconds(self::RETRIEVAL_BUDGET_SECONDS);
        $userId = $this->viewer($credentials, $giveUpAt)['id'];
        $query = $this->listQuery($type);
        $entries = [];

        for ($chunk = 1; $chunk <= self::MAX_CHUNKS; $chunk++) {
            Sleep::for(self::REQUEST_INTERVAL_MILLISECONDS)->milliseconds();

            $data = $this->api->query($query, ['userId' => $userId, 'type' => $this->graphQlType($type), 'chunk' => $chunk, 'perChunk' => self::CHUNK_SIZE], $credentials, $giveUpAt);

            $collection = $data['MediaListCollection'] ?? null;
            $lists = is_array($collection) ? ($collection['lists'] ?? null) : null;
            $hasNextChunk = is_array($collection) ? ($collection['hasNextChunk'] ?? null) : null;

            if (! is_array($lists) || ! array_is_list($lists) || ! is_bool($hasNextChunk)) {
                throw new ProviderException('AniList returned a list chunk that could not be read.');
            }

            foreach ($lists as $list) {
                $items = is_array($list) ? ($list['entries'] ?? null) : null;

                if (! is_array($items) || ! array_is_list($items)) {
                    throw new ProviderException('AniList returned a list chunk that could not be read.');
                }

                foreach ($items as $item) {
                    $entry = $this->mapper->map($item, $type);
                    $known = $entries[$entry->providerMediaId] ?? null;

                    if ($known !== null && ($known->title !== $entry->title || $known->fields !== $entry->fields)) {
                        throw new ProviderException("AniList returned an incomplete or inconsistent list: {$this->noun($type)} appears more than once with different details.");
                    }

                    $entries[$entry->providerMediaId] = $entry;
                }
            }

            if (! $hasNextChunk) {
                return new MediaList($entries);
            }
        }

        throw new ProviderException('AniList returned an incomplete or inconsistent list: there are more chunks than a backup will read.');
    }

    /**
     * Get the query for the list of a kind of media: the template with the fields that kind has.
     */
    private function listQuery(MediaType $type): string
    {
        return strtr(self::LIST_QUERY, match ($type) {
            MediaType::Anime => ['%totals%' => 'episodes', '%volumesRead%' => '', '%customLists%' => ''],
            MediaType::Manga => ['%totals%' => 'chapters volumes', '%volumesRead%' => 'progressVolumes', '%customLists%' => 'customLists'],
        });
    }

    /**
     * Get the name AniList gives a kind of media in its `MediaType` enum, which is the kind in capital letters.
     */
    private function graphQlType(MediaType $type): string
    {
        return strtoupper($type->value);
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
     * Read the account the access token belongs to.
     *
     * A token AniList does not recognize can also be answered with no viewer at all instead of an error.
     *
     * @param  CarbonInterface|null  $giveUpAt  When the caller has to be done, which stops requests from being repeated.
     * @return array{id: int, name: string}
     *
     * @throws ReauthorizationRequiredException When AniList does not know the token.
     * @throws ProviderException When the profile lacks the account ID or name.
     */
    private function viewer(ProviderCredentials $credentials, ?CarbonInterface $giveUpAt = null): array
    {
        $data = $this->api->query(self::VIEWER_QUERY, [], $credentials, $giveUpAt);

        if (! array_key_exists('Viewer', $data) || $data['Viewer'] === null) {
            throw new ReauthorizationRequiredException('AniList did not recognize the access token.');
        }

        $viewer = $data['Viewer'];
        $id = is_array($viewer) ? ($viewer['id'] ?? null) : null;
        $name = is_array($viewer) ? ($viewer['name'] ?? null) : null;

        if (! is_int($id) || $id < 1 || ! is_string($name) || trim($name) === '') {
            throw new ProviderException('AniList returned a profile without an account ID and name.');
        }

        return ['id' => $id, 'name' => trim($name)];
    }
}
