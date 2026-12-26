-- Class teachers by centre, class, group and date range.
-- Used by the Class Teachers page (rssi-member/class_teachers.php) and the Holistic Progress Card.
-- For a report period, the assignment whose dates overlap the period is used; if several overlap,
-- the one with the latest start date wins (then the one for a specific group, then the newest entry).
CREATE TABLE IF NOT EXISTS class_teachers (
    id          serial PRIMARY KEY,
    location_id integer NOT NULL,              -- office_locations.id (student preferredbranch)
    class       text    NOT NULL,              -- school_classes.value (student class)
    category    text,                          -- student group, e.g. LG1; NULL = all groups
    teacher_id  text    NOT NULL,              -- rssimyaccount_members.associatenumber
    valid_from  date    NOT NULL,
    valid_to    date,                          -- NULL = till further notice
    remarks     text,
    is_active   boolean NOT NULL DEFAULT true, -- false = removed (kept for history)
    created_by  text,
    created_at  timestamptz NOT NULL DEFAULT now(),
    updated_by  text,
    updated_at  timestamptz,
    CONSTRAINT class_teachers_dates_check CHECK (valid_to IS NULL OR valid_to >= valid_from)
);
CREATE INDEX IF NOT EXISTS class_teachers_lookup_idx ON class_teachers (location_id, class, valid_from DESC) WHERE is_active;
