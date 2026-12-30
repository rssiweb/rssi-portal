-- Monthly ration eligibility (rssi-member/ration_eligibility.php).
-- Rule sets are shared by student categories; a category can also be marked not eligible.
-- Each month's check is kept (who was eligible and why others were not) together with the notice it produced.

CREATE TABLE IF NOT EXISTS ration_rule_sets (
    id              serial PRIMARY KEY,
    name            text NOT NULL,
    min_attendance  numeric(5,2) NOT NULL DEFAULT 75,     -- attendance % needed in the chosen date range
    plans           text[] NOT NULL DEFAULT '{}',          -- payment plans allowed (Basic, Premium, …); empty = any plan
    require_fees    boolean NOT NULL DEFAULT true,         -- fees must be cleared up to the month chosen for the check
    require_id_card boolean NOT NULL DEFAULT true,         -- no ID card order waiting for payment (can be waived per student)
    updated_by      text,
    updated_at      timestamptz NOT NULL DEFAULT now()
);

CREATE TABLE IF NOT EXISTS ration_category_rules (
    category    text PRIMARY KEY,                          -- rssimyprofile_student.category
    rule_set_id int REFERENCES ration_rule_sets (id) ON DELETE SET NULL,   -- NULL = not eligible for ration
    updated_by  text,
    updated_at  timestamptz NOT NULL DEFAULT now()
);

CREATE TABLE IF NOT EXISTS ration_runs (
    id             serial PRIMARY KEY,
    ration_month   text NOT NULL,                          -- YYYY-MM
    att_from       date NOT NULL,
    att_to         date NOT NULL,
    fees_through   text NOT NULL,                          -- YYYY-MM
    fees_paid_by   date,                                   -- fees had to be paid on or before this date
    centre         text,                                   -- office_locations.id, NULL = all centres
    waived_id_card text[] NOT NULL DEFAULT '{}',           -- students whose unpaid ID card was not held against them
    eligible       jsonb NOT NULL DEFAULT '[]',            -- [{id, name, class, type, attendance}]
    summary        jsonb,
    notice_id      int,
    created_by     text,
    created_at     timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX IF NOT EXISTS ration_runs_month_idx ON ration_runs (ration_month);

-- added later: the "paid by" date of the fees check (safe to run again)
ALTER TABLE ration_runs ADD COLUMN IF NOT EXISTS fees_paid_by date;
-- added later: students marked eligible by hand, with remarks {student_id: {remark, by, at}}
ALTER TABLE ration_runs ADD COLUMN IF NOT EXISTS overrides jsonb;
