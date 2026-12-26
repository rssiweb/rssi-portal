-- Students taken off an exam on Append Students ("Remove students"), with the reason and any marks they had.
-- Used to trace a removal and add the student back if it was a mistake.
CREATE TABLE IF NOT EXISTS exam_removal_log (
    id            serial PRIMARY KEY,
    exam_id       text NOT NULL,
    student_id    text NOT NULL,
    class         text,
    category      text,
    written_marks numeric,
    viva_marks    numeric,
    reason        text NOT NULL,
    removed_by    text,
    removed_at    timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX IF NOT EXISTS exam_removal_log_exam_idx ON exam_removal_log (exam_id);
CREATE INDEX IF NOT EXISTS exam_removal_log_student_idx ON exam_removal_log (student_id);
