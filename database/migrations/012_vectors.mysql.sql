-- 012: semantic search. One embedding per message (text, transcript or photo
-- description), packed float32, unit length. Deleted messages take theirs along.
CREATE TABLE message_vectors (
    message_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
    model      VARCHAR(100) NOT NULL,
    vec        BLOB NOT NULL,
    CONSTRAINT fk_message_vectors_message FOREIGN KEY (message_id) REFERENCES messages(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
