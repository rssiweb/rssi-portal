-- ============================================================================
-- A dummy student for testing the student portal (rssi-student).
--   Student ID : TEST0001
--   Password   : Student@123      (already "changed", so the portal opens straight away)
-- Everything is marked TEST so it is easy to spot and remove (cleanup at the bottom).
-- Safe to run more than once.
-- ============================================================================

-- 1. The student, on a class / plan / branch that has a current Monthly Fee, so "My fees" has numbers
DO $$
DECLARE
    v_class TEXT := '1';
    v_type  TEXT := 'Basic';
    v_loc   INTEGER;
BEGIN
    SELECT fs.class, fs.student_type, fs.location_id INTO v_class, v_type, v_loc
    FROM fee_structure fs JOIN fee_categories fc ON fc.id = fs.category_id
    WHERE fc.category_name = 'Monthly Fee'
      AND fs.effective_from <= CURRENT_DATE AND (fs.effective_until IS NULL OR fs.effective_until >= CURRENT_DATE)
    ORDER BY fs.location_id NULLS LAST
    LIMIT 1;
    IF v_loc IS NULL THEN
        SELECT id INTO v_loc FROM office_locations ORDER BY id LIMIT 1;
    END IF;

    IF NOT EXISTS (SELECT 1 FROM rssimyprofile_student WHERE student_id = 'TEST0001') THEN
        INSERT INTO rssimyprofile_student (
            student_id, studentname, class, category, filterstatus, preferredbranch, doa, type_of_admission,
            gender, dateofbirth, contact, emailaddress, guardiansname, relationwithstudent,
            postaladdress, permanentaddress, medium, nameoftheschool, nameoftheboard,
            password, password_updated_by, password_updated_on, remarks)
        VALUES (
            'TEST0001', 'Test Student (Portal)', v_class, v_type, 'Active', v_loc, DATE_TRUNC('month', CURRENT_DATE)::date - INTERVAL '3 months', 'New Admission',
            'Female', DATE '2014-06-15', '9000000001', NULL, 'Test Guardian', 'Mother',
            'TEST address, Lucknow', 'TEST address, Lucknow', 'Hindi', 'TEST Public School', 'UP Board',
            '$2y$10$I8XyGPXUj3PXX1OacFcVlOSm0xqzMYof5zub5YNlKM6A8sRH//2ZO', 'TEST0001', NOW(), 'TEST DATA for the student portal. Safe to delete.');
    END IF;

    -- the current plan (class, plan type, branch) - the portal and Fee Collection read this
    IF NOT EXISTS (SELECT 1 FROM student_category_history WHERE student_id = 'TEST0001' AND is_valid = true) THEN
        INSERT INTO student_category_history (student_id, category_type, class, location_id, effective_from, created_by, is_valid, remarks)
        VALUES ('TEST0001', v_type, v_class, v_loc, DATE_TRUNC('month', CURRENT_DATE)::date - INTERVAL '3 months', 'System', true, 'TEST DATA');
    END IF;
END $$;

-- 2. (Optional) To test "Forgot password?" by email, put your own email address here and run it:
-- UPDATE rssimyprofile_student SET emailaddress = 'you@example.com' WHERE student_id = 'TEST0001';

-- 3. (Optional) To test the "Password links" page, nothing is needed: search for TEST0001 there.

-- 4. (Optional) To test the library: in rssi-member Books, order any book "for a student" with ID TEST0001,
--    or sign in as TEST0001 and press Request on a book.

-- ============================================================================
-- Cleanup: remove the test student and everything created for it
-- ============================================================================
-- DELETE FROM student_reset_links       WHERE student_id = 'TEST0001';
-- DELETE FROM book_orders                WHERE user_id = 'TEST0001';   -- if you requested books (put the copies back in Books if needed)
-- DELETE FROM fee_payments               WHERE student_id = 'TEST0001';
-- DELETE FROM student_category_history   WHERE student_id = 'TEST0001';
-- DELETE FROM userlog_member             WHERE username = 'TEST0001';
-- DELETE FROM rssimyprofile_student      WHERE student_id = 'TEST0001';
