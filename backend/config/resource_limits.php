<?php

declare(strict_types=1);

return [
    'library' => 5000,
    'lists' => 100,
    'memberships' => 20000,
    'boards' => 50,
    'covers' => 50,
    'import' => ['batch_items' => 50, 'outbound_starts' => 4, 'processing_ms' => 8000],
    'rates' => [
        'library_add_user' => ['limit' => 60, 'window' => 60],
        'import_user' => ['limit' => 40, 'window' => 3600],
        'collection_create_user' => ['limit' => 20, 'window' => 3600],
        'provider_burst' => ['limit' => 6, 'window' => 10],
        'provider_burst_offset' => ['limit' => 6, 'window' => 10, 'offset' => 5],
        'provider_minute' => ['limit' => 30, 'window' => 60],
        'provider_background_burst' => ['limit' => 4, 'window' => 10],
        'provider_background_offset' => ['limit' => 4, 'window' => 10, 'offset' => 5],
        'provider_background_minute' => ['limit' => 24, 'window' => 60],
        'provider_import' => ['limit' => 10, 'window' => 60],
        'provider_write_user_minute' => ['limit' => 12, 'window' => 60],
        'provider_write_user_hour' => ['limit' => 120, 'window' => 3600],
    ],
];
