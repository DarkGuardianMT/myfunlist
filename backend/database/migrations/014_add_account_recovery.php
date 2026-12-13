<?php

declare(strict_types=1);

return [
    'ALTER TABLE users ADD COLUMN email_verified_at DATETIME(6) NULL, ADD COLUMN password_reset_at DATETIME(6) NULL',
    <<<'SQL'
CREATE TABLE account_recovery_tokens (
    digest BINARY(32) NOT NULL PRIMARY KEY,
    user_id BIGINT UNSIGNED NOT NULL,
    purpose ENUM('reset', 'verify') NOT NULL,
    email_digest BINARY(32) NOT NULL,
    session_version INT UNSIGNED NOT NULL,
    expires_at DATETIME(6) NOT NULL,
    INDEX idx_recovery_token_owner (user_id, purpose),
    INDEX idx_recovery_token_expiry (expires_at),
    CONSTRAINT fk_recovery_token_owner FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB
SQL,
    <<<'SQL'
CREATE TABLE account_mail_queue (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    purpose ENUM('reset', 'verify', 'notice') NOT NULL,
    requested_email VARCHAR(254) CHARACTER SET ascii COLLATE ascii_general_ci NULL,
    user_id BIGINT UNSIGNED NULL,
    session_version INT UNSIGNED NULL,
    queued_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    available_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    expires_at DATETIME(6) NOT NULL,
    INDEX idx_account_mail_queue_expiry (expires_at),
    CONSTRAINT chk_account_mail_queue_fields CHECK (
        (purpose = 'reset' AND requested_email IS NOT NULL AND user_id IS NULL AND session_version IS NULL)
        OR (purpose = 'verify' AND requested_email IS NULL AND user_id IS NOT NULL AND session_version IS NOT NULL)
        OR (purpose = 'notice' AND requested_email IS NOT NULL AND user_id IS NOT NULL AND session_version IS NULL)
    ),
    CONSTRAINT fk_account_mail_owner FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB
SQL,
];
