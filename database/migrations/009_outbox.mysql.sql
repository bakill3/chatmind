-- 009: messages the user explicitly chose to send from ChatMind. Never retried automatically.
CREATE TABLE outbox (
    id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id         INT UNSIGNED NOT NULL,
    conversation_id INT UNSIGNED NOT NULL,
    body            TEXT NOT NULL,
    status          VARCHAR(16) NOT NULL DEFAULT 'queued',
    error           VARCHAR(500) NULL,
    created_at      DATETIME NOT NULL,
    updated_at      DATETIME NOT NULL,
    INDEX idx_outbox_status (status, user_id),
    CONSTRAINT fk_outbox_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    CONSTRAINT fk_outbox_conv FOREIGN KEY (conversation_id) REFERENCES conversations(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
