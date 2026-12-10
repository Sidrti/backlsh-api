<?php

return [
    'path' => env('FILAMENT_PATH', 'admin'),
    'domain' => env('FILAMENT_DOMAIN'),
    'brand' => env('APP_NAME', 'Laravel'),
    'auth' => [
        'guard' => env('FILAMENT_AUTH_GUARD', 'web'),
    ],
    'admin_user_ids' => preg_split(
        '/\s*,\s*/',
        trim((string) env('FILAMENT_ADMIN_USER_IDS', '')),
        -1,
        PREG_SPLIT_NO_EMPTY,
    ),
    'default_filesystem_disk' => env('FILAMENT_FILESYSTEM_DRIVER', 'public'),
];
