-- Year Transition (rssi-member/year_transition.php): move students to their next class for a new session in bulk.
-- Each move adds a student_category_history row from the session start date, exactly like the plan update in
-- Admission Admin, so the fee portal follows it.

-- Which class each class moves to. to_class '' = final class (students leave or are handled individually).
CREATE TABLE IF NOT EXISTS class_progression (
    from_class text PRIMARY KEY,                    -- school_classes.value
    to_class   text NOT NULL DEFAULT '',
    updated_by text,
    updated_at timestamptz NOT NULL DEFAULT now()
);

-- Plan to use when a student's plan has no fee in the new class, remembered per centre for next year.
-- to_plan NULL = leave these students out for now.
CREATE TABLE IF NOT EXISTS plan_transition_map (
    id          serial PRIMARY KEY,
    location_id integer NOT NULL,
    from_class  text NOT NULL,
    from_plan   text NOT NULL,
    to_class    text NOT NULL,
    to_plan     text,
    updated_by  text,
    updated_at  timestamptz NOT NULL DEFAULT now(),
    CONSTRAINT plan_transition_map_key UNIQUE (location_id, from_class, from_plan, to_class)
);

-- Every move made on the page. applied_at = when the student record (class, plan, centre) was updated:
-- straight away if the start date has come, otherwise the first time the portal checks after that date.
CREATE TABLE IF NOT EXISTS year_transition_log (
    id             serial PRIMARY KEY,
    academic_year  text NOT NULL,                  -- the new session, e.g. 2027-2028
    student_id     text NOT NULL,
    location_id    integer,
    from_class     text,
    from_plan      text,
    to_class       text NOT NULL,
    to_plan        text NOT NULL,
    effective_from date NOT NULL,
    history_id     integer,                        -- student_category_history.id
    created_by     text,
    created_at     timestamptz NOT NULL DEFAULT now(),
    applied_at     timestamptz
);
CREATE INDEX IF NOT EXISTS year_transition_log_due_idx ON year_transition_log (effective_from) WHERE applied_at IS NULL;
CREATE INDEX IF NOT EXISTS year_transition_log_student_idx ON year_transition_log (student_id);
