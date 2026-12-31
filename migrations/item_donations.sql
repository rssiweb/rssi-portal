-- Item donations: the public form on rssi.in/item-donation, reviewed on rssi-member/item_donations.php.
CREATE TABLE IF NOT EXISTS item_donations (
    id              serial PRIMARY KEY,
    ref             text UNIQUE,                       -- IDN-2026-0001
    status          text NOT NULL DEFAULT 'pending' CHECK (status IN ('pending', 'changes', 'approved', 'rejected')),
    donor_type      text NOT NULL DEFAULT 'new',       -- new / returning
    name            text NOT NULL,
    company         text,
    email           text NOT NULL,
    phone           text NOT NULL,
    address         text NOT NULL,
    city            text,
    state           text,
    pin             text,
    items           jsonb NOT NULL DEFAULT '[]',       -- [{"item": "...", "qty": "...", "condition": "New|Good|Used"}]
    notes           text,
    restrictions    text,                              -- restrictions & timeline
    delivery        text NOT NULL DEFAULT 'drop',      -- drop (donor brings it) / pickup (we collect)
    pickup_date     date,
    pickup_address  text,
    branch          int,                               -- office_locations.id: the centre the donor chose
    received_branch int,                               -- office_locations.id: the centre where the items were received
    signature_name  text NOT NULL,                     -- typed full name, with the confirmation tick
    profile_updated boolean NOT NULL DEFAULT false,    -- returning donor changed their saved details (after the email code)
    review_note     text,                              -- what the donor has to change
    reject_reason   text,
    received_by     text,                              -- associatenumber
    received_on     date,
    approved_by     text,
    approved_at     timestamp,
    edit_token      text UNIQUE,                       -- private link for the donor to correct the form
    pdf_token       text UNIQUE,                       -- private link to the PDF copy
    emails_sent     int NOT NULL DEFAULT 0,
    last_emailed_at timestamp,
    history         jsonb NOT NULL DEFAULT '[]',       -- [{"at", "by", "action", "note", "changes"}]
    ip              text,
    created_at      timestamp NOT NULL DEFAULT now(),
    updated_at      timestamp NOT NULL DEFAULT now()
);
CREATE INDEX IF NOT EXISTS item_donations_status_idx ON item_donations (status, created_at DESC);
CREATE INDEX IF NOT EXISTS item_donations_phone_idx ON item_donations (phone);
-- added later (safe to run again on a table that already exists)
ALTER TABLE item_donations ADD COLUMN IF NOT EXISTS branch int;
ALTER TABLE item_donations ADD COLUMN IF NOT EXISTS received_branch int;

-- captcha answers and per-IP limits for the public form
CREATE TABLE IF NOT EXISTS item_donation_guard (
    id         serial PRIMARY KEY,
    kind       text NOT NULL,                          -- captcha / lookup / submit / track / code / update
    ip         text,
    token      text,
    answer     int,
    secret     text,                                   -- hashed email code
    used       boolean NOT NULL DEFAULT false,
    created_at timestamp NOT NULL DEFAULT now()
);
CREATE INDEX IF NOT EXISTS item_donation_guard_idx ON item_donation_guard (kind, ip, created_at);
CREATE INDEX IF NOT EXISTS item_donation_guard_token_idx ON item_donation_guard (token);

-- settings for the public form (one row), changed on rssi-member/item_donation_settings.php
CREATE TABLE IF NOT EXISTS item_donation_settings (
    id         int PRIMARY KEY DEFAULT 1 CHECK (id = 1),
    settings   jsonb NOT NULL DEFAULT '{}',
    updated_by text,
    updated_at timestamp,
    history    jsonb NOT NULL DEFAULT '[]'                -- [{"at", "by", "changes"}], latest 100
);
