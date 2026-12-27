-- Interviews that don't go ahead as planned (reschedule / incomplete / no-show) and the 6-month wait before applying again.
-- Used by technical_interview.php, hr_interview.php, applicant_profile.php, api/signup.php and the applicant portal. Run once.

-- History of what happened to each interview, shown on the interview pages, the applicant profile and (in plain words) to the candidate
CREATE TABLE IF NOT EXISTS interview_events (
    id                 SERIAL PRIMARY KEY,
    application_number TEXT NOT NULL,
    round              TEXT CHECK (round IS NULL OR round IN ('tech', 'hr')),
    action             TEXT NOT NULL CHECK (action IN ('scheduled', 'rescheduled', 'incomplete', 'closed', 'no_show', 'reopened', 'cooling_waived')),
    side               TEXT CHECK (side IS NULL OR side IN ('ours', 'candidate')),   -- incomplete: whose side the reason was on
    reason             TEXT,                 -- a code from IO_REASONS in util/interview_outcome.php
    note               TEXT,                 -- internal; never shown to the candidate
    old_time           TIMESTAMP,
    new_time           TIMESTAMP,
    created_by         TEXT,
    created_on         TIMESTAMPTZ NOT NULL DEFAULT NOW()
);
CREATE INDEX IF NOT EXISTS interview_events_app_idx ON interview_events (application_number, created_on);

-- Admin can waive the wait for one application (with a reason, kept in interview_events)
ALTER TABLE signup ADD COLUMN IF NOT EXISTS cooling_waived BOOLEAN NOT NULL DEFAULT FALSE;

-- Finding an earlier application by the same person quickly
CREATE INDEX IF NOT EXISTS signup_email_lower_idx ON signup (LOWER(TRIM(email)));
CREATE INDEX IF NOT EXISTS signup_phone10_idx ON signup (RIGHT(REGEXP_REPLACE(COALESCE(telephone::text, ''), '\D', '', 'g'), 10));
CREATE INDEX IF NOT EXISTS signup_status_idx ON signup (application_status);

-- New statuses (signup.application_status is plain text, so nothing else to add):
--   'Technical Interview Incomplete' / 'HR Interview Incomplete'  waiting for a new date
--   'Interview Not Completed'                                      closed, candidate's side; starts the 6-month wait
