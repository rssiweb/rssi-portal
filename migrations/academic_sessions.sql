-- Academic sessions: start and end date of each school session (e.g. 2027-2028 from 2027-04-01 to 2028-03-31).
-- Set on rssi-member/academic_sessions.php by Admins and Offline Managers.
-- The Holistic Progress Card prints the next session's start date as "New session starts on" (1 April if not set).
CREATE TABLE IF NOT EXISTS academic_sessions (
    academic_year text PRIMARY KEY,                -- 'YYYY-YYYY', same format as exams.academic_year
    starts_on     date NOT NULL,
    ends_on       date NOT NULL,
    remarks       text,
    created_by    text,
    created_at    timestamptz NOT NULL DEFAULT now(),
    updated_by    text,
    updated_at    timestamptz,
    CONSTRAINT academic_sessions_year_check CHECK (academic_year ~ '^\d{4}-\d{4}$'),
    CONSTRAINT academic_sessions_dates_check CHECK (ends_on > starts_on)
);
