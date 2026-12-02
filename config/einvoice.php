<?php

return [

    /*
    |--------------------------------------------------------------------------
    | E-invoice provider
    |--------------------------------------------------------------------------
    |
    | "practice": nothing leaves this server. The IRN is worked out locally (it is a
    | fixed formula) and the QR code says it is a practice document. Use it to try the
    | flow and print layouts. A practice IRN is NOT registered with the government.
    |
    | A real provider (the IRIS IRP sandbox, then production) is added here once the
    | owner has API credentials. Credentials belong in .env, never in the repository.
    |
    */

    'provider' => env('EINVOICE_PROVIDER', 'practice'),

];
