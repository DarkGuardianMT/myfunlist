<?php

declare(strict_types=1);

return [
    <<<'SQL'
CREATE TABLE tier_list_covers (
    list_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
    cover_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL UNIQUE,
    mode ENUM('automatic', 'custom') NOT NULL,
    revision INT UNSIGNED NOT NULL,
    content_hash BINARY(32) NOT NULL,
    sources SET('tmdb', 'rawg') CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    png MEDIUMBLOB NOT NULL,
    CONSTRAINT fk_tier_list_covers_board FOREIGN KEY (list_id) REFERENCES tier_lists (id) ON DELETE CASCADE,
    CONSTRAINT chk_tier_list_covers_revision CHECK (revision > 0),
    CONSTRAINT chk_tier_list_covers_size CHECK (OCTET_LENGTH(png) BETWEEN 1 AND 1048576)
) ENGINE=InnoDB
SQL,
];
