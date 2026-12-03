-- 010: append-only record of account events. No foreign key on purpose: it must
-- survive the account it describes, so a deletion can always be explained later.
CREATE TABLE security_events (
    id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id     INT UNSIGNED NULL,
    event       VARCHAR(40) NOT NULL,
    ip          VARCHAR(64) NULL,
    user_agent  VARCHAR(255) NULL,
    detail      TEXT NULL,
    created_at  DATETIME NOT NULL,
    INDEX idx_security_events_user (user_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
