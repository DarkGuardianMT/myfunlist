<?php

declare(strict_types=1);

return [
    "ALTER TABLE users ADD COLUMN profile_published_at DATETIME(6) NULL,
        ADD COLUMN public_profile_updated_at DATETIME(6) NULL,
        ADD INDEX idx_users_community (profile_visibility, profile_published_at, id)",
    "ALTER TABLE lists ADD COLUMN published_at DATETIME(6) NULL,
        ADD INDEX idx_lists_community (visibility, published_at, id)",
    "ALTER TABLE tier_lists ADD COLUMN published_at DATETIME(6) NULL,
        ADD INDEX idx_tier_lists_community (visibility, published_at, id)",
    // Gebruik één migratiemoment omdat eerdere publicatiedatums onbekend zijn.
    'SET @community_baseline = UTC_TIMESTAMP(6)',
    "UPDATE users SET profile_published_at = @community_baseline, public_profile_updated_at = @community_baseline,
        updated_at = updated_at WHERE profile_visibility = 'public'",
    "UPDATE lists SET published_at = @community_baseline, updated_at = updated_at WHERE visibility = 'public'",
    "UPDATE tier_lists SET published_at = @community_baseline, updated_at = updated_at WHERE visibility = 'public'",
];
