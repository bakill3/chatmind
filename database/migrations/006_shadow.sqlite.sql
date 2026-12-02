-- 006: background jobs and Shadow Mode (silent drafts paired with what the user really sent).
-- Do not use semicolons inside comments.
CREATE TABLE jobs (
    id          INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id     INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    kind        TEXT    NOT NULL,
    payload     TEXT    NOT NULL,
    status      TEXT    NOT NULL DEFAULT 'queued',
    attempts    INTEGER NOT NULL DEFAULT 0,
    error       TEXT,
    run_after   TEXT    NOT NULL,
    created_at  TEXT    NOT NULL,
    updated_at  TEXT    NOT NULL
);
CREATE INDEX idx_jobs_ready ON jobs(status, run_after);
CREATE TABLE shadow_drafts (
    id              INTEGER PRIMARY KEY AUTOINCREMENT,
    conversation_id INTEGER NOT NULL REFERENCES conversations(id) ON DELETE CASCADE,
    trigger_id      INTEGER NOT NULL,
    draft           TEXT    NOT NULL,
    candidates_json TEXT,
    model           TEXT    NOT NULL,
    real_id         INTEGER,
    real_reply      TEXT,
    p_draft         REAL,
    p_real          REAL,
    created_at      TEXT    NOT NULL,
    matched_at      TEXT
);
CREATE UNIQUE INDEX idx_shadow_trigger ON shadow_drafts(trigger_id);
CREATE INDEX idx_shadow_conv ON shadow_drafts(conversation_id, matched_at);
ALTER TABLE users ADD COLUMN shadow_mode INTEGER NOT NULL DEFAULT 1;
ALTER TABLE conversations ADD COLUMN ai_policy TEXT NOT NULL DEFAULT 'default'
