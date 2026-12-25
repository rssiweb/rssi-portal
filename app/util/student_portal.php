<?php
/**
 * Student portal (rssi-student): which pages a student may open, and the facts those rules look at.
 * Shared by the student portal and the admin page rssi-member/student_portal_access.php.
 * Needs migrations/student_portal_access.sql (without it the defaults below apply).
 *
 * A page is open to a student when ALL of these hold:
 *   - the page is switched on;
 *   - the student's ID is not on the page's block list;
 *   - and either the ID is on the allow list, or the student matches every filter that is set:
 *       status (Active / Inactive), class, category (plan type), branch, and the fee rule
 *       ('clear' = only students with no fee due this month).
 * An empty filter means "everyone". Home, profile and the password pages are always open.
 */
require_once __DIR__ . '/fee_ledger.php';

const SP_PAGES = [
    // key => [label, file, icon, what it shows, default statuses (empty = all), can be switched off]
    'home'         => ['Home', 'home.php', 'bi-house', 'Overview: fees, exams, books, notices', [], false],
    'fees'         => ['My fees', 'myfees.php', 'bi-receipt', 'Fee due, month by month, and payments', [], true],
    'payment'      => ['Pay fees', 'payment.php', 'bi-credit-card', 'How to pay online', [], true],
    'exam'         => ['Exams and results', 'exam.php', 'bi-journal-check', 'Exam dates, marks pattern and published results', ['Active'], true],
    'library'      => ['Library', 'library.php', 'bi-book', 'Browse books, request one, see my books', ['Active'], true],
    'questions'    => ['Question papers', 'question.php', 'bi-file-earmark-text', 'Past question papers', ['Active'], true],
    'certificates' => ['Certificates and gems', 'my_certificate.php', 'bi-award', 'Certificates and gems earned', [], true],
    'idcard'       => ['ID card', 'idcard.php', 'bi-person-vcard', 'Printable student ID card', ['Active'], true],
    'faculty'      => ['My teachers', 'facultyexp.php', 'bi-people', 'Teachers and their subjects', ['Active'], true],
    'profile'      => ['My profile', 'myprofile.php', 'bi-person-circle', 'Profile and documents', [], false],
];
const SP_FEE_RULES = ['any' => 'Everyone', 'clear' => 'Only students with no fee due'];

function sp_e($v): string
{
    return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
}

function sp_table_ready($con): bool
{
    static $ok = null;
    if ($ok === null) {
        $r = @pg_query($con, "SELECT to_regclass('student_portal_access') IS NOT NULL");
        $ok = $r && pg_fetch_result($r, 0, 0) === 't';
    }
    return $ok;
}

/** Postgres text[] -> PHP array. */
function sp_pg_list($v): array
{
    if (is_array($v)) return $v;
    $v = trim((string)$v);
    if ($v === '' || $v === '{}') return [];
    $out = str_getcsv(substr($v, 1, -1), ',', '"', '\\');
    return array_values(array_filter(array_map('trim', $out), fn($x) => $x !== '' && $x !== 'NULL'));
}

/** Every page's rule: the saved one, or the default. */
function sp_rules($con): array
{
    $rules = [];
    foreach (SP_PAGES as $k => $p) {
        $rules[$k] = ['page_key' => $k, 'enabled' => true, 'statuses' => $p[4], 'classes' => [], 'categories' => [], 'branches' => [],
                      'fee_rule' => 'any', 'allow_ids' => [], 'block_ids' => [], 'message' => '', 'updated_by' => null, 'updated_on' => null, 'saved' => false];
    }
    if (!sp_table_ready($con)) return $rules;
    $r = pg_query($con, "SELECT * FROM student_portal_access");
    while ($r && ($row = pg_fetch_assoc($r))) {
        $k = $row['page_key'];
        if (!isset($rules[$k])) continue;
        $rules[$k] = [
            'page_key' => $k,
            'enabled' => $row['enabled'] === 't' || !SP_PAGES[$k][5],
            'statuses' => sp_pg_list($row['statuses']),
            'classes' => sp_pg_list($row['classes']),
            'categories' => sp_pg_list($row['categories']),
            'branches' => sp_pg_list($row['branches']),
            'fee_rule' => isset(SP_FEE_RULES[$row['fee_rule']]) ? $row['fee_rule'] : 'any',
            'allow_ids' => array_map('strtoupper', sp_pg_list($row['allow_ids'])),
            'block_ids' => array_map('strtoupper', sp_pg_list($row['block_ids'])),
            'message' => (string)$row['message'],
            'updated_by' => $row['updated_by'],
            'updated_on' => $row['updated_on'],
            'saved' => true,
        ];
    }
    return $rules;
}

function sp_load_student($con, string $sid): ?array
{
    $r = pg_query_params($con, "SELECT * FROM rssimyprofile_student WHERE student_id = $1", [$sid]);
    $s = $r ? pg_fetch_assoc($r) : null;
    return $s ?: null;
}

/** Branch names by id. */
function sp_branches($con): array
{
    static $b = null;
    if ($b === null) {
        $b = [];
        $r = @pg_query($con, "SELECT id, name FROM office_locations ORDER BY name");
        while ($r && ($row = pg_fetch_assoc($r))) $b[(string)$row['id']] = $row['name'];
    }
    return $b;
}

/**
 * The facts the rules look at. Class, category and branch come from the student's current plan
 * (student_category_history), falling back to the profile.
 */
function sp_context($con, array $s): array
{
    $plan = null;
    $r = pg_query_params($con, "SELECT category_type, class, location_id FROM student_category_history
                                WHERE student_id = $1 AND is_valid = true AND effective_from <= CURRENT_DATE
                                  AND (effective_until IS NULL OR effective_until >= CURRENT_DATE)
                                ORDER BY effective_from DESC, created_at DESC LIMIT 1", [$s['student_id']]);
    if ($r) $plan = pg_fetch_assoc($r) ?: null;
    $branches = sp_branches($con);
    $branch = (string)($plan['location_id'] ?? '');
    if ($branch === '') {
        $pb = trim((string)($s['preferredbranch'] ?? ''));
        $branch = isset($branches[$pb]) ? $pb : (string)(array_search($pb, $branches, true) ?: '');
    }
    return [
        'student_id' => strtoupper((string)$s['student_id']),
        'status' => (string)($s['filterstatus'] ?? ''),
        'class' => (string)($plan['class'] ?? $s['class'] ?? ''),
        'category' => (string)($plan['category_type'] ?? $s['category'] ?? ''),
        'branch' => $branch,
        'branch_name' => $branches[$branch] ?? (string)($s['preferredbranch'] ?? ''),
        'has_plan' => (bool)$plan,
    ];
}

/** This month's fee position from the fee ledger (same numbers as Fee Collection). Kept for 5 minutes in the session. */
function sp_fees($con, array $s, bool $fresh = false): ?array
{
    $key = 'sp_fees_' . $s['student_id'];
    if (!$fresh && isset($_SESSION[$key]) && $_SESSION[$key]['t'] > time() - 300) return $_SESSION[$key]['v'];
    $v = null;
    if (!empty($s['doa'])) {
        $row = fl_compute($con, [['student_id' => $s['student_id'], 'studentname' => $s['studentname'] ?? '', 'category' => $s['category'] ?? '',
                                  'class' => $s['class'] ?? '', 'doa' => $s['doa'], 'contact' => $s['contact'] ?? '']], date('Y'), date('m'));
        $v = $row[0] ?? null;
    }
    $_SESSION[$key] = ['t' => time(), 'v' => $v];
    return $v;
}

/** May this student open this page? Returns [bool, reason shown when not]. */
function sp_check($con, array $s, array $ctx, string $key, ?array $rules = null): array
{
    if (!isset(SP_PAGES[$key])) return [false, 'This page is not available.'];
    if (!SP_PAGES[$key][5]) return [true, ''];
    $rules = $rules ?? sp_rules($con);
    $r = $rules[$key];
    $msg = fn($why) => trim($r['message']) !== '' ? $r['message'] : $why;
    if (!$r['enabled']) return [false, $msg('This page is switched off for now.')];
    $id = $ctx['student_id'];
    if (in_array($id, $r['block_ids'], true)) return [false, $msg('This page is not available for your account.')];
    if (in_array($id, $r['allow_ids'], true)) return [true, ''];
    if ($r['statuses'] && !in_array($ctx['status'], $r['statuses'], true)) return [false, $msg('This page is available to ' . strtolower(implode(' / ', $r['statuses'])) . ' students only.')];
    if ($r['classes'] && !in_array($ctx['class'], $r['classes'], true)) return [false, $msg('This page is not available for your class.')];
    if ($r['categories'] && !in_array($ctx['category'], $r['categories'], true)) return [false, $msg('This page is not available for your category.')];
    if ($r['branches'] && !in_array($ctx['branch'], $r['branches'], true)) return [false, $msg('This page is not available at your branch.')];
    if ($r['fee_rule'] === 'clear') {
        $f = sp_fees($con, $s);
        if ($f && ($f['due_amount'] ?? 0) > 0.5) return [false, $msg('This page opens once your fees are paid. Please clear the amount due.')];
    }
    return [true, ''];
}

/** Values to choose from on the admin page. */
function sp_choices($con): array
{
    $list = function ($sql) use ($con) {
        $r = @pg_query($con, $sql);
        return $r ? array_values(array_filter(array_column(pg_fetch_all($r) ?: [], 'v'), fn($v) => trim((string)$v) !== '')) : [];
    };
    return [
        'statuses' => ['Active', 'Inactive'],
        'classes' => $list("SELECT DISTINCT class AS v FROM (SELECT class FROM rssimyprofile_student UNION SELECT class FROM student_category_history) x ORDER BY 1"),
        'categories' => $list("SELECT DISTINCT v FROM (SELECT category AS v FROM rssimyprofile_student UNION SELECT category_type FROM student_category_history) x ORDER BY 1"),
        'branches' => sp_branches($con),
    ];
}

/** Save one page's rule (admin page). */
function sp_save_rule($con, string $key, array $in, string $by): bool
{
    if (!isset(SP_PAGES[$key]) || !sp_table_ready($con)) return false;
    $arr = function ($v, bool $upper = false) {
        $v = is_array($v) ? $v : preg_split('/[\s,;]+/', (string)$v);
        $v = array_values(array_unique(array_filter(array_map(fn($x) => $upper ? strtoupper(trim((string)$x)) : trim((string)$x), $v), fn($x) => $x !== '')));
        return fl_pg_array($v);
    };
    $r = pg_query_params($con, "INSERT INTO student_portal_access (page_key, enabled, statuses, classes, categories, branches, fee_rule, allow_ids, block_ids, message, updated_by, updated_on)
            VALUES ($1, $2, $3::text[], $4::text[], $5::text[], $6::text[], $7, $8::text[], $9::text[], $10, $11, NOW())
            ON CONFLICT (page_key) DO UPDATE SET enabled = EXCLUDED.enabled, statuses = EXCLUDED.statuses, classes = EXCLUDED.classes,
                categories = EXCLUDED.categories, branches = EXCLUDED.branches, fee_rule = EXCLUDED.fee_rule, allow_ids = EXCLUDED.allow_ids,
                block_ids = EXCLUDED.block_ids, message = EXCLUDED.message, updated_by = EXCLUDED.updated_by, updated_on = NOW()",
        [$key, !empty($in['enabled']) || !SP_PAGES[$key][5] ? 't' : 'f', $arr($in['statuses'] ?? []), $arr($in['classes'] ?? []), $arr($in['categories'] ?? []),
         $arr($in['branches'] ?? []), isset(SP_FEE_RULES[$in['fee_rule'] ?? '']) ? $in['fee_rule'] : 'any', $arr($in['allow_ids'] ?? '', true),
         $arr($in['block_ids'] ?? '', true), mb_substr(trim((string)($in['message'] ?? '')), 0, 300), $by]);
    return (bool)$r;
}

/* ======================================================================
 * Password reset links for students (many students have no email).
 * Admins choose which active associates may create links. A link works once, for SRL_HOURS hours,
 * and creating a new one cancels the student's earlier unused links. Every link is recorded.
 * ==================================================================== */
const SRL_HOURS = 24;
const SRL_SELF = 'self (email)';   // created_by for links the student asked for by email (forgot password)

function srl_ready($con): bool
{
    static $ok = null;
    if ($ok === null) {
        $r = @pg_query($con, "SELECT to_regclass('student_reset_links') IS NOT NULL AND to_regclass('student_reset_link_staff') IS NOT NULL");
        $ok = $r && pg_fetch_result($r, 0, 0) === 't';
    }
    return $ok;
}

/** Associates who may create links, with names. */
function srl_staff($con): array
{
    if (!srl_ready($con)) return [];
    $r = pg_query($con, "SELECT s.associatenumber, s.added_by, s.added_on, m.fullname, m.position, m.filterstatus, a.fullname AS added_by_name
                         FROM student_reset_link_staff s
                         LEFT JOIN rssimyaccount_members m ON m.associatenumber = s.associatenumber
                         LEFT JOIN rssimyaccount_members a ON a.associatenumber = s.added_by
                         ORDER BY m.fullname");
    return $r ? (pg_fetch_all($r) ?: []) : [];
}

/** May this associate create links? Active admins always; otherwise active associates on the list. */
function srl_can_create($con, string $who, ?string $role, ?string $status): bool
{
    if ($status !== 'Active' || $who === '') return false;
    if ($role === 'Admin') return true;
    if (!srl_ready($con)) return false;
    $r = pg_query_params($con, "SELECT 1 FROM student_reset_link_staff WHERE associatenumber = $1", [$who]);
    return $r && pg_num_rows($r) > 0;
}

/** The address of the student portal on this server, e.g. https://login.rssi.in/rssi-student/ */
function srl_base(): string
{
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    $host = $_SERVER['HTTP_HOST'] ?? 'login.rssi.in';
    if (!preg_match('/^[a-z0-9.:-]+$/i', $host)) $host = 'login.rssi.in';
    return ($https || stripos($host, 'rssi.in') !== false ? 'https' : 'http') . '://' . $host . '/rssi-student/';
}

/** Create a link. Returns [token, expires_at] or null. */
function srl_create($con, string $studentId, string $by): ?array
{
    if (!srl_ready($con)) return null;
    $token = bin2hex(random_bytes(24));
    $expires = date('Y-m-d H:i:s', time() + SRL_HOURS * 3600);
    pg_query($con, 'BEGIN');
    pg_query_params($con, "UPDATE student_reset_links SET revoked_on = NOW(), revoked_by = $2
                           WHERE student_id = $1 AND used_on IS NULL AND revoked_on IS NULL AND expires_at > NOW()", [$studentId, $by]);
    $r = pg_query_params($con, "INSERT INTO student_reset_links (student_id, token_hash, created_by, expires_at) VALUES ($1, $2, $3, $4)",
        [$studentId, hash('sha256', $token), $by, $expires]);
    if (!$r) { pg_query($con, 'ROLLBACK'); return null; }
    pg_query($con, 'COMMIT');
    return [$token, $expires];
}

/** A link that can still be used, or null. */
function srl_find($con, string $token): ?array
{
    if (!srl_ready($con) || !preg_match('/^[a-f0-9]{48}$/', $token)) return null;
    $r = pg_query_params($con, "SELECT l.*, s.studentname FROM student_reset_links l JOIN rssimyprofile_student s ON s.student_id = l.student_id
                                WHERE l.token_hash = $1 AND l.used_on IS NULL AND l.revoked_on IS NULL AND l.expires_at > NOW()", [hash('sha256', $token)]);
    $row = $r ? pg_fetch_assoc($r) : null;
    return $row ?: null;
}

/** Set the new password and close the link, together. */
function srl_use($con, array $link, string $password, string $ip): bool
{
    pg_query($con, 'BEGIN');
    $u = pg_query_params($con, "UPDATE student_reset_links SET used_on = NOW(), used_ip = $2 WHERE id = $1 AND used_on IS NULL AND revoked_on IS NULL AND expires_at > NOW()", [$link['id'], $ip]);
    if (!$u || pg_affected_rows($u) !== 1) { pg_query($con, 'ROLLBACK'); return false; }
    $p = pg_query_params($con, "UPDATE rssimyprofile_student SET password = $1, password_updated_by = $2, password_updated_on = NOW() WHERE student_id = $2",
        [password_hash($password, PASSWORD_DEFAULT), $link['student_id']]);
    if (!$p || pg_affected_rows($p) !== 1) { pg_query($con, 'ROLLBACK'); return false; }
    pg_query($con, 'COMMIT');
    return true;
}

/** Rules for a new password (same everywhere in the student portal). Returns an error or ''. */
function sp_password_problem(string $new, string $confirm): string
{
    if (mb_strlen($new) < 8) return 'Please use at least 8 characters.';
    if (!preg_match('/[A-Za-z]/', $new) || !preg_match('/\d/', $new)) return 'Please use letters and at least one number.';
    if ($new !== $confirm) return 'The two passwords do not match.';
    return '';
}
