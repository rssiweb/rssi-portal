-- Reimbursement: one claim can now hold several bills (reimbursement.php).
-- The claim row stays the claim (number, total, status, approval); each bill is a row in claim_items.
-- Run once.

ALTER TABLE claim ADD COLUMN IF NOT EXISTS claim_type TEXT DEFAULT 'Reimbursement';   -- 'Reimbursement' or 'Mediclaim'
ALTER TABLE claim ADD COLUMN IF NOT EXISTS item_count INTEGER;
ALTER TABLE claim ADD COLUMN IF NOT EXISTS claim_meta JSONB;                          -- Mediclaim: patient, hospital, treatment dates

CREATE TABLE IF NOT EXISTS claim_items (
    id          SERIAL PRIMARY KEY,
    reimbid     TEXT NOT NULL,                 -- claim.reimbid
    line_no     SMALLINT NOT NULL,
    claim_head  TEXT NOT NULL,                 -- reimbursement head, or the Mediclaim bill type
    details     TEXT,
    bill_no     TEXT,
    bill_date   DATE,
    vendor      TEXT,
    amount      NUMERIC(12, 2) NOT NULL,
    currency    TEXT NOT NULL DEFAULT 'INR',
    documents   JSONB NOT NULL DEFAULT '[]',  -- [{ "name": "...", "link": "https://drive..." }]
    read_from_bill JSONB,                      -- what the bill reader found, for the reviewer: { amount, bill_no, bill_date, vendor }
    created_on  TIMESTAMP NOT NULL DEFAULT NOW()
);
CREATE INDEX IF NOT EXISTS claim_items_reimbid_idx ON claim_items (reimbid);
CREATE INDEX IF NOT EXISTS claim_items_bill_idx ON claim_items (bill_no);

-- one row per bill-reading request (no bill data is kept), for the daily limit per person
CREATE TABLE IF NOT EXISTS claim_ocr_log (
    id          SERIAL PRIMARY KEY,
    associatenumber TEXT,
    ok          BOOLEAN,
    created_at  TIMESTAMPTZ NOT NULL DEFAULT NOW()
);
CREATE INDEX IF NOT EXISTS claim_ocr_log_idx ON claim_ocr_log (associatenumber, created_at);
