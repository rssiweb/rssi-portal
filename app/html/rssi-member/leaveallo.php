<?php
require_once __DIR__ . "/../../bootstrap.php";
include("../../util/login_util.php");
include("../../util/leave_balance.php");

if (!isLoggedIn("aid")) {
    $_SESSION["login_redirect"] = $_SERVER["PHP_SELF"];
    $_SESSION["login_redirect_params"] = $_GET;
    header("Location: index.php");
    exit;
}
validation();
date_default_timezone_set('Asia/Kolkata');

$h = fn($v) => htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');
$isAdmin = ($role == "Admin" && $filterstatus == 'Active');
$years = lv_year_options(5);
$TYPES = ['Sick Leave', 'Casual Leave'];

/* ---------------------------------------------------------------- allocate (Admin) */
$errors = [];
$old = [];
if ($isAdmin && ($_POST['form-type'] ?? '') === 'leaveallocation') {
    $p = fn($k) => trim((string)($_POST[$k] ?? ''));
    $old = $_POST;
    $who = strtoupper($p('allo_applicantid'));
    $dayRaw = $p('allo_daycount');
    $type = $p('allo_leavetype');
    $year = $p('allo_academicyear');
    $remarks = $p('allo_remarks');

    $person = null;
    if ($who === '') $errors[] = 'Enter the associate or student ID.';
    else {
        $person = pg_fetch_assoc(pg_query_params($con, "SELECT associatenumber AS id, fullname AS name FROM rssimyaccount_members WHERE associatenumber = $1
            UNION ALL SELECT student_id, studentname FROM rssimyprofile_student WHERE student_id = $1 LIMIT 1", [$who]));
        if (!$person) $errors[] = "No associate or student found with ID $who.";
    }
    if (!preg_match('/^-?\d+(\.\d{1,2})?$/', $dayRaw) || (float)$dayRaw == 0) $errors[] = 'Days must be a number such as 1, 0.5 or 12 (use a minus sign to take days back).';
    if (!in_array($type, $TYPES, true)) $errors[] = 'Choose a leave type.';
    if (!preg_match('/^\d{4}-\d{4}$/', $year)) $errors[] = 'Choose a leave year.';

    if (!$errors) {
        $newId = 'RLA' . time();
        $ok = pg_query_params($con, "INSERT INTO leaveallocation (leaveallocationid, allo_applicantid, allo_daycount, allo_leavetype, allo_remarks, allocatedbyid, allo_date, allo_academicyear)
            VALUES ($1, $2, $3, $4, $5, $6, $7, $8)", [$newId, $who, $dayRaw, $type, $remarks !== '' ? $remarks : null, $associatenumber, date('Y-m-d H:i:s'), $year]);
        if ($ok && pg_affected_rows($ok) === 1) {
            $_SESSION['lv_flash'] = ['id' => $newId, 'who' => $who, 'name' => $person['name'], 'days' => $dayRaw, 'type' => $type, 'year' => $year];
            header('Location: leaveallo.php?' . http_build_query(['allo_applicantid' => $who, 'allo_academicyear_search' => $year]));
            exit;
        }
        $errors[] = 'Could not save the allocation. Please try again.';
    }
}
$flash = $_SESSION['lv_flash'] ?? null;
unset($_SESSION['lv_flash']);

/* ---------------------------------------------------------------- filters + list */
$idSearch = strtoupper(trim((string)($_GET['leaveallocationid'] ?? '')));
$appid = $isAdmin ? strtoupper(trim((string)($_GET['allo_applicantid'] ?? ''))) : $associatenumber;
$fyear = $_GET['allo_academicyear_search'] ?? lv_current_year();
if (!preg_match('/^\d{4}-\d{4}$/', $fyear)) $fyear = lv_current_year();
if (!in_array($fyear, $years, true)) $years[] = $fyear;

$where = [];
$params = [];
$add = function ($sql, $v) use (&$where, &$params) { $params[] = $v; $where[] = str_replace('?', '$' . count($params), $sql); };
if ($idSearch !== '') {
    $add('a.leaveallocationid = ?', $idSearch);           // searching by ID ignores year / person
    if (!$isAdmin) $add('a.allo_applicantid = ?', $associatenumber);
} else {
    if ($appid !== '') $add('a.allo_applicantid = ?', $appid);
    $add('a.allo_academicyear = ?', $fyear);
}
$r = pg_query_params($con, "SELECT a.*, COALESCE(m.fullname, s.studentname) AS person_name, b.fullname AS allocated_by_name
    FROM leaveallocation a
    LEFT JOIN rssimyaccount_members m ON a.allo_applicantid = m.associatenumber
    LEFT JOIN rssimyprofile_student s ON a.allo_applicantid = s.student_id
    LEFT JOIN rssimyaccount_members b ON a.allocatedbyid = b.associatenumber
    WHERE " . implode(' AND ', $where) . " ORDER BY a.allo_date DESC NULLS LAST", $params);
$rows = $r ? (pg_fetch_all($r) ?: []) : [];

$sum = ['Sick Leave' => 0.0, 'Casual Leave' => 0.0];
$people = [];
foreach ($rows as $x) {
    if (isset($sum[$x['allo_leavetype']])) $sum[$x['allo_leavetype']] += (float)$x['allo_daycount'];
    $people[$x['allo_applicantid']] = true;
}
// One person in view → show their live balance too
$onePerson = ($idSearch === '' && $appid !== '') ? $appid : (count($people) === 1 ? array_key_first($people) : null);
$bal = $onePerson ? lv_balance($con, $onePerson, $idSearch === '' ? $fyear : ($rows[0]['allo_academicyear'] ?? $fyear)) : null;

$members = [];
if ($isAdmin) {
    $m = pg_query($con, "SELECT associatenumber, fullname FROM rssimyaccount_members WHERE filterstatus = 'Active' ORDER BY fullname");
    $members = $m ? (pg_fetch_all($m) ?: []) : [];
}
?>
<!doctype html>
<html lang="en">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <?php include 'includes/meta.php' ?>
    <link href="../img/favicon.ico" rel="icon">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-rbsA2VBKQhggwzxH7pPCaAqO46MgnOM80zW1RWuH61DGLwZJEdK2Kadq2F9CUG65" crossorigin="anonymous">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <link href="../assets_new/css/style.css?v=1.1.0" rel="stylesheet">
    <script src="https://cdn.jsdelivr.net/gh/manucaralmo/GlowCookies@3.0.1/src/glowCookies.min.js"></script>
    <script>
        glowCookies.start('en', { analytics: 'G-S25QWTFJ2S', policyLink: 'https://www.rssi.in/disclaimer' });
    </script>
    <link href="../assets_new/css/rssi-modern.css?v=1.0.0" rel="stylesheet">
    <style>
        .la-card { background: #fff; border: 1px solid var(--rm-line); border-radius: var(--rm-radius); padding: 16px 18px; margin-bottom: 16px; }
        .la-card h2 { font-size: 1rem; font-weight: 650; margin: 0 0 2px; }
        .la-card .sub { color: var(--rm-sub); font-size: .82rem; margin-bottom: 12px; }
        .la-form { display: grid; grid-template-columns: 1.6fr .7fr 1fr 1fr 2fr auto; gap: 10px; align-items: end; }
        @media (max-width: 1199px) { .la-form { grid-template-columns: repeat(2, minmax(0, 1fr)); } .la-form .wide { grid-column: 1 / -1; } }
        .la-form .form-label { font-size: .78rem; font-weight: 600; color: #374151; margin-bottom: 3px; }
        .la-filter { display: flex; gap: 8px; align-items: center; flex-wrap: wrap; margin-bottom: 12px; }
        .la-filter .form-control, .la-filter .form-select { width: auto; }
        .la-t { width: 100%; border-collapse: collapse; font-size: .9rem; }
        .la-t th { color: var(--rm-sub); font-weight: 600; font-size: .72rem; text-transform: uppercase; letter-spacing: .04em; padding: 10px 8px; border-bottom: 1px solid var(--rm-line); white-space: nowrap; }
        .la-t td { padding: 10px 8px; border-bottom: 1px solid #eef1f5; vertical-align: top; }
        .la-t tr:last-child td { border-bottom: 0; }
        .la-days { font-weight: 700; font-variant-numeric: tabular-nums; }
        .la-days.neg { color: var(--rm-bad); }
        .la-chips { display: flex; gap: 8px; flex-wrap: wrap; font-size: .84rem; color: var(--rm-sub); }
        .la-chips b { color: var(--rm-ink); }
        .lv-nav { display: flex; gap: 6px; flex-wrap: wrap; margin-bottom: 14px; }
        .lv-nav a { padding: 6px 12px; border-radius: 999px; border: 1px solid var(--rm-line); background: #fff; color: #3c4b6b; font-size: .84rem; font-weight: 600; text-decoration: none; }
        .lv-nav a.on { background: var(--rm-brand-soft); border-color: #b9cbf3; color: var(--rm-brand); }
    </style>
</head>

<body class="rm">
    <?php include 'includes/header.php'; ?>
    <?php include 'inactive_session_expire_check.php'; ?>

    <main id="main" class="main">
        <div class="pagetitle">
            <h1><?php echo getPageTitle(); ?></h1>
            <?php echo generateDynamicBreadcrumb(); ?>
        </div>

        <section class="section">
            <?php if ($isAdmin): $lvq = $appid !== '' ? '?' . http_build_query(['who' => $appid, 'lyear' => $fyear]) : ''; ?>
                <div class="lv-nav">
                    <a href="leave_admin.php<?= $h($lvq) ?>"><i class="bi bi-calendar-plus"></i> Apply on behalf</a>
                    <a class="on" href="leaveallo.php"><i class="bi bi-gift"></i> Allocation</a>
                    <a href="leaveadjustment.php<?= $h($lvq) ?>"><i class="bi bi-sliders"></i> Adjustment</a>
                    <a href="leave_approval.php"><i class="bi bi-check2-square"></i> Approvals</a>
                </div>
            <?php endif; ?>
            <?php if ($flash): ?>
                <div class="alert alert-success alert-dismissible d-flex gap-2 align-items-start">
                    <i class="bi bi-check2-circle fs-5"></i>
                    <div><b><?= $h(lv_num(abs((float)$flash['days']))) ?> day<?= abs((float)$flash['days']) == 1 ? '' : 's' ?> of <?= $h($flash['type']) ?></b> <?= (float)$flash['days'] < 0 ? 'taken back from' : 'given to' ?> <?= $h($flash['name']) ?> (<?= $h($flash['who']) ?>) for <?= $h($flash['year']) ?>. Reference <b><?= $h($flash['id']) ?></b>.</div>
                    <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
                </div>
            <?php endif; ?>
            <?php if ($errors): ?>
                <div class="alert alert-danger"><div class="fw-semibold mb-1"><i class="bi bi-exclamation-triangle"></i> Not saved:</div><ul class="mb-0 ps-3"><?php foreach ($errors as $e): ?><li><?= $h($e) ?></li><?php endforeach; ?></ul></div>
            <?php endif; ?>

            <?php if ($isAdmin): ?>
                <div class="la-card">
                    <h2>Allocate leave</h2>
                    <div class="sub">Adds days to a person's balance. Use a minus number (e.g. −1) to correct a mistake.</div>
                    <form method="POST" action="leaveallo.php" class="la-form" autocomplete="off">
                        <input type="hidden" name="form-type" value="leaveallocation">
                        <div>
                            <label class="form-label" for="allo_applicantid">Associate / student ID *</label>
                            <input class="form-control" name="allo_applicantid" id="allo_applicantid" list="memberList" required placeholder="Type a name or ID" value="<?= $h($old['allo_applicantid'] ?? ($_GET['allo_applicantid'] ?? '')) ?>">
                            <div class="rm-meta mt-1" id="whoName">&nbsp;</div>
                        </div>
                        <div>
                            <label class="form-label" for="allo_daycount">Days *</label>
                            <input class="form-control" type="number" step="0.01" name="allo_daycount" id="allo_daycount" required value="<?= $h($old['allo_daycount'] ?? '') ?>">
                            <div class="rm-meta mt-1">&nbsp;</div>
                        </div>
                        <div>
                            <label class="form-label" for="allo_leavetype">Leave type *</label>
                            <select class="form-select" name="allo_leavetype" id="allo_leavetype" required>
                                <option value="">Choose…</option>
                                <?php foreach ($TYPES as $t): ?><option <?= ($old['allo_leavetype'] ?? '') === $t ? 'selected' : '' ?>><?= $t ?></option><?php endforeach; ?>
                            </select>
                            <div class="rm-meta mt-1">&nbsp;</div>
                        </div>
                        <div>
                            <label class="form-label" for="allo_academicyear">Leave year *</label>
                            <select class="form-select" name="allo_academicyear" id="allo_academicyear" required>
                                <?php foreach ($years as $y): ?><option <?= ($old['allo_academicyear'] ?? lv_current_year()) === $y ? 'selected' : '' ?>><?= $h($y) ?></option><?php endforeach; ?>
                            </select>
                            <div class="rm-meta mt-1">&nbsp;</div>
                        </div>
                        <div class="wide">
                            <label class="form-label" for="allo_remarks">Remarks</label>
                            <input class="form-control" name="allo_remarks" id="allo_remarks" maxlength="300" placeholder="e.g. Monthly credit for December" value="<?= $h($old['allo_remarks'] ?? '') ?>">
                            <div class="rm-meta mt-1">&nbsp;</div>
                        </div>
                        <div class="wide">
                            <button type="submit" class="btn btn-primary"><i class="bi bi-plus-lg"></i> Allocate</button>
                            <div class="rm-meta mt-1">&nbsp;</div>
                        </div>
                    </form>
                    <datalist id="memberList"><?php foreach ($members as $m): ?><option value="<?= $h($m['associatenumber']) ?>"><?= $h($m['fullname']) ?></option><?php endforeach; ?></datalist>
                </div>
            <?php endif; ?>

            <?php if ($bal): ?>
                <div class="rm-stats">
                    <?php foreach ([['Sick leave left', 'sl', 'bi-thermometer-half'], ['Casual leave left', 'cl', 'bi-sun']] as [$label, $k, $icon]): ?>
                        <div class="rm-stat"><i class="bi <?= $icon ?>"></i><div class="k"><?= $label ?></div><div class="v"><?= lv_num($bal[$k]) ?></div><div class="n"><?= lv_num($bal[$k . '_used']) ?> used of <?= lv_num($bal[$k . '_credit']) ?> credited</div></div>
                    <?php endforeach; ?>
                    <div class="rm-stat"><i class="bi bi-plus-circle"></i><div class="k">Sick allocated</div><div class="v"><?= lv_num($sum['Sick Leave']) ?></div><div class="n">In the entries below</div></div>
                    <div class="rm-stat"><i class="bi bi-plus-circle"></i><div class="k">Casual allocated</div><div class="v"><?= lv_num($sum['Casual Leave']) ?></div><div class="n">In the entries below</div></div>
                </div>
            <?php endif; ?>

            <div class="la-card">
                <form method="GET" class="la-filter">
                    <select name="allo_academicyear_search" class="form-select form-select-sm" aria-label="Leave year" <?= $idSearch !== '' ? 'disabled' : '' ?>>
                        <?php foreach ($years as $y): ?><option value="<?= $h($y) ?>" <?= $y === $fyear ? 'selected' : '' ?>>Leave year <?= $h($y) ?></option><?php endforeach; ?>
                    </select>
                    <?php if ($isAdmin): ?>
                        <input name="allo_applicantid" class="form-control form-control-sm" list="memberList" placeholder="Associate / student ID" value="<?= $h($appid) ?>" <?= $idSearch !== '' ? 'disabled' : '' ?>>
                    <?php endif; ?>
                    <span class="rm-meta">or</span>
                    <input name="leaveallocationid" class="form-control form-control-sm" placeholder="Allocation ID (RLA…)" value="<?= $h($idSearch) ?>">
                    <button class="btn btn-light btn-sm"><i class="bi bi-search"></i> Search</button>
                    <?php if ($idSearch !== '' || ($isAdmin && $appid !== '') || $fyear !== lv_current_year()): ?><a href="leaveallo.php" class="btn btn-link btn-sm">Clear</a><?php endif; ?>
                    <div class="la-chips ms-auto">
                        <span><b><?= count($rows) ?></b> entr<?= count($rows) === 1 ? 'y' : 'ies' ?></span>
                        <?php if (!$bal): ?><span>· Sick <b><?= lv_num($sum['Sick Leave']) ?></b></span><span>· Casual <b><?= lv_num($sum['Casual Leave']) ?></b> days</span><?php endif; ?>
                    </div>
                </form>

                <?php if (!$rows): ?>
                    <div class="rm-empty"><i class="bi bi-inbox"></i><?= $idSearch !== '' ? 'No allocation with ID ' . $h($idSearch) . '.' : 'No leave allocated in ' . $h($fyear) . ($isAdmin && $appid !== '' ? ' for ' . $h($appid) : '') . '.' ?></div>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="la-t">
                            <thead><tr><?php if ($isAdmin): ?><th>Person</th><?php endif; ?><th>Leave type</th><th class="text-end">Days</th><th>Year</th><th>Remarks</th><th>Allocated</th></tr></thead>
                            <tbody>
                                <?php foreach ($rows as $x): $d = (float)$x['allo_daycount']; ?>
                                    <tr>
                                        <?php if ($isAdmin): ?>
                                            <td><a href="?<?= $h(http_build_query(['allo_applicantid' => $x['allo_applicantid'], 'allo_academicyear_search' => $x['allo_academicyear']])) ?>" class="text-decoration-none fw-semibold"><?= $h($x['person_name'] ?: $x['allo_applicantid']) ?></a><div class="rm-meta"><?= $h($x['allo_applicantid']) ?></div></td>
                                        <?php endif; ?>
                                        <td><?= $h($x['allo_leavetype']) ?></td>
                                        <td class="text-end"><span class="la-days <?= $d < 0 ? 'neg' : '' ?>"><?= $d > 0 ? '+' : '' ?><?= lv_num($d) ?></span></td>
                                        <td><?= $h($x['allo_academicyear']) ?></td>
                                        <td><?= $x['allo_remarks'] !== null && $x['allo_remarks'] !== '' ? $h($x['allo_remarks']) : '<span class="rm-meta">–</span>' ?></td>
                                        <td style="white-space:nowrap"><?= $x['allo_date'] ? $h(date('d M Y, g:i a', strtotime($x['allo_date']))) : '' ?>
                                            <div class="rm-meta"><?= $x['allocatedbyid'] ? 'by ' . $h($x['allocated_by_name'] ?: $x['allocatedbyid']) . ' · ' : '' ?><?= $h($x['leaveallocationid']) ?></div></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>
        </section>
    </main>

    <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/js/bootstrap.bundle.min.js" integrity="sha384-kenU1KFdBIe4zVF0s0G1M5b4hcpxyD9F7jL+jjXkk+Q2h455rYXK/7HAuoJl+0I4" crossorigin="anonymous"></script>
    <script src="../assets_new/js/main.js"></script>
    <script>
        (function () {
            const who = document.getElementById('allo_applicantid');
            if (!who) return;
            const names = {};
            document.querySelectorAll('#memberList option').forEach(o => names[o.value.toUpperCase()] = o.textContent);
            const show = () => { const n = names[who.value.trim().toUpperCase()]; document.getElementById('whoName').innerHTML = n ? '<i class="bi bi-person-check"></i> ' + n.replace(/[<>&]/g, '') : '&nbsp;'; };
            who.addEventListener('input', show); show();
        })();
        // Typing an allocation ID searches by ID only, like the old checkbox did
        const idBox = document.querySelector('[name="leaveallocationid"]');
        idBox.addEventListener('input', () => document.querySelectorAll('.la-filter [name="allo_academicyear_search"], .la-filter [name="allo_applicantid"]').forEach(el => el.disabled = idBox.value.trim() !== ''));
    </script>
</body>

</html>
