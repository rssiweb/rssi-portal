-- Marks entry reminders sent from Exam Summary Report (exam_summary_report.php > Remind).
-- One row per reminder: which teacher, which papers it was about, email or WhatsApp, who sent it and when.
CREATE TABLE IF NOT EXISTS exam_marks_reminders (
    id            serial PRIMARY KEY,
    teacher_id    text NOT NULL,              -- rssimyaccount_members.associatenumber
    channel       text NOT NULL CHECK (channel IN ('email', 'whatsapp')),
    exam_type     text,
    academic_year text,
    exam_ids      text[] NOT NULL DEFAULT '{}',
    missing       int,                        -- marks still missing when it was sent
    sent_by       text NOT NULL,
    sent_at       timestamp NOT NULL DEFAULT now()
);
CREATE INDEX IF NOT EXISTS exam_marks_reminders_teacher_idx ON exam_marks_reminders (teacher_id, sent_at DESC);
