<?php

namespace App\Integrations\Anica;

use App\Integrations\Exceptions\ProviderException;

/**
 * One page of Anica's list response with the pagination signals the backup relies on.
 *
 * The signals are `data`, `links.next` and `meta.current_page`, `meta.last_page` and `meta.total`. A page
 * that lacks any of them, or holds one of the wrong type, is rejected: whether a list is complete can only
 * be judged from signals that are all present and well formed.
 */
final readonly class AnicaListPage
{
    /**
     * @param  list<mixed>  $items  The raw entries of the page.
     */
    public function __construct(
        public array $items,
        public ?string $next,
        public int $currentPage,
        public int $lastPage,
        public int $total,
    ) {}

    /**
     * Read the decoded body of a list response.
     *
     * @param  array<string, mixed>  $body
     *
     * @throws ProviderException When the body lacks a pagination signal or holds one of the wrong type.
     */
    public static function from(array $body): self
    {
        $items = $body['data'] ?? null;
        $links = $body['links'] ?? null;
        $meta = $body['meta'] ?? null;

        $next = is_array($links) && array_key_exists('next', $links) ? $links['next'] : false;
        $currentPage = is_array($meta) ? ($meta['current_page'] ?? null) : null;
        $lastPage = is_array($meta) ? ($meta['last_page'] ?? null) : null;
        $total = is_array($meta) ? ($meta['total'] ?? null) : null;

        $readable = is_array($items) && array_is_list($items)
            && ($next === null || (is_string($next) && $next !== ''))
            && is_int($currentPage) && $currentPage >= 1
            && is_int($lastPage) && $lastPage >= 1
            && is_int($total) && $total >= 0;

        if (! $readable) {
            throw new ProviderException('Anica returned a list page that could not be read.');
        }

        return new self($items, $next, $currentPage, $lastPage, $total);
    }

    /**
     * Determine whether Anica presents this page as the final one.
     */
    public function isLast(): bool
    {
        return $this->currentPage === $this->lastPage;
    }
}
