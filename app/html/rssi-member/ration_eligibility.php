<?php
require_once __DIR__ . "/../../bootstrap.php";
include("../../util/login_util.php");
require_once __DIR__ . "/../../util/ui_util.php";
require_once __DIR__ . "/../../util/ration_util.php";

if (!isLoggedIn("aid")) {
    $_SESSION["login_redirect"] = $_SERVER["PHP_SELF"];
    $_SESSION["login_redirect_params"] = $_GET;
    header("Location: index.php");
    exit;
}
validation();
date_default_timezone_set('Asia/Kolkata');

/*
 * Ration eligibility (Admins and Offline Managers; rules: Admin). Rules and the order of the checks are explained in
 * util/ration_util.php. Monthly check → review (waive unpaid ID cards for chosen students) → "Create ration notice",
 * which opens Write notice (notice_compose.php) with the usual Hindi text and the eligible students' table ready to publish.
 * Every check that leads to a notice is kept in ration_runs. Needs migrations/ration_eligibility.sql.
 */
require_once __DIR__ . '/config/menu_config.php';
$h = fn($v) => htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');
$isAdmin = $role === 'Admin';
$canUse = $isAdmin || $role === 'Offline Manager' || (class_exists('MenuConfig') && MenuConfig::canAccessPage('ration_eligibility.php'));
if (!$canUse) { http_response_code(403); exit('You do not have access to this page.'); }
$ready = ra_ready($con);
$me = (string)$associatenumber;
$meName = (string)(($q = pg_query_params($con, "SELECT fullname FROM rssimyaccount_members WHERE associatenumber = $1", [$me])) && pg_num_rows($q) ? pg_fetch_result($q, 0, 0) : '');
$isYm = fn($v) => is_string($v) && preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $v);
$isD = fn($v) => is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) && strtotime($v);
$flash = $_SESSION['ra_flash'] ?? null; unset($_SESSION['ra_flash']);
$back = function (string $msg, bool $ok = true, string $tab = 'rules') { $_SESSION['ra_flash'] = [$ok, $msg]; header('Location: ration_eligibility.php?tab=' . $tab); exit; };

/* ------------------------------------------------------------ rules (Admin) */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array($_POST['action'] ?? '', ['set_save', 'set_delete', 'cats_save'], true)) {
    if (!$isAdmin) $back('Only an Admin can change the rules.', false);
    if (!$ready) $back('Please run migrations/ration_eligibility.sql first.', false);
    $a = $_POST['action'];
    if ($a === 'set_save') {
        $id = (int)($_POST['id'] ?? 0);
        $name = trim(mb_substr((string)($_POST['name'] ?? ''), 0, 80));
        $att = (float)($_POST['min_attendance'] ?? 0);
        $plans = array_values(array_intersect(ra_plans($con), (array)($_POST['plans'] ?? [])));
        if ($name === '' || $att < 0 || $att > 100) $back('Give the rule set a name and an attendance % between 0 and 100.', false);
        $p = [$name, $att, fl_pg_array($plans), !empty($_POST['require_fees']) ? 't' : 'f', !empty($_POST['require_id_card']) ? 't' : 'f', $me];
        $r = $id ? pg_query_params($con, "UPDATE ration_rule_sets SET name = $1, min_attendance = $2, plans = $3::text[], require_fees = $4, require_id_card = $5, updated_by = $6, updated_at = now() WHERE id = $7", array_merge($p, [$id]))
                 : pg_query_params($con, "INSERT INTO ration_rule_sets (name, min_attendance, plans, require_fees, require_id_card, updated_by) VALUES ($1, $2, $3::text[], $4, $5, $6)", $p);
        $back($r ? 'Rule set "' . $name . '" saved.' : 'Could not save the rule set.', (bool)$r);
    }
    if ($a === 'set_delete') {
        $r = pg_query_params($con, "DELETE FROM ration_rule_sets WHERE id = $1", [(int)($_POST['id'] ?? 0)]);
        $back($r ? 'Rule set deleted. Categories that used it are now "not eligible" until you choose another.' : 'Could not delete.', (bool)$r);
    }
    if ($a === 'cats_save') {
        $sets = ra_rule_sets($con);
        pg_query($con, 'BEGIN');
        $ok = true;
        foreach (ra_categories($con) as $c) {
            $v = (string)($_POST['cat'][$c] ?? '');
            if ($v === '') { $ok = $ok && pg_query_params($con, "DELETE FROM ration_category_rules WHERE category = $1", [$c]); continue; }
            $rid = $v === 'none' ? null : ((int)$v && isset($sets[(int)$v]) ? (int)$v : null);
            $ok = $ok && pg_query_params($con, "INSERT INTO ration_category_rules (category, rule_set_id, updated_by, updated_at) VALUES ($1, $2, $3, now())
                ON CONFLICT (category) DO UPDATE SET rule_set_id = EXCLUDED.rule_set_id, updated_by = EXCLUDED.updated_by, updated_at = now()", [$c, $rid, $me]);
        }
        pg_query($con, $ok ? 'COMMIT' : 'ROLLBACK');
        $back($ok ? 'Categories saved.' : 'Could not save the categories.', $ok);
    }
}

/* ------------------------------------------------------------ the check */
$src = $_SERVER['REQUEST_METHOD'] === 'POST' ? $_POST : $_GET;
$tab = in_array($_GET['tab'] ?? '', ['check', 'rules', 'history'], true) ? $_GET['tab'] : 'check';
$prevM = date('Y-m', strtotime('first day of last month'));
$rationYm = $isYm($src['ration_month'] ?? '') ? $src['ration_month'] : date('Y-m');
$attFrom = $isD($src['att_from'] ?? '') ? $src['att_from'] : $prevM . '-01';
$attTo = $isD($src['att_to'] ?? '') ? $src['att_to'] : date('Y-m-t', strtotime($prevM . '-01'));
if ($attFrom > $attTo) [$attFrom, $attTo] = [$attTo, $attFrom];
$feesYm = $isYm($src['fees_through'] ?? '') ? $src['fees_through'] : $rationYm;
// fees had to be paid on or before this date (payments made later still count as due); default the 20th of the ration month
$paidBy = $isD($src['fees_paid_by'] ?? '') ? $src['fees_paid_by'] : $rationYm . '-20';
$centre = preg_match('/^\d+$/', (string)($src['centre'] ?? '')) ? (string)$src['centre'] : '';
$waived = array_values(array_filter(array_map('strval', (array)($src['waive'] ?? []))));
// students marked eligible by hand: {student_id: {remark, by, by_name, at}} carried in the form between runs
$overrides = [];
foreach ((json_decode((string)($src['overrides'] ?? ''), true) ?: []) as $sid => $o) {
    $rem = trim(mb_substr((string)($o['remark'] ?? ''), 0, 300));
    if (!preg_match('/^[A-Za-z0-9_-]{1,30}$/', (string)$sid) || mb_strlen($rem) < 3) continue;
    $overrides[(string)$sid] = ['remark' => $rem, 'by' => (string)($o['by'] ?? $me), 'by_name' => mb_substr((string)($o['by_name'] ?? ''), 0, 80),
                                'at' => preg_match('/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}/', (string)($o['at'] ?? '')) ? (string)$o['at'] : date('Y-m-d H:i')];
}
$overJson = json_encode((object)$overrides, JSON_UNESCAPED_UNICODE);
$run = !empty($src['run']) && $ready;
$res = $run ? ra_check($con, $rationYm, $attFrom, $attTo, $feesYm, $centre, $waived, $paidBy, array_map(fn($o) => $o['remark'], $overrides)) : null;

// create the ration notice: keep the check, hand the text to Write notice
if ($run && ($_POST['action'] ?? '') === 'notice') {
    $elig = array_values(array_filter($res['rows'], fn($r) => $r['status'] === 'eligible'));
    $dist = $isD($_POST['dist_date'] ?? '') ? $_POST['dist_date'] : date('Y-m-t', strtotime($rationYm . '-01'));
    // time from the hour / minute / AM-PM pickers (all optional) -> "HH:MM"
    $hh = (int)($_POST['dist_h'] ?? 0); $mm = (int)($_POST['dist_m'] ?? 0); $ap = ($_POST['dist_ap'] ?? 'PM') === 'AM' ? 'AM' : 'PM';
    $time = ($hh >= 1 && $hh <= 12) ? sprintf('%02d:%02d', ($hh % 12) + ($ap === 'PM' ? 12 : 0), max(0, min(59, $mm))) : '';
    $lang = ($_POST['lang'] ?? 'hi') === 'en' ? 'en' : 'hi';
    $keep = array_map(fn($r) => ['id' => $r['id'], 'name' => $r['name'], 'class' => $r['class'], 'type' => $r['type'], 'attendance' => $r['att']]
        + ($r['override'] ? ['marked_eligible' => $overrides[$r['id']] + ['was' => $r['was']]] : []), $elig);
    $rr = pg_query_params($con, "INSERT INTO ration_runs (ration_month, att_from, att_to, fees_through, fees_paid_by, centre, waived_id_card, eligible, summary, created_by, overrides)
        VALUES ($1, $2, $3, $4, $5, NULLIF($6, ''), $7::text[], $8::jsonb, $9::jsonb, $10, $11::jsonb) RETURNING id",
        [$rationYm, $attFrom, $attTo, $feesYm, $paidBy, $centre, fl_pg_array($waived), json_encode($keep, JSON_UNESCAPED_UNICODE), json_encode($res['counts']), $me,
         $overrides ? $overJson : null]);
    $runId = $rr ? (int)pg_fetch_result($rr, 0, 0) : 0;
    $key = 'ration' . $runId . '_' . bin2hex(random_bytes(3));
    $_SESSION['nt_prefill'][$key] = ['category' => 'Public', 'subject' => ($lang === 'en' ? 'Ration distribution – ' : 'राशन वितरण – ') . date('F Y', strtotime($rationYm . '-01')),
        'body' => ra_notice_body($rationYm, $dist, $time, $elig, $lang), 'copy_to' => "Notice Board\nAnnouncement Portal", 'ration_run' => $runId];
    header('Location: notice_compose.php?prefill=' . urlencode($key));
    exit;
}

$sets = $ready ? ra_rule_sets($con) : [];
$catRule = $ready ? ra_category_rules($con) : [];
$cats = ra_categories($con);
$plans = ra_plans($con);
$centres = pg_fetch_all(pg_query($con, "SELECT id, name FROM office_locations WHERE is_active = true ORDER BY name")) ?: [];
$unset = array_values(array_filter($cats, fn($c) => !array_key_exists($c, $catRule)));
$history = $ready ? ra_q($con, "SELECT r.id, r.ration_month, r.att_from, r.att_to, r.fees_through, r.fees_paid_by, jsonb_array_length(r.eligible) AS n, r.created_at, r.notice_id,
        COALESCE(m.fullname, r.created_by) AS who, n.refnumber, n.url FROM ration_runs r LEFT JOIN rssimyaccount_members m ON m.associatenumber = r.created_by
        LEFT JOIN notice n ON n.noticeid = r.notice_id ORDER BY r.created_at DESC LIMIT 36") : [];
$why = ['eligible' => ['Eligible', 'ok'], 'attendance' => ['Attendance', 'bad'], 'plan' => ['Plan', 'bad'], 'fees' => ['Fees due', 'bad'],
        'id_card' => ['ID card unpaid', 'wait'], 'not_eligible_category' => ['Category not eligible', 'muted'], 'no_rule' => ['Category not set', 'muted']];
$inr = fn($n) => '₹' . number_format((float)$n, 0);
$mLabel = fn($ym) => date('F Y', strtotime($ym . '-01'));
?>
<!doctype html>
<html lang="en">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <?php include 'includes/meta.php' ?>
    <link href="../img/favicon.ico" rel="icon">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <link href="../assets_new/css/style.css?v=1.1.0" rel="stylesheet">
    <link href="../assets_new/css/rssi-modern.css?v=1.0.0" rel="stylesheet">
    <?= ui_css() ?>
    <style>
        /* two tidy rows: what to check (month, centre, attendance) and fees (up to, paid by) + Check */
        .re-form { padding: 14px 16px; display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 12px 14px; align-items: end; }
        .re-form > div { min-width: 0; }
        .re-form > div.wide { grid-column: span 2; }
        .re-form > div.go { grid-column: 4; justify-self: end; }
        @media (max-width: 767px) { .re-form { grid-template-columns: repeat(2, minmax(0, 1fr)); } .re-form > div.go { grid-column: 1 / -1; justify-self: stretch; } .re-form > div.go .btn { width: 100%; } }
        @media (max-width: 419px) { .re-form { grid-template-columns: 1fr; } .re-form > div.wide { grid-column: auto; } }
        .ui-t th.ck, .ui-t td.ck { width: 34px; padding-right: 0; }
        .re-sel { display: inline-flex; gap: 8px; align-items: center; font-size: .85rem; color: #374151; }
        .re-mk { font-size: .8rem; color: #374151; background: #f3f6fb; border-left: 3px solid #3567d6; border-radius: 4px; padding: 4px 8px; max-width: 280px; }
        .re-undo { border: 0; background: none; padding: 0; color: #b3261e; font-size: .78rem; text-decoration: underline; }
        .re-notice > div:nth-of-type(1) { flex: 1 1 240px; min-width: 0; }
        .re-seg { display: inline-flex; background: #f1f4f8; border-radius: 9px; padding: 3px; }
        .re-seg label { margin: 0; padding: 5px 12px; border-radius: 7px; font-size: .84rem; font-weight: 600; color: #4b5563; cursor: pointer; }
        .re-seg input { display: none; }
        .re-seg label:has(input:checked) { background: #fff; color: var(--rm-brand); box-shadow: 0 1px 2px rgba(15, 23, 42, .08); }
        .re-time { display: flex; align-items: center; gap: 4px; }
        .re-time .form-select { width: auto; padding-right: 26px; }
        .re-form .range { display: flex; gap: 6px; align-items: center; }
        .re-form .range .form-control { flex: 1 1 0; min-width: 0; }
        .re-form .range span { color: var(--rm-sub); font-size: .82rem; }
        .re-head { display: flex; align-items: center; gap: 10px; padding: 14px 16px 8px; flex-wrap: wrap; }
        .re-head h2 { font-size: 1rem; font-weight: 700; margin: 0; color: #1f2937; }
        .re-tools { display: flex; gap: 8px; padding: 0 16px 10px; align-items: center; flex-wrap: wrap; }
        .re-seg { display: inline-flex; background: #eef1f5; border-radius: 9px; padding: 3px; }
        .re-seg button { border: 0; background: none; padding: 5px 12px; border-radius: 7px; font-size: .84rem; font-weight: 600; color: var(--rm-sub); }
        .re-seg button.on { background: #fff; color: var(--rm-brand); box-shadow: 0 1px 2px rgba(15, 23, 42, .08); }
        table.ui-t td .meta { font-size: .76rem; color: var(--rm-sub); }
        table.ui-t td.why { font-size: .8rem; color: #4b5563; }
        .re-note { border-left: 3px solid #f0a330; background: #fffaf0; padding: 10px 14px; border-radius: 0 10px 10px 0; font-size: .88rem; }
        .re-notice { padding: 14px 16px; display: flex; gap: 12px; align-items: end; flex-wrap: wrap; border-top: 1px solid var(--rm-line); background: #fafbfd; }
        .re-rules td, .re-rules th { vertical-align: middle; }
        .re-cats { display: grid; grid-template-columns: repeat(auto-fill, minmax(240px, 1fr)); gap: 10px 16px; padding: 4px 16px 16px; }
        .re-cats label { font-size: .84rem; font-weight: 600; color: #374151; margin-bottom: 3px; display: block; }
    </style>
</head>

<body class="rm">
    <?php include 'includes/header.php'; ?>
    <?php include 'inactive_session_expire_check.php'; ?>

    <main id="main" class="main">
        <div class="pagetitle">
            <h1>Ration eligibility</h1>
            <nav><ol class="breadcrumb"><li class="breadcrumb-item"><a href="home.php">Home</a></li><li class="breadcrumb-item active">Ration eligibility</li></ol></nav>
        </div>

        <section class="section">
            <?php if (!$ready): ?><div class="alert alert-warning">Please run <code>migrations/ration_eligibility.sql</code> first.</div><?php endif; ?>
            <?php if ($flash): ?><div class="alert alert-<?= $flash[0] ? 'success' : 'danger' ?> py-2"><?= $h($flash[1]) ?></div><?php endif; ?>

            <div class="ui-card mb-3">
                <div class="ui-tabs">
                    <a href="?tab=check" class="<?= $tab === 'check' ? 'on' : '' ?>">Monthly check</a>
                    <a href="?tab=rules" class="<?= $tab === 'rules' ? 'on' : '' ?>">Rules<?php if ($unset): ?><span class="cnt" title="Categories without a rule"><?= count($unset) ?></span><?php endif; ?></a>
                    <a href="?tab=history" class="<?= $tab === 'history' ? 'on' : '' ?>">Past checks<span class="cnt"><?= count($history) ?></span></a>
                </div>

                <?php if ($tab === 'check'): ?>
                    <form method="post" id="reForm" class="re-form">
                        <input type="hidden" name="run" value="1">
                        <div><label class="form-label" for="rm">Ration month</label><input type="month" class="form-control" id="rm" name="ration_month" value="<?= $h($rationYm) ?>" required></div>
                        <div><label class="form-label" for="ce">Centre</label>
                            <select class="form-select" id="ce" name="centre"><option value="">All centres</option><?php foreach ($centres as $c): ?><option value="<?= (int)$c['id'] ?>" <?= $centre === (string)$c['id'] ? 'selected' : '' ?>><?= $h($c['name']) ?></option><?php endforeach; ?></select></div>
                        <div class="wide"><label class="form-label">Attendance from – to</label>
                            <div class="range"><input type="date" class="form-control" name="att_from" value="<?= $h($attFrom) ?>" required aria-label="Attendance from"><span>to</span><input type="date" class="form-control" name="att_to" value="<?= $h($attTo) ?>" required aria-label="Attendance to"></div></div>
                        <div><label class="form-label" for="ft">Fees cleared up to</label><input type="month" class="form-control" id="ft" name="fees_through" value="<?= $h($feesYm) ?>" required></div>
                        <div><label class="form-label" for="fb">Paid on or before</label><input type="date" class="form-control" id="fb" name="fees_paid_by" value="<?= $h($paidBy) ?>" required></div>
                        <div class="go"><button class="btn btn-primary" type="submit" <?= $ready ? '' : 'disabled' ?> id="reRun"><i class="bi bi-play-circle"></i> Check</button></div>
                        <?php foreach ($waived as $w): ?><input type="hidden" name="waive[]" value="<?= $h($w) ?>"><?php endforeach; ?>
                        <input type="hidden" name="overrides" id="reOver" value="<?= $h($overJson) ?>">
                    </form>
                <?php endif; ?>
            </div>

            <?php if ($tab === 'check'): ?>
                <?php if (!$res): ?>
                    <div class="ui-card"><div class="rm-empty py-5"><i class="bi bi-basket d-block mb-2" style="font-size:2rem"></i>Choose the ration month, the attendance dates and the month fees must be cleared up to, then press <b>Check</b>.
                        <?php if ($unset): ?><div class="mt-2 ui-sub"><?= count($unset) ?> categor<?= count($unset) === 1 ? 'y has' : 'ies have' ?> no rule yet (<?= $h(implode(', ', $unset)) ?>) – set them under <a href="?tab=rules">Rules</a>.</div><?php endif; ?></div></div>
                <?php else: $c = $res['counts']; ?>
                    <div class="rm-stats">
                        <div class="rm-stat hl"><i class="bi bi-basket"></i><div class="k">Eligible</div><div class="v"><?= $c['eligible'] ?></div><div class="n">of <?= $c['all'] ?> active students<?= $c['overridden'] ? ' · ' . $c['overridden'] . ' marked by hand' : '' ?></div></div>
                        <div class="rm-stat"><i class="bi bi-calendar-x"></i><div class="k">Attendance / plan</div><div class="v"><?= $c['attendance'] ?> / <?= $c['plan'] ?></div><div class="n">Not eligible – first reason</div></div>
                        <div class="rm-stat"><i class="bi bi-cash-coin"></i><div class="k">Fees due</div><div class="v"><?= $c['fees'] ?></div><div class="n">Up to <?= $h($mLabel($feesYm)) ?></div></div>
                        <div class="rm-stat"><i class="bi bi-person-vcard"></i><div class="k">ID card unpaid</div><div class="v"><?= $c['id_card'] ?></div><div class="n"><?= $c['waived'] ? $c['waived'] . ' waived · ' : '' ?><?= $c['not_eligible_category'] + $c['no_rule'] ?> in categories without ration</div></div>
                    </div>

                    <?php $idOnly = array_values(array_filter($res['rows'], fn($r) => $r['id_only'])); if ($idOnly): ?>
                        <div class="re-note mb-3"><b><?= count($idOnly) ?> student<?= count($idOnly) === 1 ? ' is' : 's are' ?> held back only by an unpaid Reissue card in an open ID card batch.</b>
                            Tick <i>Waive</i> on the ones who should still get ration this month, then press <b>Apply</b>. Waiving here doesn't change the ID card order.</div>
                    <?php endif; ?>

                    <div class="ui-card mb-3">
                        <div class="re-head"><h2><?= $h($mLabel($rationYm)) ?></h2><span class="ui-sub">Attendance <?= $h(date('j M', strtotime($attFrom))) ?> – <?= $h(date('j M Y', strtotime($attTo))) ?> · fees cleared up to <?= $h($mLabel($feesYm)) ?><?= $centre !== '' ? ' · ' . $h(array_column($centres, 'name', 'id')[$centre] ?? '') : '' ?></span></div>
                        <div class="re-tools">
                            <div class="re-seg" role="tablist">
                                <button type="button" class="on" data-show="eligible">Eligible (<?= $c['eligible'] ?>)</button>
                                <button type="button" data-show="not">Not eligible (<?= $c['all'] - $c['eligible'] ?>)</button>
                                <?php if ($c['overridden']): ?><button type="button" data-show="marked">Marked eligible (<?= $c['overridden'] ?>)</button><?php endif; ?>
                                <?php if ($idOnly): ?><button type="button" data-show="idonly">ID card only (<?= count($idOnly) ?>)</button><?php endif; ?>
                                <button type="button" data-show="all">All (<?= $c['all'] ?>)</button>
                            </div>
                            <input type="search" class="form-control form-control-sm" id="reFind" placeholder="Find a student" style="max-width:240px">
                            <span class="re-sel ms-auto" id="reSel" hidden><span id="reSelN"></span> selected
                                <button type="button" class="btn btn-sm btn-primary" id="reMark"><i class="bi bi-check2-circle"></i> Mark eligible</button>
                                <button type="button" class="btn btn-sm btn-light" id="reClear">Clear</button></span>
                            <button type="button" class="btn btn-sm btn-outline-primary" id="reApply" hidden><i class="bi bi-arrow-repeat"></i> Apply waivers</button>
                        </div>
                        <div class="table-responsive">
                            <table class="ui-t" id="reTable">
                                <thead><tr><th class="ck"><input type="checkbox" class="form-check-input" id="reAll" title="Select all not eligible students shown" aria-label="Select all"></th><th>Student</th><th>Class / type</th><th>Category</th><th class="num">Attendance</th><th class="num">Fees due</th><th>ID card</th><th>Result</th></tr></thead>
                                <tbody>
                                    <?php foreach ($res['rows'] as $r): [$wl, $wc] = $why[$r['status']];
                                        $grp = $r['status'] === 'eligible' ? 'eligible' : 'not'; ?>
                                        <tr data-g="<?= $grp ?>" data-marked="<?= $r['override'] ? 1 : 0 ?>" data-idonly="<?= $r['id_only'] ? 1 : 0 ?>" data-find="<?= $h(mb_strtolower($r['id'] . ' ' . $r['name'])) ?>">
                                            <td class="ck"><?php if ($grp === 'not'): ?><input type="checkbox" class="form-check-input re-pick" value="<?= $h($r['id']) ?>" data-name="<?= $h($r['name']) ?>" aria-label="Select <?= $h($r['name']) ?>"><?php endif; ?></td>
                                            <td><?= $h($r['name']) ?><div class="meta"><?= $h($r['id']) ?></div></td>
                                            <td><?= $h($r['class']) ?><div class="meta"><?= $h($r['type'] ?: 'No active plan') ?></div></td>
                                            <td><?= $h($r['category']) ?><div class="meta"><?= $h($r['rule'] ?? '') ?></div></td>
                                            <td class="num<?= in_array('attendance', $r['fails'], true) ? ' text-danger' : '' ?>"><?= $r['att'] === null ? ($r['rule'] ? '<span class="meta">no class days</span>' : '') : $h(rtrim(rtrim(number_format($r['att'], 2), '0'), '.')) . '%' ?></td>
                                            <td class="num<?= in_array('fees', $r['fails'], true) ? ' text-danger' : '' ?>"><?= $r['rule'] ? ($r['due'] > 0.009 ? $inr($r['due']) : '<span class="meta">clear</span>') : '' ?><?php if ($r['rule'] && !empty($r['paid_late'])): ?><div class="meta"><?= $inr($r['paid_late']) ?> paid after <?= $h(date('j M', strtotime($paidBy))) ?></div><?php endif; ?></td>
                                            <td><?php if ($r['idcard'] !== ''): ?><span class="<?= in_array('id_card', $r['fails'], true) ? 'text-danger' : 'meta' ?>"><?= $h($r['idcard']) ?></span>
                                                    <?php if ($r['id_only'] || $r['waived']): ?><div><label class="small"><input type="checkbox" class="form-check-input re-waive" value="<?= $h($r['id']) ?>" <?= $r['waived'] ? 'checked' : '' ?>> Waive</label></div><?php endif; ?>
                                                <?php endif; ?></td>
                                            <td class="why"><span class="rm-pill <?= $wc ?>"><?= $h($wl) ?></span>
                                                <?php if (count($r['fails']) > 1 && !$r['override']): ?><div class="meta mt-1">also <?= $h(implode(', ', array_map(fn($f) => strtolower($why[$f][0]), array_slice($r['fails'], 1)))) ?></div><?php endif; ?>
                                                <?php if ($r['waived'] && $r['status'] === 'eligible' && !$r['override']): ?><div class="meta mt-1">ID card waived</div><?php endif; ?>
                                                <?php if ($r['override']): $o = $overrides[$r['id']]; ?>
                                                    <div class="re-mk mt-1"><b>Marked eligible</b> (missed: <?= $h(implode(', ', array_map(fn($f) => strtolower($why[$f][0]), $r['fails'] ?: [$r['was']]))) ?>)<br><?= $h($o['remark']) ?>
                                                        <div class="meta"><?= $h($o['by_name'] ?: $o['by']) ?> · <?= $h(date('j M, g:i a', strtotime($o['at']))) ?> · <button type="button" class="re-undo" data-id="<?= $h($r['id']) ?>">Undo</button></div></div>
                                                <?php endif; ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                        <form method="post" class="re-notice" id="reNoticeForm">
                            <input type="hidden" name="run" value="1"><input type="hidden" name="action" value="notice">
                            <?php foreach (['ration_month' => $rationYm, 'att_from' => $attFrom, 'att_to' => $attTo, 'fees_through' => $feesYm, 'fees_paid_by' => $paidBy, 'centre' => $centre] as $k => $v): ?><input type="hidden" name="<?= $k ?>" value="<?= $h($v) ?>"><?php endforeach; ?>
                            <?php foreach ($waived as $w): ?><input type="hidden" name="waive[]" value="<?= $h($w) ?>"><?php endforeach; ?>
                            <input type="hidden" name="overrides" value="<?= $h($overJson) ?>">
                            <div><b>Ration notice</b><div class="ui-sub">Opens Write notice with the usual text and the <?= $c['eligible'] ?> eligible students – check it there and publish.</div></div>
                            <div><label class="form-label d-block">Language</label>
                                <div class="re-seg"><label><input type="radio" name="lang" value="hi" checked>हिंदी</label><label><input type="radio" name="lang" value="en">English</label></div></div>
                            <div><label class="form-label" for="dd">Distribution date</label><input type="date" class="form-control" id="dd" name="dist_date" value="<?= $h(date('Y-m-t', strtotime($rationYm . '-01'))) ?>" required></div>
                            <div><label class="form-label" for="dth">Time <span class="ui-sub">(optional)</span></label>
                                <div class="re-time"><select class="form-select" id="dth" name="dist_h" aria-label="Hour"><option value="">--</option><?php for ($i = 1; $i <= 12; $i++): ?><option><?= $i ?></option><?php endfor; ?></select>
                                    <span>:</span><select class="form-select" name="dist_m" aria-label="Minutes"><?php foreach (['00', '15', '30', '45'] as $m): ?><option><?= $m ?></option><?php endforeach; ?></select>
                                    <select class="form-select" name="dist_ap" aria-label="AM or PM"><option>AM</option><option selected>PM</option></select></div></div>
                            <div><button class="btn btn-primary" <?= $c['eligible'] ? '' : 'disabled' ?>><i class="bi bi-file-earmark-text"></i> Create ration notice</button></div>
                        </form>
                    </div>
                <?php endif; ?>

            <?php elseif ($tab === 'rules'): ?>
                <div class="ui-card mb-3">
                    <div class="re-head"><h2>Rule sets</h2><span class="ui-sub">A rule set can be shared by several categories.</span>
                        <?php if ($isAdmin): ?><button type="button" class="btn btn-sm btn-primary ms-auto" data-bs-toggle="modal" data-bs-target="#setModal" data-set="{}"><i class="bi bi-plus-lg"></i> Add rule set</button><?php endif; ?></div>
                    <div class="table-responsive">
                        <table class="ui-t re-rules">
                            <thead><tr><th>Name</th><th class="num">Min. attendance</th><th>Payment plans</th><th>Fees cleared</th><th>ID card paid</th><th>Used by</th><?php if ($isAdmin): ?><th></th><?php endif; ?></tr></thead>
                            <tbody>
                                <?php if (!$sets): ?><tr><td colspan="7"><div class="rm-empty">No rule sets yet.</div></td></tr><?php endif; ?>
                                <?php foreach ($sets as $s): $used = array_keys(array_filter($catRule, fn($v) => $v === (int)$s['id'])); ?>
                                    <tr><td><b><?= $h($s['name']) ?></b></td><td class="num"><?= $h(rtrim(rtrim(number_format($s['min_attendance'], 2), '0'), '.')) ?>%</td>
                                        <td><?= $s['plans'] ? $h(implode(', ', $s['plans'])) : '<span class="ui-sub">Any plan</span>' ?></td>
                                        <td><?= $s['require_fees'] ? 'Required' : '<span class="ui-sub">Not checked</span>' ?></td>
                                        <td><?= $s['require_id_card'] ? 'Required' : '<span class="ui-sub">Not checked</span>' ?></td>
                                        <td><?= $used ? $h(implode(', ', $used)) : '<span class="ui-sub">–</span>' ?></td>
                                        <?php if ($isAdmin): ?><td class="text-end text-nowrap">
                                            <button type="button" class="btn btn-sm btn-light" data-bs-toggle="modal" data-bs-target="#setModal" data-set="<?= $h(json_encode($s)) ?>"><i class="bi bi-pencil"></i></button>
                                            <form method="post" class="d-inline" onsubmit="return confirm('Delete this rule set?')"><input type="hidden" name="action" value="set_delete"><input type="hidden" name="id" value="<?= (int)$s['id'] ?>"><button class="btn btn-sm btn-light text-danger"><i class="bi bi-trash"></i></button></form>
                                        </td><?php endif; ?></tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
                <form method="post" class="ui-card mb-4">
                    <input type="hidden" name="action" value="cats_save">
                    <div class="re-head"><h2>Categories</h2><span class="ui-sub">Choose the rule set for each category, or mark it not eligible.</span></div>
                    <div class="re-cats">
                        <?php foreach ($cats as $c): $v = array_key_exists($c, $catRule) ? ($catRule[$c] === null ? 'none' : (string)$catRule[$c]) : ''; ?>
                            <div><label for="cat_<?= $h(md5($c)) ?>"><?= $h($c) ?></label>
                                <select class="form-select form-select-sm" id="cat_<?= $h(md5($c)) ?>" name="cat[<?= $h($c) ?>]" <?= $isAdmin ? '' : 'disabled' ?>>
                                    <option value="" <?= $v === '' ? 'selected' : '' ?>>Not set</option>
                                    <option value="none" <?= $v === 'none' ? 'selected' : '' ?>>Not eligible for ration</option>
                                    <?php foreach ($sets as $s): ?><option value="<?= (int)$s['id'] ?>" <?= $v === (string)$s['id'] ? 'selected' : '' ?>><?= $h($s['name']) ?></option><?php endforeach; ?>
                                </select></div>
                        <?php endforeach; ?>
                    </div>
                    <?php if ($isAdmin): ?><div class="px-3 pb-3"><button class="btn btn-primary" <?= $ready ? '' : 'disabled' ?>>Save categories</button></div><?php endif; ?>
                </form>

            <?php else: ?>
                <div class="ui-card mb-4">
                    <div class="re-head"><h2>Past checks</h2><span class="ui-sub">Each check that produced a ration notice.</span></div>
                    <div class="table-responsive">
                        <table class="ui-t">
                            <thead><tr><th>Month</th><th>Attendance</th><th>Fees up to</th><th class="num">Eligible</th><th>Checked by</th><th>Notice</th></tr></thead>
                            <tbody>
                                <?php if (!$history): ?><tr><td colspan="6"><div class="rm-empty">No checks yet.</div></td></tr><?php endif; ?>
                                <?php foreach ($history as $x): ?>
                                    <tr><td><b><?= $h($mLabel($x['ration_month'])) ?></b></td><td><?= $h(date('j M', strtotime($x['att_from']))) ?> – <?= $h(date('j M Y', strtotime($x['att_to']))) ?></td>
                                        <td><?= $h($mLabel($x['fees_through'])) ?><?php if (!empty($x['fees_paid_by'])): ?><div class="meta ui-sub">paid by <?= $h(date('j M Y', strtotime($x['fees_paid_by']))) ?></div><?php endif; ?></td><td class="num"><?= (int)$x['n'] ?></td>
                                        <td><?= $h($x['who']) ?><div class="meta ui-sub"><?= $h(date('j M Y, g:i a', strtotime($x['created_at']))) ?></div></td>
                                        <td><?= $x['url'] ? '<a href="' . $h($x['url']) . '" target="_blank" rel="noopener">' . $h($x['refnumber']) . '</a>' : '<span class="ui-sub">Not published</span>' ?></td></tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            <?php endif; ?>
        </section>
    </main>

    <?php if ($isAdmin && $tab === 'rules'): ?>
        <div class="modal fade" id="setModal" tabindex="-1" aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered"><form method="post" class="modal-content">
                <input type="hidden" name="action" value="set_save"><input type="hidden" name="id" id="sId">
                <div class="modal-header"><h5 class="modal-title" id="sTitle">Rule set</h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
                <div class="modal-body">
                    <label class="form-label" for="sName">Name</label><input class="form-control mb-2" id="sName" name="name" maxlength="80" required placeholder="e.g. Kalpana Buds – Premium">
                    <label class="form-label" for="sAtt">Minimum attendance %</label><input type="number" class="form-control mb-2" id="sAtt" name="min_attendance" min="0" max="100" step="0.01" required value="75">
                    <div class="form-label">Payment plans allowed <span class="ui-sub">(none ticked = any plan)</span></div>
                    <div class="d-flex flex-wrap gap-3 mb-2"><?php foreach ($plans as $pl): ?><label class="small"><input type="checkbox" class="form-check-input me-1 s-plan" name="plans[]" value="<?= $h($pl) ?>"><?= $h($pl) ?></label><?php endforeach; ?></div>
                    <div class="form-check"><input class="form-check-input" type="checkbox" id="sFees" name="require_fees" value="1" checked><label class="form-check-label" for="sFees">Fees must be cleared (up to the month and by the date chosen in the check)</label></div>
                    <div class="form-check"><input class="form-check-input" type="checkbox" id="sId2" name="require_id_card" value="1" checked><label class="form-check-label" for="sId2">No unpaid Reissue card in an open ID card batch (can be waived per student in the check)</label></div>
                </div>
                <div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button class="btn btn-primary">Save</button></div>
            </form></div>
        </div>
    <?php endif; ?>

    <div class="modal fade" id="markModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered"><div class="modal-content">
            <div class="modal-header"><h5 class="modal-title">Mark eligible</h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
            <div class="modal-body">
                <p class="mb-1" id="mkWho"></p>
                <div class="ui-sub mb-3">They will get ration this month and appear in the notice. Their checks still show what they missed, and the remarks are kept with the check.</div>
                <label class="form-label" for="mkRem">Remarks *</label>
                <textarea class="form-control" id="mkRem" rows="3" maxlength="300" placeholder="e.g. Absent due to illness – medical note seen by the centre in-charge"></textarea>
                <div class="text-danger small mt-1" id="mkErr"></div>
            </div>
            <div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button type="button" class="btn btn-primary" id="mkGo">Mark eligible and re-check</button></div>
        </div></div>
    </div>

    <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script src="../assets_new/js/main.js"></script>
    <script>
        (function() {
            const $ = id => document.getElementById(id);
            if ($('reForm')) $('reForm').addEventListener('submit', () => { $('reRun').disabled = true; $('reRun').innerHTML = '<span class="spinner-border spinner-border-sm"></span> Checking…'; });
            // list filters
            const tbl = $('reTable');
            if (tbl) {
                let show = 'eligible';
                const draw = () => {
                    const q = $('reFind').value.trim().toLowerCase();
                    tbl.querySelectorAll('tbody tr').forEach(tr => {
                        const g = show === 'all' || (show === 'idonly' ? tr.dataset.idonly === '1' : show === 'marked' ? tr.dataset.marked === '1' : tr.dataset.g === show);
                        tr.style.display = g && (!q || tr.dataset.find.includes(q)) ? '' : 'none';
                    });
                };
                document.querySelectorAll('[data-show]').forEach(b => b.addEventListener('click', () => { document.querySelectorAll('[data-show]').forEach(x => x.classList.toggle('on', x === b)); show = b.dataset.show; draw(); }));
                $('reFind').addEventListener('input', draw);
                draw();
                // waivers: re-run the check with the ticked students
                const start = [...document.querySelectorAll('.re-waive:checked')].map(c => c.value).sort().join(',');
                document.addEventListener('change', e => {
                    if (!e.target.classList.contains('re-waive')) return;
                    $('reApply').hidden = [...document.querySelectorAll('.re-waive:checked')].map(c => c.value).sort().join(',') === start;
                });
                // mark not-eligible students eligible (one or many), with remarks; re-runs the check
                const ME = <?= json_encode(['id' => $me, 'name' => $meName]) ?>;
                const over = () => { try { return JSON.parse($('reOver').value || '{}') || {}; } catch (e) { return {}; } };
                const rerun = o => { $('reOver').value = JSON.stringify(o); $('reForm').requestSubmit(); };
                const picks = () => [...document.querySelectorAll('.re-pick:checked')];
                const sel = () => { const n = picks().length; $('reSel').hidden = !n; $('reSelN').textContent = n; };
                document.addEventListener('change', e => { if (e.target.classList.contains('re-pick')) sel(); });
                $('reAll').addEventListener('change', e => {
                    document.querySelectorAll('.re-pick').forEach(c => { if (c.closest('tr').style.display !== 'none') c.checked = e.target.checked; });
                    sel();
                });
                $('reClear').addEventListener('click', () => { document.querySelectorAll('.re-pick, #reAll').forEach(c => c.checked = false); sel(); });
                $('reMark').addEventListener('click', () => {
                    const p = picks(); if (!p.length) return;
                    const names = p.map(c => c.dataset.name);
                    $('mkWho').innerHTML = '<b>' + p.length + ' student' + (p.length === 1 ? '' : 's') + ':</b> ' + names.slice(0, 8).map(n => n.replace(/[&<>"]/g, '')).join(', ') + (names.length > 8 ? ' and ' + (names.length - 8) + ' more' : '');
                    $('mkRem').value = ''; $('mkErr').textContent = '';
                    bootstrap.Modal.getOrCreateInstance($('markModal')).show();
                });
                $('mkGo').addEventListener('click', () => {
                    const rem = $('mkRem').value.trim();
                    if (rem.length < 3) { $('mkErr').textContent = 'Please write why they should get ration.'; $('mkRem').focus(); return; }
                    const o = over(), at = new Date(), pad = n => String(n).padStart(2, '0');
                    const stamp = at.getFullYear() + '-' + pad(at.getMonth() + 1) + '-' + pad(at.getDate()) + ' ' + pad(at.getHours()) + ':' + pad(at.getMinutes());
                    picks().forEach(c => o[c.value] = { remark: rem, by: ME.id, by_name: ME.name, at: stamp });
                    $('mkGo').disabled = true; $('mkGo').innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Re-checking…';
                    rerun(o);
                });
                document.querySelectorAll('.re-undo').forEach(b => b.addEventListener('click', () => {
                    if (!confirm('Remove "marked eligible" for this student? The normal checks decide again.')) return;
                    const o = over(); delete o[b.dataset.id]; rerun(o);
                }));
                $('reApply').addEventListener('click', () => {
                    const f = $('reForm');
                    f.querySelectorAll('input[name="waive[]"]').forEach(i => i.remove());
                    document.querySelectorAll('.re-waive:checked').forEach(c => { const i = document.createElement('input'); i.type = 'hidden'; i.name = 'waive[]'; i.value = c.value; f.append(i); });
                    f.requestSubmit();
                });
            }
            // rule set modal
            const m = $('setModal');
            if (m) m.addEventListener('show.bs.modal', e => {
                const s = JSON.parse(e.relatedTarget.dataset.set || '{}');
                $('sTitle').textContent = s.id ? 'Edit rule set' : 'Add rule set';
                $('sId').value = s.id || ''; $('sName').value = s.name || ''; $('sAtt').value = s.min_attendance ?? 75;
                document.querySelectorAll('.s-plan').forEach(c => c.checked = (s.plans || []).includes(c.value));
                $('sFees').checked = s.id ? !!s.require_fees : true; $('sId2').checked = s.id ? !!s.require_id_card : true;
            });
        })();
    </script>
</body>

</html>
