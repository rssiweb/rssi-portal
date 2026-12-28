-- Third Party Payments: keep the reason when a request is rejected (shown to the submitter).
-- Until this runs, the page stores the reason in bank_reference as "Rejected: <reason>".
ALTER TABLE third_party_payments ADD COLUMN IF NOT EXISTS reject_reason text;
UPDATE third_party_payments SET reject_reason = substr(bank_reference, 11), bank_reference = NULL
WHERE status = 'Rejected' AND reject_reason IS NULL AND bank_reference LIKE 'Rejected: %';
