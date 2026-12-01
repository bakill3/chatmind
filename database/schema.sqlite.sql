-- ChatMind schema (SQLite). Applied automatically on first run.
-- Keep in sync with schema.mysql.sql. Do not use semicolons inside comments.

CREATE TABLE users (
    id            INTEGER PRIMARY KEY AUTOINCREMENT,
    name          TEXT    NOT NULL,
    email         TEXT    NOT NULL UNIQUE COLLATE NOCASE,
    password_hash TEXT    NOT NULL,
    locale        TEXT    NOT NULL DEFAULT 'en',
    llm_model     TEXT,
    created_at    TEXT    NOT NULL
);

CREATE TABLE conversations (
    id                 INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id            INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    title              TEXT    NOT NULL,
    source             TEXT    NOT NULL DEFAULT 'whatsapp',
    folder             TEXT    NOT NULL DEFAULT 'other',
    me                 TEXT,
    participants_json  TEXT    NOT NULL DEFAULT '[]',
    message_count      INTEGER NOT NULL DEFAULT 0,
    first_at           TEXT,
    last_at            TEXT,
    stats_json         TEXT,
    profile_json       TEXT,
    profile_updated_at TEXT,
    created_at         TEXT    NOT NULL
);
CREATE INDEX idx_conversations_user ON conversations(user_id, last_at);

CREATE TABLE messages (
    id              INTEGER PRIMARY KEY AUTOINCREMENT,
    conversation_id INTEGER NOT NULL REFERENCES conversations(id) ON DELETE CASCADE,
    sender          TEXT    NOT NULL,
    body            TEXT    NOT NULL,
    kind            TEXT    NOT NULL DEFAULT 'text',
    sent_at         TEXT
);
CREATE INDEX idx_messages_conversation ON messages(conversation_id, id);

CREATE TABLE replies (
    id              INTEGER PRIMARY KEY AUTOINCREMENT,
    conversation_id INTEGER NOT NULL REFERENCES conversations(id) ON DELETE CASCADE,
    incoming        TEXT    NOT NULL,
    reply           TEXT    NOT NULL,
    status          TEXT    NOT NULL DEFAULT 'approved',
    tone            TEXT,
    model           TEXT,
    created_at      TEXT    NOT NULL
);
CREATE INDEX idx_replies_conversation ON replies(conversation_id, status);

CREATE TABLE login_attempts (
    id         INTEGER PRIMARY KEY AUTOINCREMENT,
    ip         TEXT NOT NULL,
    created_at TEXT NOT NULL
);
CREATE INDEX idx_login_attempts_ip ON login_attempts(ip, created_at)
