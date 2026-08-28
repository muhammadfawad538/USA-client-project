<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Admin URL prefix
    |--------------------------------------------------------------------------
    |
    | The admin panel is deliberately mounted on an obscure path rather than
    | /admin. This value must be read through config() and never through env()
    | directly: once `php artisan config:cache` has run, Laravel stops loading
    | the .env file, so any env() call outside this directory returns null. The
    | panel would then mount on the wrong path and the guest redirect would
    | point nowhere.
    |
    */

    'prefix' => env('ADMIN_PREFIX', 'node-x97-gateway'),

];
