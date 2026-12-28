-- Months a student was away (left without notice and came back later, or joined the session late).
-- An away month has no monthly fee (and no other structured monthly fee), is not counted in the payment score,
-- and needs no concession. Old dues from before stay and carry forward as usual.
-- admission_to: set on the away row of the month the admission fee is charged (April or the admission month)
--               when that admission fee is moved to the first month back; NULL = the admission fee stays in that month.
-- undo_data:    filled when the concession clean-up turned waiver concessions into an away month (to put them back).
CREATE TABLE IF NOT EXISTS student_away_months (
    id           SERIAL PRIMARY KEY,
    student_id   TEXT NOT NULL,
    ym           CHAR(7) NOT NULL,            -- 'YYYY-MM'
    admission_to CHAR(7),
    reason       TEXT,
    source       TEXT NOT NULL DEFAULT 'manual',   -- 'manual' or 'cleanup'
    undo_data    JSONB,
    created_by   TEXT,
    created_at   TIMESTAMP NOT NULL DEFAULT NOW(),
    removed_by   TEXT,
    removed_at   TIMESTAMP
);
CREATE UNIQUE INDEX IF NOT EXISTS student_away_months_one ON student_away_months (student_id, ym) WHERE removed_at IS NULL;
CREATE INDEX IF NOT EXISTS student_away_months_student ON student_away_months (student_id);
