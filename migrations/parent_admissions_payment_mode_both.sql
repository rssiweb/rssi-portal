-- Enquiry portal: allow "Part cash, part online" (payment_mode = 'both').
-- The table only allowed 'cash' and 'online'. Safe to run more than once.
ALTER TABLE parent_admissions DROP CONSTRAINT IF EXISTS parent_admissions_payment_mode_check;
ALTER TABLE parent_admissions ADD CONSTRAINT parent_admissions_payment_mode_check
    CHECK (payment_mode IS NULL OR payment_mode IN ('cash', 'online', 'both'));
