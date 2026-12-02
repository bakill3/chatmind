-- 002: live sync (WhatsApp bridge) and cross-conversation profile.
-- Do not use semicolons inside comments.
ALTER TABLE conversations ADD COLUMN external_id VARCHAR(191) NULL, ADD COLUMN stats_stale TINYINT NOT NULL DEFAULT 0;
ALTER TABLE messages ADD COLUMN external_id VARCHAR(191) NULL;
CREATE UNIQUE INDEX idx_conversations_external ON conversations(user_id, source, external_id);
CREATE UNIQUE INDEX idx_messages_external ON messages(conversation_id, external_id);
CREATE INDEX idx_messages_time ON messages(conversation_id, sent_at, id);
ALTER TABLE users ADD COLUMN profile_json LONGTEXT NULL, ADD COLUMN persona_json LONGTEXT NULL;

CREATE TABLE connections (
    id           INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    user_id      INT UNSIGNED NOT NULL,
    provider     VARCHAR(20)  NOT NULL,
    status       VARCHAR(20)  NOT NULL DEFAULT 'pending',
    qr           TEXT         NULL,
    account_name VARCHAR(255) NULL,
    account_id   VARCHAR(191) NULL,
    progress     INT          NULL,
    error        VARCHAR(255) NULL,
    last_sync_at DATETIME     NULL,
    created_at   DATETIME     NOT NULL,
    updated_at   DATETIME     NOT NULL,
    UNIQUE KEY idx_connections_user (user_id, provider),
    CONSTRAINT fk_connections_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
