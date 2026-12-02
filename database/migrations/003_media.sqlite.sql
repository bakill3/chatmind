-- 003: synced media files and profile pictures (paths are relative to storage/).
-- Do not use semicolons inside comments.
ALTER TABLE messages ADD COLUMN media_path TEXT;
ALTER TABLE messages ADD COLUMN media_mime TEXT;
ALTER TABLE messages ADD COLUMN media_size INTEGER;
ALTER TABLE messages ADD COLUMN media_name TEXT;
ALTER TABLE conversations ADD COLUMN avatar_path TEXT
