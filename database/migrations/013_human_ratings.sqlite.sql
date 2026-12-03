-- 013: human ratings beyond "which one is real". After each blind pick the user can say
-- whether they would send the draft and what is wrong with it. Head-to-head duels compare
-- two runs' drafts for the same message.
ALTER TABLE eval_judgments ADD COLUMN sendable TEXT;
ALTER TABLE eval_judgments ADD COLUMN issues TEXT;
CREATE TABLE eval_duels (
    id         INTEGER PRIMARY KEY AUTOINCREMENT,
    case_a     INTEGER NOT NULL REFERENCES eval_cases(id) ON DELETE CASCADE,
    case_b     INTEGER NOT NULL REFERENCES eval_cases(id) ON DELETE CASCADE,
    winner     TEXT    NOT NULL, -- 'a', 'b' or 'tie' (a = the lower run id)
    created_at TEXT    NOT NULL,
    UNIQUE (case_a, case_b)
);
