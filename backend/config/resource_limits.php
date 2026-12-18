<?php

declare(strict_types=1);

return [
    'library' => 5000,
    'lists' => 100,
    'memberships' => 20000,
    'boards' => 50,
    'covers' => 50,
    'custom_covers' => 20,
    'custom_cover_bytes' => 20 * 1024 * 1024,
    'global_cover_bytes' => 64 * 1024 * 1024,
    'global_custom_cover_bytes' => 32 * 1024 * 1024,
    'import' => ['batch_items' => 50, 'outbound_starts' => 4, 'processing_ms' => 8000],
    'rates' => [
        'library_add_user' => ['limit' => 60, 'window' => 60],
        'import_user' => ['limit' => 400, 'window' => 3600],
        'import_user_minute' => ['limit' => 12, 'window' => 60],
        'collection_create_user' => ['limit' => 20, 'window' => 3600],
        'provider_burst' => ['limit' => 6, 'window' => 10, 'shared' => true, 'provider_wide' => true],
        'provider_burst_offset' => ['limit' => 6, 'window' => 10, 'offset' => 5, 'shared' => true, 'provider_wide' => true],
        'provider_minute' => ['limit' => 30, 'window' => 60, 'shared' => true, 'provider_wide' => true],
        'provider_guest_burst' => ['limit' => 3, 'window' => 10, 'shared' => true],
        'provider_guest_offset' => ['limit' => 3, 'window' => 10, 'offset' => 5, 'shared' => true],
        'provider_guest_minute' => ['limit' => 16, 'window' => 60, 'shared' => true],
        'provider_import_burst' => ['limit' => 2, 'window' => 10, 'shared' => true],
        'provider_import_offset' => ['limit' => 2, 'window' => 10, 'offset' => 5, 'shared' => true],
        'provider_import_minute' => ['limit' => 10, 'window' => 60, 'shared' => true],
        'provider_client_burst' => ['limit' => 3, 'window' => 10],
        'provider_client_offset' => ['limit' => 3, 'window' => 10, 'offset' => 5],
        'provider_client_minute' => ['limit' => 12, 'window' => 60],
        'provider_guest_client_burst' => ['limit' => 2, 'window' => 10],
        'provider_guest_client_offset' => ['limit' => 2, 'window' => 10, 'offset' => 5],
        'provider_guest_client_minute' => ['limit' => 8, 'window' => 60],
        'provider_bulk_client_burst' => ['limit' => 1, 'window' => 10],
        'provider_bulk_client_offset' => ['limit' => 1, 'window' => 10, 'offset' => 5],
    ],
];
