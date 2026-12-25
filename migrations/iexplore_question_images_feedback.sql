-- iExplore: pictures in questions + candidate feedback after an exam
-- Safe to run more than once.

-- 1. A question can have one picture (Google Drive link)
ALTER TABLE test_questions ADD COLUMN IF NOT EXISTS question_image text;

-- 2. One feedback per exam attempt (the candidate can change it later)
CREATE TABLE IF NOT EXISTS test_exam_feedback (
    id           serial PRIMARY KEY,
    user_exam_id integer NOT NULL UNIQUE,      -- test_user_exams.id (the attempt)
    session_id   text,                         -- test_user_sessions.id
    exam_id      integer NOT NULL,             -- test_exams.id
    user_id      text NOT NULL,                -- test_users.id
    rating       smallint NOT NULL CHECK (rating BETWEEN 1 AND 5),
    difficulty   text CHECK (difficulty IN ('easy', 'right', 'hard')),
    issues       text[] NOT NULL DEFAULT '{}',
    comments     text,
    created_at   timestamp NOT NULL DEFAULT now(),
    updated_at   timestamp NOT NULL DEFAULT now()
);
CREATE INDEX IF NOT EXISTS test_exam_feedback_exam_idx ON test_exam_feedback (exam_id, created_at DESC);
