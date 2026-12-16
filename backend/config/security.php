<?php

return [
    'mfa_enabled' => (bool) env('MFA_ENABLED', false),
    'require_privileged_mfa' => (bool) env('REQUIRE_PRIVILEGED_MFA', false),
    'frontend_url' => env('FRONTEND_URL', env('APP_URL', 'http://127.0.0.1:5173')),
    'owner_email' => env('OWNER_EMAIL'),
    'owner_name' => env('OWNER_NAME', 'Super Admin'),
    'owner_password' => env('OWNER_PASSWORD'),
];
