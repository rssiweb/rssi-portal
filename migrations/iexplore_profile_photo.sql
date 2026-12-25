-- iExplore: profile photo uploaded on iExplore (does not change staff or applicant records)
-- Safe to run more than once.
ALTER TABLE test_users ADD COLUMN IF NOT EXISTS photo text;                         -- Google Drive link
ALTER TABLE test_users ADD COLUMN IF NOT EXISTS photo_updated_at timestamp;
ALTER TABLE test_users ADD COLUMN IF NOT EXISTS show_photo boolean NOT NULL DEFAULT true; -- show my uploaded photo to other learners
