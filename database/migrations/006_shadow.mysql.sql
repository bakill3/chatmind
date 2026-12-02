-- 006: background jobs and Shadow Mode (silent drafts paired with what the user really sent).
-- Do not use semicolons inside comments.
CREATE TABLE jobs (
    id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id     INT UNSIGNED NOT NULL,
    kind        VARCHAR(40) NOT NULL,
    payload     TEXT NOT NULL,
    status      VARCHAR(12) NOT NULL DEFAULT 'queued',
    attempts    INT NOT NULL DEFAULT 0,
    error       TEXT NULL,
    run_after   DATETIME NOT NULL,
    created_at  DATETIME NOT NULL,
    updated_at  DATETIME NOT NULL,
    KEY idx_jobs_ready (status, run_after),
    CONSTRAINT fk_jobs_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE shadow_drafts (
    id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    conversation_id INT UNSIGNED NOT NULL,
    trigger_id      BIGINT UNSIGNED NOT NULL,
    draft           TEXT NOT NULL,
    candidates_json MEDIUMTEXT NULL,
    model           VARCHAR(120) NOT NULL,
    real_id         BIGINT UNSIGNED NULL,
    real_reply      TEXT NULL,
    p_draft         DOUBLE NULL,
    p_real          DOUBLE NULL,
    created_at      DATETIME NOT NULL,
    matched_at      DATETIME NULL,
    UNIQUE KEY idx_shadow_trigger (trigger_id),
    KEY idx_shadow_conv (conversation_id, matched_at),
    CONSTRAINT fk_shadow_conv FOREIGN KEY (conversation_id) REFERENCES conversations(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
ALTER TABLE users ADD COLUMN shadow_mode TINYINT NOT NULL DEFAULT 1;
ALTER TABLE conversations ADD COLUMN ai_policy VARCHAR(12) NOT NULL DEFAULT 'default'
