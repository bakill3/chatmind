-- 007: full-text index over messages for memory search.
ALTER TABLE messages ADD FULLTEXT INDEX ft_messages_body (body)
