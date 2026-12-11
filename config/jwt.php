<?php

return [
    'secret' => env('JWT_SECRET'),
    'issuer' => env('APP_URL', 'http://localhost:8000'),
    'ttl_minutes' => (int) env('JWT_TTL_MINUTES', 60),
];
