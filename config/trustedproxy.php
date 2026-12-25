<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Trusted Proxies
    |--------------------------------------------------------------------------
    |
    | Addresses of the reverse proxies in front of the app, comma separated, or
    | "*" to trust whichever one connects. Only use "*" when the app cannot be
    | reached except through the proxy, as with the Docker Compose setup.
    |
    */

    'proxies' => env('TRUSTED_PROXIES'),

];
