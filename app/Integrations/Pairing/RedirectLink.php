<?php

namespace App\Integrations\Pairing;

use SensitiveParameter;

/**
 * What a provider sent the administrator's browser back with, read from the address the administrator pasted.
 *
 * Only the query is read. The host and the path do not matter, because the administrator may have been sent to an
 * address that did not load, and the code is exchanged against the redirect address that was saved with the app, never
 * against the pasted one. The same three values are what the callback reads from its own request.
 */
final readonly class RedirectLink
{
    public function __construct(
        public string $state,
        #[SensitiveParameter] public ?string $code,
        public ?string $error,
    ) {}

    /**
     * Read the returned values from the pasted text, or get null when it is not the address of a return.
     *
     * A return carries the state and either a code or an error. The address of the provider's own authorization page
     * carries a state as well, but neither of those, so it is not mistaken for a return.
     */
    public static function fromText(string $text): ?self
    {
        $text = trim($text);

        if (! str_contains($text, '?')) {
            return null;
        }

        $query = explode('#', substr($text, (int) strpos($text, '?') + 1), 2)[0];

        parse_str($query, $values);

        $state = self::text($values['state'] ?? null);
        $code = self::text($values['code'] ?? null);
        $error = self::text($values['error'] ?? null);

        if ($state === null || ($code === null && $error === null)) {
            return null;
        }

        return new self($state, $code, $error);
    }

    /**
     * Read a value that must be non-empty text, so that a repeated parameter sent as a list is treated as absent.
     */
    private static function text(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? $value : null;
    }
}
