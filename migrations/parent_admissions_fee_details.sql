-- Enquiry portal: admission fee details. Safe to run more than once.
--
-- location_id / plan : centre and plan the child joins; the fee is taken from fee_structure for class + plan + centre
-- gross_fee          : fee from the fee plan (or typed in when the plan has no fee), before discount
-- discount_type      : 'amount' (₹) or 'percent' (%); discount_value is the number entered
--                      total_fee stays the final fee after the discount
-- cash_amount / online_amount : when the family paid part in cash and part online (payment_mode = 'both'),
--                      how the FAMILY paid at that visit (the same on each child's record when several children
--                      were admitted together); each child's own amount stays in deposited_amount.
ALTER TABLE parent_admissions ADD COLUMN IF NOT EXISTS location_id integer;
ALTER TABLE parent_admissions ADD COLUMN IF NOT EXISTS plan text;
ALTER TABLE parent_admissions ADD COLUMN IF NOT EXISTS gross_fee numeric(10,2);
ALTER TABLE parent_admissions ADD COLUMN IF NOT EXISTS discount_type text CHECK (discount_type IN ('amount', 'percent'));
ALTER TABLE parent_admissions ADD COLUMN IF NOT EXISTS discount_value numeric(10,2);
ALTER TABLE parent_admissions ADD COLUMN IF NOT EXISTS cash_amount numeric(10,2);
ALTER TABLE parent_admissions ADD COLUMN IF NOT EXISTS online_amount numeric(10,2);
