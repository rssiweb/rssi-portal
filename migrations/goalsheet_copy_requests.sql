-- Goal sheet PDF copies: the appraisee asks for a copy (My Appraisal), Admin / HR approves on
-- goalsheet_copy_approval.php, the PDF is emailed to the appraisee and kept here for download from IPF Management.
-- Run once. Safe to run again.
CREATE TABLE IF NOT EXISTS goalsheet_copy_requests (
    id           SERIAL PRIMARY KEY,
    goalsheetid  TEXT NOT NULL,
    requested_by TEXT NOT NULL,                 -- the appraisee
    purpose      TEXT,                          -- e.g. "For my college supervisor"
    requested_on TIMESTAMP NOT NULL DEFAULT NOW(),
    status       TEXT NOT NULL DEFAULT 'Pending' CHECK (status IN ('Pending', 'Approved', 'Rejected')),
    decided_by   TEXT,
    decided_on   TIMESTAMP,
    remarks      TEXT,                          -- approver's remark (shown to the appraisee when rejected)
    pdf          BYTEA,                         -- the copy that was emailed (approved requests)
    pdf_name     TEXT,
    emailed_to   TEXT,
    emailed_on   TIMESTAMP
);
CREATE INDEX IF NOT EXISTS goalsheet_copy_requests_sheet ON goalsheet_copy_requests (goalsheetid, requested_on DESC);
-- one open request per goal sheet
CREATE UNIQUE INDEX IF NOT EXISTS goalsheet_copy_requests_one_open ON goalsheet_copy_requests (goalsheetid) WHERE status = 'Pending';

-- Who approves and downloads copies: Admin (give HR roles access in the Access Panel if needed)
INSERT INTO pages (page_name) VALUES ('goalsheet_copy_approval.php') ON CONFLICT (page_name) DO NOTHING;
INSERT INTO page_roles (page_id, role_id, has_access)
SELECT p.id, r.id, true FROM pages p, roles r WHERE p.page_name = 'goalsheet_copy_approval.php' AND r.role_name = 'Admin'
ON CONFLICT (page_id, role_id) DO UPDATE SET has_access = true;
