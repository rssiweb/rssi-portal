-- Short text about each blog author, shown under their posts. They write it in "My profile".
-- Run once. Safe to run again.
ALTER TABLE blog_users ADD COLUMN IF NOT EXISTS bio TEXT;
