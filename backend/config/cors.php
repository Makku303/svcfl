<?php

return [
    'paths' => ['api/*'],
    'allowed_origins' => [env('FRONTEND_URL', 'http://localhost:5173')],
    'allowed_methods' => ['*'],
    'allowed_headers' => ['*'],
    // Sanctum stateful mode (B1-T2): the SPA authenticates with the
    // session cookie, so credentialed CORS responses are required —
    // without this the browser blocks responses to credentialed
    // requests and axios surfaces a network error.
    'supports_credentials' => true,
];
