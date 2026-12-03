-- 012: semantic search. One embedding per message (text, transcript or photo
-- description), packed float32, unit length. Deleted messages take theirs along.
CREATE TABLE message_vectors (
    message_id INTEGER PRIMARY KEY REFERENCES messages(id) ON DELETE CASCADE,
    model      TEXT    NOT NULL,
    vec        BLOB    NOT NULL
);
