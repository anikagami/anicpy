<?php

namespace App\Integrations;

use Illuminate\Http\Client\Response;

/**
 * Reads how long a provider asks to wait before a request is repeated.
 *
 * Every provider that limits the rate of requests says so with the same header, so the reading is shared and each
 * provider keeps only what it does with the delay.
 */
final class RetryAfter
{
    /**
     * Get how many seconds a response asks to wait, from its Retry-After header as a number of seconds or an HTTP date.
     *
     * @param  int  $default  Seconds to wait when the response names no usable delay.
     * @return int The seconds, which is PHP_INT_MAX for a number too large to be a wait at all.
     */
    public static function seconds(Response $response, int $default): int
    {
        $header = trim($response->header('Retry-After'));

        if ($header === '') {
            return $default;
        }

        if (ctype_digit($header)) {
            return strlen($header) > 6 ? PHP_INT_MAX : (int) $header;
        }

        $date = strtotime($header);

        return $date === false ? $default : max(0, $date - now()->getTimestamp());
    }
}
