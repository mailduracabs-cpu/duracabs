<?php

return [
    // Vendor profile (fleet_transporter_profiles.id) that owns bookings posted from the
    // admin panel. Set TAXI_SATHI_POST_VENDOR_ID in .env; admins can still pick another
    // verified vendor in the Post form.
    'vendor_id' => env('TAXI_SATHI_POST_VENDOR_ID'),
];
