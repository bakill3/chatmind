-- 010: append-only record of account events. No foreign key on purpose: it must
-- survive the account it describes, so a deletion can always be explained later.
CREATE TABLE security_events (
    id          INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id     INTEGER,
    event       TEXT NOT NULL,
    ip          TEXT,
    user_agent  TEXT,
    detail      TEXT,
    created_at  TEXT NOT NULL
);
CREATE INDEX idx_security_events_user ON security_events(user_id, created_at)
