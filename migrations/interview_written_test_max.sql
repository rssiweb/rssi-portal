-- Full marks of the written test (RTET) with the technical interview, so marks show as "18 / 25 · 72%".
-- In RTET each correct answer is 1 mark, so the full marks are the number of questions in the attempt;
-- "Get from RTET" fills both. Older assessments without it work out the full marks from the RTET attempt.
ALTER TABLE interview ADD COLUMN IF NOT EXISTS written_test_max NUMERIC;
