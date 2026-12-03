-- 008: speech-to-text for voice notes. NULL = not transcribed yet, empty = nothing usable.
ALTER TABLE messages ADD COLUMN transcript TEXT NULL;
ALTER TABLE messages DROP INDEX ft_messages_body;
ALTER TABLE messages ADD FULLTEXT INDEX ft_messages_body (body, transcript)
