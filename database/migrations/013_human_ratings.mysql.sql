-- 013: human ratings beyond "which one is real". After each blind pick the user can say
-- whether they would send the draft and what is wrong with it. Head-to-head duels compare
-- two runs' drafts for the same message.
ALTER TABLE eval_judgments ADD COLUMN sendable VARCHAR(10) NULL, ADD COLUMN issues VARCHAR(255) NULL;
CREATE TABLE eval_duels (
    id         INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    case_a     INT UNSIGNED NOT NULL,
    case_b     INT UNSIGNED NOT NULL,
    winner     VARCHAR(4) NOT NULL,
    created_at DATETIME NOT NULL,
    UNIQUE KEY uq_eval_duels (case_a, case_b),
    CONSTRAINT fk_eval_duels_a FOREIGN KEY (case_a) REFERENCES eval_cases(id) ON DELETE CASCADE,
    CONSTRAINT fk_eval_duels_b FOREIGN KEY (case_b) REFERENCES eval_cases(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
