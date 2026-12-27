-- On-time payment day per month for fee_collection.php (payment habit score and collection health).
-- A fee paid in full by this day of its month counts as "on time". A month with no row uses the 10th (FL_ONTIME_DAY in util/fee_ledger.php).
-- Admin sets the days from Fee Collection → Collection health → Change. Run once.

CREATE TABLE IF NOT EXISTS fee_ontime_days (
    ym          TEXT PRIMARY KEY CHECK (ym ~ '^\d{4}-(0[1-9]|1[0-2])$'),   -- 'YYYY-MM'
    day         SMALLINT NOT NULL CHECK (day BETWEEN 1 AND 28),
    updated_by  TEXT,
    updated_at  TIMESTAMPTZ NOT NULL DEFAULT NOW()
);
