-- Paper code for each exam subject (rssi-member/exam_create.php, exam_allotment.php).
-- One exams row is one subject paper, shared by every class in it (e.g. Class 4 + 5 together).
-- Within one exam (exam type + academic year) a paper code can be used only once, across all subjects and classes.
-- Disabled (unlinked) exams don't block a code.

ALTER TABLE exams ADD COLUMN IF NOT EXISTS paper_code text;

CREATE UNIQUE INDEX IF NOT EXISTS exams_paper_code_unique
    ON exams (exam_type, academic_year, lower(btrim(paper_code)))
    WHERE paper_code IS NOT NULL AND btrim(paper_code) <> '' AND estatus IS DISTINCT FROM 'disabled';
