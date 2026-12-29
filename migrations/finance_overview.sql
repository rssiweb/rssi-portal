-- Finance overview (rssi-member/finance_overview.php, util/finance_overview.php)
-- Bank balances typed in on the page (for the run rate), and the page's settings.

CREATE TABLE IF NOT EXISTS finance_bank_balances (
    id           serial PRIMARY KEY,
    as_of        date          NOT NULL,              -- balance on this date
    account_name text          NOT NULL DEFAULT 'Main account',
    amount       numeric(14,2) NOT NULL,
    note         text,
    entered_by   text,
    entered_at   timestamptz   NOT NULL DEFAULT now(),
    deleted_by   text,                                -- removed entries are kept for the record
    deleted_at   timestamptz
);
CREATE INDEX IF NOT EXISTS finance_bank_balances_asof ON finance_bank_balances (account_name, as_of DESC) WHERE deleted_at IS NULL;

-- One row: which cash flow categories are already counted elsewhere (left out of the totals), and whether e-Mart orders count.
CREATE TABLE IF NOT EXISTS finance_settings (
    id                          int PRIMARY KEY DEFAULT 1 CHECK (id = 1),
    excluded_cashflow_categories text[]  NOT NULL DEFAULT '{}',
    include_emart               boolean NOT NULL DEFAULT false,
    updated_by                  text,
    updated_at                  timestamptz
);
INSERT INTO finance_settings (id) VALUES (1) ON CONFLICT (id) DO NOTHING;
