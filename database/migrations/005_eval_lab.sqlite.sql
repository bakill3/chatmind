-- 005: evaluation lab. Benchmark runs, their cases and blind human judgments.
-- Everything cascades from the user and the conversation, so deleting either removes it.
-- Do not use semicolons inside comments.
CREATE TABLE eval_runs (
    id           INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id      INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    dataset      TEXT    NOT NULL,
    variant      TEXT    NOT NULL,
    model        TEXT    NOT NULL,
    config_json  TEXT    NOT NULL,
    summary_json TEXT,
    created_at   TEXT    NOT NULL
);
CREATE INDEX idx_eval_runs_user ON eval_runs(user_id, id);
CREATE TABLE eval_cases (
    id              INTEGER PRIMARY KEY AUTOINCREMENT,
    run_id          INTEGER NOT NULL REFERENCES eval_runs(id) ON DELETE CASCADE,
    conversation_id INTEGER NOT NULL REFERENCES conversations(id) ON DELETE CASCADE,
    message_id      INTEGER NOT NULL,
    track           TEXT    NOT NULL,
    stratum         TEXT    NOT NULL,
    them            TEXT    NOT NULL,
    real_reply      TEXT    NOT NULL,
    draft           TEXT    NOT NULL,
    context_json    TEXT    NOT NULL,
    metrics_json    TEXT    NOT NULL
);
CREATE INDEX idx_eval_cases_run ON eval_cases(run_id);
CREATE TABLE eval_judgments (
    id         INTEGER PRIMARY KEY AUTOINCREMENT,
    case_id    INTEGER NOT NULL UNIQUE REFERENCES eval_cases(id) ON DELETE CASCADE,
    choice     TEXT    NOT NULL,
    correct    INTEGER,
    created_at TEXT    NOT NULL
)
