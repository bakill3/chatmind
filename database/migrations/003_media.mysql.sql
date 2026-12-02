-- 003: synced media files and profile pictures (paths are relative to storage/).
-- Do not use semicolons inside comments.
ALTER TABLE messages ADD COLUMN media_path VARCHAR(255) NULL, ADD COLUMN media_mime VARCHAR(100) NULL, ADD COLUMN media_size BIGINT NULL, ADD COLUMN media_name VARCHAR(255) NULL;
ALTER TABLE conversations ADD COLUMN avatar_path VARCHAR(255) NULL
