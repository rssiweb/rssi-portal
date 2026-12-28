-- Away months: which fees stay due in an away month (run after student_away_months.sql).
-- keep_due: JSON list of fees kept due, e.g. ["fs:Miscellaneous", "ssf:Transport"] ("fs:" = fee structure, "ssf:" = student-specific fee).
-- Everything else of the month is waived; the monthly fee always is. NULL = marked before this column existed
-- (then other structured fees were waived and student-specific fees stayed due).
ALTER TABLE student_away_months ADD COLUMN IF NOT EXISTS keep_due JSONB;
