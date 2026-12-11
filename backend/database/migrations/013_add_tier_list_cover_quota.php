<?php

declare(strict_types=1);

return [
    <<<'SQL'
ALTER TABLE tier_list_covers
    ADD COLUMN png_bytes INT UNSIGNED GENERATED ALWAYS AS (OCTET_LENGTH(png)) STORED,
    ADD INDEX idx_tier_list_cover_mode_bytes (mode, png_bytes)
SQL,
    <<<'SQL'
CREATE TABLE tier_list_cover_quota (
    id TINYINT UNSIGNED NOT NULL PRIMARY KEY,
    CONSTRAINT chk_tier_list_cover_quota_singleton CHECK (id = 1)
) ENGINE=InnoDB
SQL,
    'INSERT INTO tier_list_cover_quota (id) VALUES (1)',
];
