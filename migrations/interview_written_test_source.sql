-- Where the written test marks of a technical interview came from:
-- 'rtet' = taken from the completed online RTET (locked on the form), 'manual' = typed in by the panel (offline / paper test).
-- Older assessments stay NULL (unknown). Used by technical_interview.php, hr_interview.php and util/rtet_marks.php.
ALTER TABLE interview ADD COLUMN IF NOT EXISTS written_test_source TEXT;
