<?php

return ['require_privileged_mfa' => env('REQUIRE_PRIVILEGED_MFA', true), 'frontend_url' => env('FRONTEND_URL', env('APP_URL', 'http://127.0.0.1:5173'))];
