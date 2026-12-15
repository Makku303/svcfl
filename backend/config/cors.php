<?php

return [
    // sanctum/csrf-cookie must be included: the SPA primes its
    // XSRF-TOKEN cookie there before login, and without CORS headers
    // on that path the browser blocks the credentialed response and
    // axios surfaces a network error ("Could not reach the server").
    'paths' => ['api/*', 'sanctum/csrf-cookie'],
    // Both spellings of the Vite dev origin: the SPA may be opened via
    // http://localhost:5173 or http://127.0.0.1:5173, and credentialed
    // CORS requires an exact origin match.
    'allowed_origins' => array_filter([
        env('FRONTEND_URL', 'http://localhost:5173'),
        'http://localhost:5173',
        'http://127.0.0.1:5173',
    ]),
    'allowed_methods' => ['*'],
    'allowed_headers' => ['*'],
    // Sanctum stateful mode (B1-T2): the SPA authenticates with the
    // session cookie, so credentialed CORS responses are required —
    // without this the browser blocks responses to credentialed
    // requests and axios surfaces a network error.
    'supports_credentials' => true,
];
