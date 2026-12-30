-- 2FA resets done by an Admin from twofa_reset.php (lost / changed phone).
CREATE TABLE IF NOT EXISTS twofa_resets (
    id               serial PRIMARY KEY,
    associatenumber  text NOT NULL,
    email            text,
    was_enabled      boolean,                 -- 2FA was fully on before the reset
    reason           text NOT NULL,
    confirmed_by     text NOT NULL,           -- phone call / in person / from their official email / other
    signed_out       int NOT NULL DEFAULT 0,  -- sessions ended at the same time
    reset_by         text NOT NULL,
    reset_at         timestamp NOT NULL DEFAULT now()
);
CREATE INDEX IF NOT EXISTS twofa_resets_assoc_idx ON twofa_resets (associatenumber, reset_at DESC);
