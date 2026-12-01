<?php

use App\Integrations\Anica\AnicaAuthentication;
use App\Integrations\Anica\AnicaProvider;
use App\Integrations\AniList\AniListAuthentication;
use App\Integrations\AniList\AniListProvider;
use App\Integrations\MyAnimeList\MyAnimeListAuthentication;
use App\Integrations\MyAnimeList\MyAnimeListProvider;

return [

    /*
    |--------------------------------------------------------------------------
    | Providers
    |--------------------------------------------------------------------------
    |
    | Every provider the backup engine can work with, keyed by the identifier
    | stored on connections. Each entry names the class that retrieves the
    | provider's data (implementing MediaProvider) and the class that handles
    | its authentication (implementing AuthenticationProvider).
    |
    */

    'providers' => [
        'anica' => [
            'retrieval' => AnicaProvider::class,
            'authentication' => AnicaAuthentication::class,
        ],
        'mal' => [
            'retrieval' => MyAnimeListProvider::class,
            'authentication' => MyAnimeListAuthentication::class,
        ],
        'anilist' => [
            'retrieval' => AniListProvider::class,
            'authentication' => AniListAuthentication::class,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Anica
    |--------------------------------------------------------------------------
    |
    | The two endpoint bases are the only Anica settings that differ between
    | environments. They default to the production Anica, so an installation
    | needs no setting for them. ANICA_ISSUER_URL and ANICA_API_URL override the
    | defaults, to test against another Anica server such as a local one. A
    | blank value counts as not set. The OAuth client ID is a public, pinned
    | constant of the integration (see App\Integrations\Anica\AnicaSettings)
    | and is never configured here.
    |
    | issuer_url: the Anica server's main domain, which hosts the OAuth
    |             endpoints and the device approval page.
    | api_url:    the full versioned REST API base, including the version path.
    |
    */

    'anica' => [
        'issuer_url' => env('ANICA_ISSUER_URL') ?: 'https://anica.jp',
        'api_url' => env('ANICA_API_URL') ?: 'https://api.anica.jp/v1',
    ],

];
