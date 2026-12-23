-- Interview slots: the admin opens slots (interview_slots.php), applicants pick 3 of them
-- (rssi.in/signup and the applicant portal's Application Form), and the admin sees the picks
-- next to "Schedule Technical Interview" on applicant_profile.php. Run once.

CREATE TABLE IF NOT EXISTS interview_slots (
    id          SERIAL PRIMARY KEY,
    slot_start  TIMESTAMP NOT NULL,                  -- India time, like tech_interview_schedule
    slot_end    TIMESTAMP NOT NULL,
    branch      INTEGER,                             -- office_locations.id; NULL = every branch
    is_open     BOOLEAN NOT NULL DEFAULT TRUE,       -- closed slots are hidden from applicants
    created_by  TEXT,
    created_on  TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    CHECK (slot_end > slot_start)
);
CREATE UNIQUE INDEX IF NOT EXISTS interview_slots_unique ON interview_slots (slot_start, COALESCE(branch, 0));

-- an applicant's three choices, in order of preference (start/end are copied so they survive a deleted slot)
CREATE TABLE IF NOT EXISTS signup_interview_prefs (
    application_number TEXT NOT NULL,
    rank        SMALLINT NOT NULL CHECK (rank BETWEEN 1 AND 3),
    slot_id     INTEGER REFERENCES interview_slots(id) ON DELETE SET NULL,
    slot_start  TIMESTAMP NOT NULL,
    slot_end    TIMESTAMP NOT NULL,
    updated_on  TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    PRIMARY KEY (application_number, rank)
);
CREATE INDEX IF NOT EXISTS signup_interview_prefs_slot_idx ON signup_interview_prefs (slot_id);

-- Interns can ask for an online interview (outstation students) with a college ID / letter
ALTER TABLE signup ADD COLUMN IF NOT EXISTS interview_mode TEXT;          -- 'In-person' or 'Online'
ALTER TABLE signup ADD COLUMN IF NOT EXISTS college_id_document TEXT;     -- Google Drive link

-- Admin page
INSERT INTO pages (page_name) VALUES ('interview_slots.php') ON CONFLICT (page_name) DO NOTHING;
INSERT INTO page_roles (page_id, role_id, has_access)
SELECT p.id, r.id, true FROM pages p, roles r
WHERE p.page_name = 'interview_slots.php' AND r.role_name = 'Admin'
ON CONFLICT (page_id, role_id) DO UPDATE SET has_access = true;
