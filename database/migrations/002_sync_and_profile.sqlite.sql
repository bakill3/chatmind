-- 002: live sync (WhatsApp bridge) and cross-conversation profile.
-- Do not use semicolons inside comments.
ALTER TABLE conversations ADD COLUMN external_id TEXT;
ALTER TABLE conversations ADD COLUMN stats_stale INTEGER NOT NULL DEFAULT 0;
ALTER TABLE messages ADD COLUMN external_id TEXT;
CREATE UNIQUE INDEX idx_conversations_external ON conversations(user_id, source, external_id);
CREATE UNIQUE INDEX idx_messages_external ON messages(conversation_id, external_id);
CREATE INDEX idx_messages_time ON messages(conversation_id, sent_at, id);
ALTER TABLE users ADD COLUMN profile_json TEXT;
ALTER TABLE users ADD COLUMN persona_json TEXT;

CREATE TABLE connections (
    id           INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id      INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    provider     TEXT    NOT NULL,
    status       TEXT    NOT NULL DEFAULT 'pending',
    qr           TEXT,
    account_name TEXT,
    account_id   TEXT,
    progress     INTEGER,
    error        TEXT,
    last_sync_at TEXT,
    created_at   TEXT    NOT NULL,
    updated_at   TEXT    NOT NULL
);
CREATE UNIQUE INDEX idx_connections_user ON connections(user_id, provider)
