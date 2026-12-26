-- Give every student without a Scode a new random one (16 hex characters, same format as the Generate button in
-- Admission Admin). The Scode is used by the QR code on the Holistic Progress Card (verify.php).
-- Safe to run more than once: students who already have a Scode are not changed.
UPDATE rssimyprofile_student
SET scode = substr(md5(gen_random_uuid()::text || student_id || clock_timestamp()::text), 1, 16)
WHERE COALESCE(TRIM(scode), '') = '';

-- Check: should return no rows (no two students with the same Scode).
SELECT scode, COUNT(*) FROM rssimyprofile_student WHERE COALESCE(scode, '') <> '' GROUP BY scode HAVING COUNT(*) > 1;
