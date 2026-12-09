<?php

/*
 | The frontend is a static site on a different domain from this API, so the browser needs permission to call it.
 | Set CORS_ALLOWED_ORIGINS in .env to the site's address, comma separated, e.g.
 |   CORS_ALLOWED_ORIGINS=https://app.example.com,https://staging.example.com
 | To allow every depot's subdomain at once, set a regex pattern, comma separated, e.g.
 |   CORS_ALLOWED_ORIGIN_PATTERNS=#^https://[a-z0-9-]+\.dpms\.com\.ng$#
 | The van app on a phone doesn't need any of this; only the app opened in a web browser (Expo web, localhost:8081) does.
 | Requests are authenticated with a bearer token, not cookies, so credentials are not enabled.
 */
return [
    'paths' => ['api/*'],
    'allowed_methods' => ['*'],
    'allowed_origins' => array_values(array_filter(array_map('trim', explode(',', env('CORS_ALLOWED_ORIGINS', 'http://localhost:3000'))))),
    'allowed_origins_patterns' => array_values(array_filter(array_map('trim', explode(',', env('CORS_ALLOWED_ORIGIN_PATTERNS', ''))))),
    'allowed_headers' => ['Authorization', 'Content-Type', 'Accept', 'X-Requested-With', 'X-Store-Id', 'X-Branch-Id', 'X-Warehouse-Id'],
    'exposed_headers' => [],
    'max_age' => 86400,
    'supports_credentials' => false,
];