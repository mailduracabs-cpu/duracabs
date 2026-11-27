<?php

return [
    'enabled' => (bool) env('CUSTOMER_KYC_ENABLED', false),
    'digital' => (bool) env('CUSTOMER_KYC_DIGITAL_ENABLED', false),
    'return_url' => env('CUSTOMER_KYC_RETURN_URL'),
    'licence_issuers' => array_values(array_filter(array_map('trim', explode(',', (string)
        env('CUSTOMER_KYC_LICENCE_ISSUERS', 'in.gov.morth'))))),
    'photo_converter' => env('CUSTOMER_PHOTO_CONVERTER', '/usr/bin/convert'),
];
