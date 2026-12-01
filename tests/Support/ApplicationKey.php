<?php

namespace Tests\Support;

use Illuminate\Support\Facades\Crypt;

/**
 * Simulates losing the application key: whatever was encrypted before can no longer be decrypted.
 */
class ApplicationKey
{
    /**
     * Replace the application key with a different one, as a restored backup or a new installation would have.
     */
    public static function lose(): void
    {
        config()->set('app.key', 'base64:'.base64_encode(random_bytes(32)));

        app()->forgetInstance('encrypter');
        Crypt::clearResolvedInstance('encrypter');
    }
}
