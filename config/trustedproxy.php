<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Trusted proxies
    |--------------------------------------------------------------------------
    |
    | Empty by default: the app trusts no proxy and ignores X-Forwarded-* headers.
    | Set TRUSTED_PROXIES only when the app sits behind a proxy that ends HTTPS,
    | for example 127.0.0.1 for a demo tunnel running on this machine
    | (see docs/local-dev.md). Without it, links and assets would be built
    | as http:// and the browser would block them on an https:// page.
    |
    */

    'proxies' => env('TRUSTED_PROXIES'),

];
