-- Appraisee feedback on the appraisal discussion.
-- Asked on appraisee_response.php after the IPF is released and before the IPF is shown;
-- Admin sees it on ipf-management.php. One row per goal sheet. Run once.
CREATE TABLE IF NOT EXISTS appraisal_discussion_feedback (
    goalsheetid      TEXT PRIMARY KEY,
    associatenumber  TEXT NOT NULL,
    discussion_held  BOOLEAN NOT NULL,
    overall_rating   SMALLINT CHECK (overall_rating BETWEEN 1 AND 5),
    explained        TEXT CHECK (explained IN ('yes', 'partly', 'no')),
    guidance         TEXT CHECK (guidance IN ('yes', 'partly', 'no')),
    heard            TEXT CHECK (heard IN ('yes', 'partly', 'no')),
    comments         TEXT,
    submitted_on     TIMESTAMP NOT NULL DEFAULT NOW()
);
