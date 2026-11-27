<?php

return [
    'url' => env('SELF_DRIVE_LIVEKIT_URL'),
    'key' => env('SELF_DRIVE_LIVEKIT_KEY'),
    'secret' => env('SELF_DRIVE_LIVEKIT_SECRET'),
    'disk' => env('SELF_DRIVE_RECORDINGS_DISK', 's3'),
];
