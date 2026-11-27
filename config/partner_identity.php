<?php

/*
 * Which service verifies a Taxi Sathi partner's Aadhaar.
 *   sandbox    = the existing Sandbox.co.in DigiLocker service (config/sandbox_identity.php)
 *   digilocker = DigiLocker directly, with Requester credentials issued through API Setu
 *
 * Switch with PARTNER_AADHAAR_PROVIDER in .env, then run: php artisan optimize:clear
 */
return [
    'provider' => env('PARTNER_AADHAAR_PROVIDER', 'sandbox'),

    'digilocker' => [
        // Client ID / Secret from the DigiLocker partner registration (API Setu auth partners page).
        'client_id' => env('DIGILOCKER_CLIENT_ID', ''),
        'client_secret' => env('DIGILOCKER_CLIENT_SECRET', ''),
        // Must match EXACTLY the callback URL registered with DigiLocker.
        'redirect_uri' => env('DIGILOCKER_REDIRECT_URI', rtrim((string) env('APP_URL', ''), '/').'/api/v1/partner/identity/aadhaar/digilocker/callback'),
        'base_url' => env('DIGILOCKER_BASE_URL', 'https://digilocker.meripehchaan.gov.in'),
        'authorize_path' => env('DIGILOCKER_AUTHORIZE_PATH', '/public/oauth2/1/authorize'),
        'token_path' => env('DIGILOCKER_TOKEN_PATH', '/public/oauth2/1/token'),
        'eaadhaar_path' => env('DIGILOCKER_EAADHAAR_PATH', '/public/oauth2/3/xml/eaadhaar'),
        // Optional extras some partner apps are configured for (e.g. dl_flow=signin). Leave empty if not told otherwise.
        'dl_flow' => env('DIGILOCKER_DL_FLOW', ''),
        'acr' => env('DIGILOCKER_ACR', ''),
    ],
];
