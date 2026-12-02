-- 005: evaluation lab. Benchmark runs, their cases and blind human judgments.
-- Everything cascades from the user and the conversation, so deleting either removes it.
-- Do not use semicolons inside comments.
CREATE TABLE eval_runs (
    id           INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    user_id      INT UNSIGNED NOT NULL,
    dataset      VARCHAR(120) NOT NULL,
    variant      VARCHAR(60)  NOT NULL,
    model        VARCHAR(120) NOT NULL,
    config_json  TEXT         NOT NULL,
    summary_json MEDIUMTEXT   NULL,
    created_at   DATETIME     NOT NULL,
    KEY idx_eval_runs_user (user_id, id),
    CONSTRAINT fk_eval_runs_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE eval_cases (
    id              INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    run_id          INT UNSIGNED NOT NULL,
    conversation_id INT UNSIGNED NOT NULL,
    message_id      INT UNSIGNED NOT NULL,
    track           VARCHAR(10)  NOT NULL,
    stratum         VARCHAR(10)  NOT NULL,
    them            TEXT         NOT NULL,
    real_reply      TEXT         NOT NULL,
    draft           TEXT         NOT NULL,
    context_json    MEDIUMTEXT   NOT NULL,
    metrics_json    TEXT         NOT NULL,
    KEY idx_eval_cases_run (run_id),
    CONSTRAINT fk_eval_cases_run FOREIGN KEY (run_id) REFERENCES eval_runs(id) ON DELETE CASCADE,
    CONSTRAINT fk_eval_cases_conversation FOREIGN KEY (conversation_id) REFERENCES conversations(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE eval_judgments (
    id         INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    case_id    INT UNSIGNED NOT NULL,
    choice     VARCHAR(10)  NOT NULL,
    correct    TINYINT      NULL,
    created_at DATETIME     NOT NULL,
    UNIQUE KEY idx_eval_judgments_case (case_id),
    CONSTRAINT fk_eval_judgments_case FOREIGN KEY (case_id) REFERENCES eval_cases(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
