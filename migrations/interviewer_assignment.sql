-- Who takes each interview, set when the interview is scheduled in applicant_profile.php.
-- Value: an associate number (that person), or 'role:<Role>' (everyone with that role), e.g. 'role:Offline Manager'.
-- The header bell shows "Technical / HR interviews to take" to that person or role until the assessment is
-- submitted or the applicant is marked as a no-show. Safe to run more than once.

ALTER TABLE signup ADD COLUMN IF NOT EXISTS tech_interviewer TEXT;
ALTER TABLE signup ADD COLUMN IF NOT EXISTS hr_interviewer TEXT;
