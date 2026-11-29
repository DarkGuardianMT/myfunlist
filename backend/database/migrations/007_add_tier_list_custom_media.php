<?php

declare(strict_types=1);

return [
    <<<'SQL'
ALTER TABLE tier_list_items
    DROP FOREIGN KEY fk_tier_list_items_media,
    DROP PRIMARY KEY,
    MODIFY media_id BIGINT UNSIGNED NULL,
    ADD COLUMN custom_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NULL,
    ADD COLUMN custom_type ENUM('movie', 'tv', 'book', 'game') CHARACTER SET ascii COLLATE ascii_bin NULL,
    ADD COLUMN custom_title VARCHAR(200) NULL,
    ADD COLUMN custom_year SMALLINT UNSIGNED NULL,
    ADD COLUMN custom_artwork VARCHAR(2048) CHARACTER SET ascii COLLATE ascii_bin NULL,
    ADD PRIMARY KEY (list_id, tier_key, position),
    DROP INDEX uq_tier_list_item_position,
    ADD UNIQUE KEY uq_tier_list_catalogue_media (list_id, media_id),
    ADD UNIQUE KEY uq_tier_list_custom_media (list_id, custom_id),
    ADD CONSTRAINT fk_tier_list_catalogue_media FOREIGN KEY (media_id) REFERENCES media (id),
    ADD CONSTRAINT chk_tier_list_item_media CHECK (
        (media_id IS NOT NULL AND custom_id IS NULL AND custom_type IS NULL AND custom_title IS NULL
            AND custom_year IS NULL AND custom_artwork IS NULL)
        OR (media_id IS NULL AND custom_id IS NOT NULL AND custom_type IS NOT NULL AND custom_title IS NOT NULL
            AND (custom_year IS NULL OR custom_year BETWEEN 1 AND 9999))
    )
SQL,
];
