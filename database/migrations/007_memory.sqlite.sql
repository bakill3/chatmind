-- 007: full-text index over messages for memory search. Contentless, filled
-- incrementally by ChatMind\Chat\Memory (rowid = messages.id).
CREATE VIRTUAL TABLE messages_fts USING fts5(body, content='', tokenize='unicode61 remove_diacritics 2')
