<?php

declare(strict_types=1);

return [
    <<<'SQL'
ALTER TABLE users
    ADD COLUMN username VARCHAR(30) CHARACTER SET ascii COLLATE ascii_general_ci NULL,
    ADD COLUMN biography VARCHAR(500) NULL,
    ADD COLUMN avatar_url VARCHAR(2048) CHARACTER SET ascii COLLATE ascii_bin NULL,
    ADD COLUMN profile_visibility ENUM('private', 'public') CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'private',
    ADD UNIQUE KEY uq_users_username (username),
    ADD CONSTRAINT chk_users_username CHECK (
        username IS NULL OR (CHAR_LENGTH(username) BETWEEN 3 AND 30
            AND username COLLATE ascii_bin NOT REGEXP '[^a-z0-9_]'
            AND username NOT IN ('admin', 'administrator', 'support', 'system', 'myfunlist'))
    ),
    ADD CONSTRAINT chk_users_profile_visibility CHECK (
        profile_visibility = 'private' OR (profile_visibility = 'public' AND username IS NOT NULL)
    )
SQL,
    'ALTER TABLE lists ADD INDEX idx_lists_public_profile (user_id, visibility, id)',
    'ALTER TABLE tier_lists ADD INDEX idx_tier_lists_public_profile (user_id, visibility, id)',
];
