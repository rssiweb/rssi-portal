<?php
/**
 * Defaulter query. Usage:
 * pg_query_params($con, getDefaulterQuery(), [$associateId]);   // $associateId = null for everyone
 */
function getDefaulterQuery(): string
{
    return "
WITH MandatoryCourses AS (
    SELECT courseid, coursename
    FROM wbt
    WHERE is_mandatory = TRUE
),
ExpiredCourses AS (
    SELECT
        ws.associatenumber,
        rm.fullname,
        w.courseid,
        w.coursename,
        TO_CHAR(ws.timestamp + (w.validity || ' years')::INTERVAL, 'YYYY-MM-DD') AS expired_on
    FROM wbt_status ws
    JOIN wbt w ON ws.courseid = w.courseid
    JOIN rssimyaccount_members rm ON ws.associatenumber = rm.associatenumber
    WHERE
        ROUND(ws.f_score * 100, 2) >= w.passingmarks
        AND ws.timestamp + (w.validity || ' years')::INTERVAL < NOW()
        AND rm.filterstatus = 'Active'
        AND (rm.engagement IN ('Employee', 'Intern') OR rm.position IN ('Intern'))
        AND rm.grade NOT IN ('D')
        AND rm.is_paid_membership = 'f'
        AND NOT EXISTS (
            SELECT 1 FROM wbt_status ws2
            WHERE ws2.associatenumber = ws.associatenumber
              AND ws2.courseid = ws.courseid
              AND ws2.timestamp > ws.timestamp
              AND ROUND(ws2.f_score * 100, 2) >= w.passingmarks
        )
),
LatestAssociateCourses AS (
    SELECT
        ws.associatenumber,
        ws.courseid,
        ws.timestamp,
        ROUND(ws.f_score * 100, 2) AS score
    FROM wbt_status ws
    JOIN rssimyaccount_members rm ON ws.associatenumber = rm.associatenumber
    WHERE
        rm.filterstatus = 'Active'
        AND (rm.engagement IN ('Employee', 'Intern') OR rm.position IN ('Intern'))
        AND rm.grade NOT IN ('D')
        AND rm.is_paid_membership = 'f'
        AND ws.timestamp = (
            SELECT MAX(timestamp) FROM wbt_status
            WHERE associatenumber = ws.associatenumber AND courseid = ws.courseid
        )
),
MissingCourses AS (
    SELECT rm.associatenumber, mc.courseid, mc.coursename
    FROM rssimyaccount_members rm
    CROSS JOIN MandatoryCourses mc
    LEFT JOIN LatestAssociateCourses lac
        ON rm.associatenumber = lac.associatenumber AND mc.courseid = lac.courseid
    LEFT JOIN wbt w ON mc.courseid = w.courseid
    WHERE
        rm.filterstatus = 'Active'
        AND (rm.engagement IN ('Employee', 'Intern') OR rm.position IN ('Intern'))
        AND rm.grade NOT IN ('D')
        AND rm.is_paid_membership = 'f'
        AND (lac.associatenumber IS NULL OR lac.score < w.passingmarks)
        AND NOT EXISTS (
            SELECT 1 FROM ExpiredCourses ec
            WHERE ec.associatenumber = rm.associatenumber
              AND ec.courseid = mc.courseid
        )
),
Defaulters AS (
    SELECT mc.associatenumber, rm.fullname, mc.courseid, mc.coursename,
           'Pending' AS status, NULL AS expired_on
    FROM MissingCourses mc
    JOIN rssimyaccount_members rm ON mc.associatenumber = rm.associatenumber
    WHERE (\$1::text IS NULL OR mc.associatenumber = \$1::text)

    UNION ALL

    SELECT ec.associatenumber, ec.fullname, ec.courseid, ec.coursename,
           'Expired' AS status, ec.expired_on
    FROM ExpiredCourses ec
    WHERE (\$1::text IS NULL OR ec.associatenumber = \$1::text)
)
SELECT
    d.*,
    COALESCE(NULLIF(rm.alt_email, ''), rm.email) AS email,
    rm.phone AS phone,                                   -- TODO: change if your phone column has a different name
    COALESCE(NULLIF(sup.alt_email, ''), sup.email) AS supervisor_email
FROM Defaulters d
JOIN rssimyaccount_members rm ON rm.associatenumber = d.associatenumber
LEFT JOIN rssimyaccount_members sup ON sup.associatenumber = rm.supervisor
ORDER BY d.associatenumber, d.courseid
";
}