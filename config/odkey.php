<?php

return [
    /* The odkey relay. Every iPhone linked to this app talks to the same one. */
    'relay_url' => env('ODKEY_RELAY_URL', 'https://relay.odkey.dev'),

    /*
     * This app's identity on the relay, made by `php artisan odkey:install`. One per app, the same for
     * every user: it only proves the requests come from this app. Approvals are signed by each person's
     * iPhone and checked here with the public key stored for that person.
     */
    'service' => [
        'id' => env('ODKEY_SERVICE_ID'),
        'name' => env('ODKEY_SERVICE_NAME', env('APP_NAME', 'Laravel')),
        /* Base64 of the PEM private key (P-256). Keep it out of the repository. */
        'key' => env('ODKEY_SERVICE_KEY'),
    ],

    /* Secret that turns a user id into the opaque subject the relay sees. Defaults to APP_KEY. */
    'subject_secret' => env('ODKEY_SUBJECT_SECRET'),

    /* Seconds a link QR stays valid (the relay accepts up to 300). */
    'link_ttl' => 300,

    /* Seconds the person has to answer on the iPhone (the relay keeps a request up to 60). */
    'request_ttl' => 60,

    /* Defaults for approvals: 'once' (one use) or 'window' (the action, for a while), and for how long. */
    'policy' => 'once',
    'ttl' => 300,

    /*
     * Adding another iPhone, or linking again after the last one was removed, asks an iPhone already
     * linked. Without one, the first link is on trust: show it only right after a fresh sign-in.
     */
    'require_approval_to_add_device' => true,

    'routes' => [
        'enabled' => true,
        'prefix' => 'odkey',
        'middleware' => ['web', 'auth'],
    ],

    'cache_store' => null,
];
