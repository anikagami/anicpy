<?php

namespace App\Integrations\Anica;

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

/**
 * Read-only retrieval of an Anica account's identity and list.
 *
 * Every Anica HTTP call, response key and OAuth behavior stays inside App\Integrations\Anica, so the
 * backup engine only ever sees the MediaProvider contract.
 */
final readonly class AnicaProvider implements MediaProvider
{
    /**
     * Entries requested per page, the most Anica allows (1 to 500, default 300), to keep the number of requests low.
     */
    private const PAGE_SIZE = 500;

    /**
     * The related data to include with every entry.
     */
    private const INCLUDES = 'reminder,note';

    /**
     * The most pages a single retrieval reads, which at the page size covers 500,000 entries and keeps a
     * faulty response from keeping the backup requesting pages forever.
     */
    private const MAX_PAGES = 1000;

    public function __construct(private AnicaApi $api, private AnicaEntryMapper $mapper) {}

    public function identifier(): string
    {
        return AnicaSettings::PROVIDER;
    }

    public function name(): string
    {
        return 'Anica';
    }

    /**
     * Describe what Anica supplies.
     *
     * Personal scores are unsupported because the list endpoint carries none. The total episode count
     * is the number of episodes Anica has in its database (`anime.episode_count`).
     */
    public function capabilities(): ProviderCapabilities
    {
        return new ProviderCapabilities(
            listFields: [
                ListField::Status,
                ListField::EpisodesWatched,
                ListField::EpisodesTotal,
                ListField::StartedAt,
                ListField::CompletedAt,
                ListField::Notes,
            ],
            authenticationFeatures: [AuthenticationFeature::CredentialRenewal, AuthenticationFeature::ExpiryReporting],
            retrievalNote: __('Backups reflect the account\'s mature-content setting on Anica. Turning it off hides mature (NSFW) entries from Anica\'s API, so they are missing from the next backup and can appear as removed in the comparison. Keep the setting the same between backups to avoid that.'),
        );
    }

    public function entryFormat(MediaType $type = MediaType::Anime): EntryFormat
    {
        $this->capabilities()->assertSupportsMediaType($type);

        return new AnicaEntryFormat;
    }

    /**
     * Look up the account that owns the access token.
     *
     * `GET {api}/me` (Anica's `/v1/me`) returns `{"data": {"id": 1, "username": "string"}}`: the account
     * wrapped in "data", with its integer ID in "id" and its name in "username". The ID is the
     * identifier Anica never changes and keys the connection and its history, so it is never taken from
     * the username, which can be renamed. A response that lacks either value is rejected rather than
     * guessed at, so a malformed profile fails the pairing loudly instead of attaching credentials to
     * the wrong identity.
     */
    public function fetchAccount(ProviderCredentials $credentials): RemoteAccount
    {
        $body = $this->api->get('me', $credentials);

        $profile = $body['data'] ?? null;
        $id = is_array($profile) ? ($profile['id'] ?? null) : null;
        $username = is_array($profile) ? ($profile['username'] ?? null) : null;

        $validId = is_int($id);
        $validUsername = is_string($username) && trim($username) !== '';

        if (! $validId || ! $validUsername) {
            throw new ProviderException('Anica returned a profile without an account ID and username.');
        }

        return new RemoteAccount((string) $id, trim($username));
    }

    /**
     * Retrieve the account's list from `GET {api}/me/animelist`, one page after another.
     *
     * Every request carries the same page size and includes, the personal reminder and note that the
     * backup must preserve, and authenticates with the connection's own bearer token, which needs the
     * `account:read` scope. Pages start at 1 and the walk stops after the last page Anica reports.
     *
     * A list is only returned once it is verifiably complete: every page was read, the page numbers were
     * consecutive, the last page and total never changed, the `next` link agreed with the last page, no anime
     * appeared twice, and the distinct entries add up to the reported total. Anything else throws, so a
     * partial or inconsistent retrieval can never be mistaken for the real list.
     *
     * An account with no entries is a real state and is accepted, but only as a complete empty list: page 1
     * is the final page, its data is empty, its next link is null and the reported total is zero. A page
     * with entries beside a total of zero, or an empty page beside a positive total, is a contradiction
     * and is rejected rather than read as an emptied account.
     *
     * The optional comma-separated `status` filter is never sent, so the backup covers every status
     * (planning, watching, on_hold, completed and dropped) instead of whatever a filter would leave out.
     * Anica orders entries by romanized title, falling back to English, then by status. That order says
     * nothing about identity: entries are matched by their stable ID, never by position.
     */
    public function fetchList(ProviderCredentials $credentials, MediaType $type = MediaType::Anime): MediaList
    {
        $this->capabilities()->assertSupportsMediaType($type);

        $entries = [];
        $seen = [];
        $lastPage = null;
        $total = null;
        $page = 1;

        do {
            $current = AnicaListPage::from($this->api->get('me/animelist', $credentials, [
                'page' => $page,
                'per_page' => self::PAGE_SIZE,
                'include' => self::INCLUDES,
            ]));

            $lastPage ??= $current->lastPage;
            $total ??= $current->total;

            $this->assertConsistent($current, $page, $lastPage, $total);

            foreach ($current->items as $item) {
                $entry = $this->mapper->map($item);

                if (isset($seen[$entry->providerMediaId])) {
                    throw $this->inconsistent('an anime appears more than once');
                }

                $seen[$entry->providerMediaId] = true;
                $entries[] = $entry;
            }

            if (count($entries) > $total) {
                throw $this->inconsistent('there are more entries than the reported total');
            }

            $page++;
        } while ($page <= $lastPage);

        if (count($entries) !== $total) {
            throw $this->inconsistent('fewer entries arrived than the reported total');
        }

        return new MediaList($entries);
    }

    /**
     * Check that a page agrees with the page before it and with itself.
     *
     * The pages must come in consecutive order, the last page and total must not change from page to
     * page, and the `next` link must exist exactly when more pages follow. Any disagreement means the
     * pagination cannot be trusted, so no part of the list is used.
     *
     * @throws ProviderException
     */
    private function assertConsistent(AnicaListPage $page, int $requestedPage, int $lastPage, int $total): void
    {
        if ($page->currentPage !== $requestedPage) {
            throw $this->inconsistent('the pages are not consecutive');
        }

        if ($page->lastPage !== $lastPage || $page->total !== $total) {
            throw $this->inconsistent('the page count or total changed between pages');
        }

        if ($total === 0 && ($lastPage !== 1 || $page->items !== [])) {
            throw $this->inconsistent('a total of zero requires a single page without entries');
        }

        if ($lastPage > self::MAX_PAGES) {
            throw $this->inconsistent('there are more pages than a backup will read');
        }

        if ($page->isLast() !== ($page->next === null)) {
            throw $this->inconsistent('the next link disagrees with the last page');
        }
    }

    /**
     * Build the error for pagination that does not add up. The reason is fixed text, never response content.
     */
    private function inconsistent(string $reason): ProviderException
    {
        return new ProviderException("Anica returned an incomplete or inconsistent list: {$reason}.");
    }
}
