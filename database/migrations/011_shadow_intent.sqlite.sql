-- 011: Shadow Mode tells style failures apart from different intent. A draft that says
-- something else than the user's real reply is not a style miss and is scored apart.
ALTER TABLE shadow_drafts ADD COLUMN intent_same INTEGER;
ALTER TABLE shadow_drafts ADD COLUMN intent_score REAL;
