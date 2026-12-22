-- Holistic Progress Card (development profile): one card per student per exam, prepared by the assigned class teacher.
-- Pages: holistic_assign.php, holistic_cards.php, holistic_card_edit.php, print-holistic.php (see holistic_util.php).
-- Run once. Safe to run again.

CREATE TABLE IF NOT EXISTS holistic_cards (
    id                 SERIAL PRIMARY KEY,
    exam_type          TEXT NOT NULL,                 -- First Term | Half Yearly | Annual
    academic_year      TEXT NOT NULL,                 -- e.g. 2026-2027
    student_id         TEXT NOT NULL,
    class              TEXT,                          -- student's class / category / branch when assigned
    category           TEXT,
    location           TEXT,
    teacher_id         TEXT NOT NULL,                 -- class teacher who prepares the card
    status             TEXT NOT NULL DEFAULT 'Assigned' CHECK (status IN ('Assigned', 'Draft', 'Submitted')),
    ratings            JSONB NOT NULL DEFAULT '{}',   -- item key => 1..4 (Beginner..Advanced)
    section_notes      JSONB NOT NULL DEFAULT '{}',   -- section key => short note
    height_cm          NUMERIC(5,1),
    weight_kg          NUMERIC(5,1),
    overall_remarks    TEXT,
    strengths          TEXT,
    areas_to_improve   TEXT,
    parent_suggestions TEXT,
    assigned_by        TEXT,
    assigned_on        TIMESTAMP NOT NULL DEFAULT NOW(),
    updated_by         TEXT,
    updated_on         TIMESTAMP,
    submitted_on       TIMESTAMP,
    unlocked_by        TEXT,
    unlocked_on        TIMESTAMP,
    unlock_count       INTEGER NOT NULL DEFAULT 0,
    UNIQUE (exam_type, academic_year, student_id)
);
-- Admin bulk lock (holistic_cards.php)
ALTER TABLE holistic_cards ADD COLUMN IF NOT EXISTS locked_by TEXT, ADD COLUMN IF NOT EXISTS locked_on TIMESTAMP;
CREATE INDEX IF NOT EXISTS holistic_cards_teacher ON holistic_cards (teacher_id, academic_year, exam_type);

-- Assigning and printing are for Admin (open them to more roles from the Access Panel if needed).
-- The worklist and the card form are open to everyone; each teacher only sees the cards assigned to them.
INSERT INTO pages (page_name) VALUES ('holistic_assign.php'), ('print-holistic.php') ON CONFLICT (page_name) DO NOTHING;
INSERT INTO page_roles (page_id, role_id, has_access)
SELECT p.id, r.id, true FROM pages p, roles r
WHERE p.page_name IN ('holistic_assign.php', 'print-holistic.php') AND r.role_name = 'Admin'
ON CONFLICT (page_id, role_id) DO UPDATE SET has_access = true;

-- Reassigning cards to another class teacher (holistic_cards.php > Reassign): Admin by default.
-- Offline Manager can print (they can already view every card, read only).
INSERT INTO pages (page_name) VALUES ('holistic_reassign.php') ON CONFLICT (page_name) DO NOTHING;
INSERT INTO page_roles (page_id, role_id, has_access)
SELECT p.id, r.id, true FROM pages p, roles r
WHERE (p.page_name = 'holistic_reassign.php' AND r.role_name = 'Admin')
   OR (p.page_name = 'print-holistic.php' AND r.role_name = 'Offline Manager')
ON CONFLICT (page_id, role_id) DO UPDATE SET has_access = true;
