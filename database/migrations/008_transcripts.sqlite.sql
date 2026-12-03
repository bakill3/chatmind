-- 008: speech-to-text for voice notes. NULL = not transcribed yet, empty = nothing usable.
ALTER TABLE messages ADD COLUMN transcript TEXT
