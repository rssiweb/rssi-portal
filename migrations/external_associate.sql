-- External Associate: name of the associate's own organisation (hrms.php, Job Type = External Associate).
-- Safe to run more than once.
ALTER TABLE rssimyaccount_members ADD COLUMN IF NOT EXISTS external_organisation TEXT;
