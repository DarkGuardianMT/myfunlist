<?php

declare(strict_types=1);

return [
    <<<'SQL'
ALTER TABLE lists
    ADD COLUMN visibility ENUM('private', 'unlisted', 'public') CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'private',
    ADD COLUMN share_token CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
    ADD UNIQUE KEY uq_lists_share_token (share_token),
    ADD CONSTRAINT chk_lists_share_token CHECK ((visibility = 'private') = (share_token IS NULL))
SQL,
    <<<'SQL'
ALTER TABLE tier_lists
    ADD COLUMN visibility ENUM('private', 'unlisted', 'public') CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'private',
    ADD COLUMN share_token CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
    ADD UNIQUE KEY uq_tier_lists_share_token (share_token),
    ADD CONSTRAINT chk_tier_lists_share_token CHECK ((visibility = 'private') = (share_token IS NULL))
SQL,
];
