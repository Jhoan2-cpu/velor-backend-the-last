<?php

return [
    'issuer' => env('JWT_ISSUER', env('APP_URL', 'http://localhost:8001')),
    'secret' => env('JWT_SECRET', env('APP_KEY')),
    'access_ttl' => (int) env('JWT_ACCESS_TTL', 900),
    'refresh_ttl' => (int) env('JWT_REFRESH_TTL', 2_592_000),
    'google_oauth_state_ttl' => (int) env('JWT_GOOGLE_STATE_TTL', 600),
    'frontend_url' => env('FRONTEND_URL', 'http://localhost:5173'),
    'google' => [
        'client_id' => env('GOOGLE_CLIENT_ID'),
        'client_secret' => env('GOOGLE_CLIENT_SECRET'),
        'redirect_uri' => env('GOOGLE_REDIRECT_URI', env('APP_URL', 'http://localhost:8001').'/api/v1/auth/google/callback'),
    ],
];
