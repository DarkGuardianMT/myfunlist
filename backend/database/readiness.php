<?php

declare(strict_types=1);

// Zet per migratie de vereiste objecten van dit schema vast. Werk controles bij als een volgende migratie ze vervangt.
return [
    '001_create_core_schema' => [
        'columns' => ['users.email', 'users.password_hash', 'media.source_id', 'user_media.media_id', 'user_media.rating'],
        'objects' => ['users.uq_users_email', 'media.uq_media_external_identity', 'user_media.fk_user_media_user'],
    ],
    '002_add_user_display_name' => ['columns' => ['users.display_name']],
    '003_create_custom_lists' => [
        'columns' => ['lists.user_id', 'lists.title', 'list_items.list_id', 'list_items.user_media_id'],
    ],
    '004_create_rate_limit_counters' => ['columns' => ['rate_limit_counters.subject_hash', 'rate_limit_counters.request_count']],
    '005_create_open_library_state' => ['columns' => ['open_library_state.state_json']],
    '006_create_tier_lists' => [
        'columns' => ['tier_lists.revision', 'tier_list_tiers.position', 'tier_list_items.position'],
        'objects' => ['tier_list_tiers.fk_tier_list_tiers_list', 'tier_list_items.fk_tier_list_items_tier'],
    ],
    '007_add_tier_list_custom_media' => [
        'columns' => ['tier_list_items.custom_id', 'tier_list_items.custom_type', 'tier_list_items.custom_title',
            'tier_list_items.custom_year', 'tier_list_items.custom_artwork'],
        'objects' => ['tier_list_items.uq_tier_list_catalogue_media', 'tier_list_items.chk_tier_list_item_media'],
    ],
    '008_add_list_sharing' => [
        'columns' => ['lists.visibility', 'lists.share_token', 'tier_lists.visibility', 'tier_lists.share_token'],
        'objects' => ['lists.chk_lists_share_token', 'tier_lists.chk_tier_lists_share_token'],
    ],
    '009_add_public_profiles' => [
        'columns' => ['users.username', 'users.biography', 'users.avatar_url', 'users.profile_visibility'],
        'objects' => ['users.chk_users_username', 'users.chk_users_profile_visibility',
            'lists.idx_lists_public_profile', 'tier_lists.idx_tier_lists_public_profile'],
    ],
    '010_add_community_discovery' => [
        'columns' => ['users.profile_published_at', 'users.public_profile_updated_at', 'lists.published_at', 'tier_lists.published_at'],
        'objects' => ['users.idx_users_community', 'lists.idx_lists_community', 'tier_lists.idx_tier_lists_community'],
    ],
    '011_add_tier_list_covers' => [
        'columns' => ['tier_list_covers.list_id', 'tier_list_covers.cover_id', 'tier_list_covers.mode',
            'tier_list_covers.revision', 'tier_list_covers.content_hash', 'tier_list_covers.sources', 'tier_list_covers.png'],
        'objects' => ['tier_list_covers.fk_tier_list_covers_board', 'tier_list_covers.chk_tier_list_covers_size',
            'tier_list_covers.chk_tier_list_covers_revision'],
    ],
    '012_add_user_session_version' => [
        'columns' => ['users.session_version'],
        'unsignedIntegerDefaults' => ['users.session_version' => 1],
    ],
    '013_add_tier_list_cover_quota' => [
        'columns' => ['tier_list_covers.png_bytes', 'tier_list_cover_quota.id'],
        'objects' => ['tier_list_covers.idx_tier_list_cover_mode_bytes', 'tier_list_cover_quota.chk_tier_list_cover_quota_singleton'],
        'storedByteLengths' => ['tier_list_covers.png_bytes' => 'png'],
        'coveringIndexes' => [
            'tier_list_covers.idx_tier_list_cover_mode_bytes' => ['mode', 'png_bytes'],
            'tier_list_cover_quota.PRIMARY' => ['id'],
        ],
        'innodbTables' => ['tier_list_covers', 'tier_list_cover_quota'],
        'singletonRows' => ['tier_list_cover_quota'],
    ],
    '014_add_account_recovery' => [
        'columns' => ['users.email_verified_at', 'users.password_reset_at',
            'account_recovery_tokens.digest', 'account_recovery_tokens.email_digest',
            'account_recovery_tokens.session_version', 'account_recovery_tokens.purpose', 'account_recovery_tokens.expires_at',
            'account_mail_queue.requested_email', 'account_mail_queue.purpose', 'account_mail_queue.session_version',
            'account_mail_queue.queued_at', 'account_mail_queue.available_at', 'account_mail_queue.expires_at'],
        'objects' => ['account_recovery_tokens.fk_recovery_token_owner', 'account_mail_queue.fk_account_mail_owner',
            'account_mail_queue.chk_account_mail_queue_fields'],
        'coveringIndexes' => [
            'account_recovery_tokens.PRIMARY' => ['digest'],
            'account_recovery_tokens.idx_recovery_token_owner' => ['user_id', 'purpose'],
            'account_recovery_tokens.idx_recovery_token_expiry' => ['expires_at'],
            'account_mail_queue.idx_account_mail_queue_expiry' => ['expires_at'],
        ],
        'innodbTables' => ['account_mail_queue', 'account_recovery_tokens'],
    ],
    '015_create_pending_signups' => [
        'columns' => ['pending_signups.email', 'pending_signups.token_digest', 'pending_signups.expires_at'],
        'coveringIndexes' => ['pending_signups.idx_pending_signup_expiry' => ['expires_at']],
        'uniqueIndexes' => [
            'pending_signups.PRIMARY' => ['email'],
            'pending_signups.uq_pending_signup_token' => ['token_digest'],
        ],
        'innodbTables' => ['pending_signups'],
    ],
];
