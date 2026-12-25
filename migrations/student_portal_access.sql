-- Student portal access rules (rssi-member/student_portal_access.php, app/util/student_portal.php).
-- One row per student-portal page. Pages without a row use the defaults in student_portal.php.
-- Empty arrays mean "everyone"; allow_ids always get in (if the page is on), block_ids never do.

CREATE TABLE IF NOT EXISTS student_portal_access (
    page_key    TEXT PRIMARY KEY,
    enabled     BOOLEAN NOT NULL DEFAULT true,
    statuses    TEXT[] NOT NULL DEFAULT '{}',     -- Active / Inactive
    classes     TEXT[] NOT NULL DEFAULT '{}',
    categories  TEXT[] NOT NULL DEFAULT '{}',     -- plan type (student_category_history.category_type) or profile category
    branches    TEXT[] NOT NULL DEFAULT '{}',     -- office_locations.id
    fee_rule    TEXT NOT NULL DEFAULT 'any' CHECK (fee_rule IN ('any', 'clear')),
    allow_ids   TEXT[] NOT NULL DEFAULT '{}',
    block_ids   TEXT[] NOT NULL DEFAULT '{}',
    message     TEXT,                              -- shown to students who cannot open the page
    updated_by  TEXT,
    updated_on  TIMESTAMPTZ DEFAULT NOW()
);

-- The admin page: Admin only (change it in the Access Panel)
INSERT INTO pages (page_name) VALUES ('student_portal_access.php') ON CONFLICT (page_name) DO NOTHING;
INSERT INTO page_roles (page_id, role_id, has_access)
SELECT p.id, r.id, true FROM pages p, roles r
WHERE p.page_name = 'student_portal_access.php' AND r.role_name = 'Admin'
ON CONFLICT (page_id, role_id) DO UPDATE SET has_access = true;

-- Password reset links for students (many have no email). Admins choose which active associates may create them
-- (rssi-member/student_portal_access.php); those associates use rssi-member/student_password_links.php.
-- Every link is recorded: for whom, by whom, when, until when, and when it was used or cancelled.
CREATE TABLE IF NOT EXISTS student_reset_link_staff (
    associatenumber TEXT PRIMARY KEY,
    added_by        TEXT,
    added_on        TIMESTAMPTZ DEFAULT NOW()
);

CREATE TABLE IF NOT EXISTS student_reset_links (
    id          SERIAL PRIMARY KEY,
    student_id  TEXT NOT NULL,
    token_hash  TEXT NOT NULL UNIQUE,              -- sha256 of the token; the token itself is never stored
    created_by  TEXT NOT NULL,
    created_on  TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    expires_at  TIMESTAMPTZ NOT NULL,
    used_on     TIMESTAMPTZ,
    used_ip     TEXT,
    revoked_on  TIMESTAMPTZ,
    revoked_by  TEXT
);
CREATE INDEX IF NOT EXISTS student_reset_links_student ON student_reset_links (student_id, created_on DESC);
