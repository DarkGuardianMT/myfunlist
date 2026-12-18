<?php

declare(strict_types=1);

return [
    <<<'SQL'
CREATE TABLE pending_signups (
    email VARCHAR(254) CHARACTER SET ascii COLLATE ascii_general_ci NOT NULL PRIMARY KEY,
    token_digest BINARY(32) NULL,
    expires_at DATETIME(6) NOT NULL,
    UNIQUE KEY uq_pending_signup_token (token_digest),
    INDEX idx_pending_signup_expiry (expires_at)
) ENGINE=InnoDB
SQL,
];
