<?php
require_once __DIR__ . "/../../bootstrap.php";
include("../../util/login_util.php");
require_once __DIR__ . "/../../util/salary_calc.php";

if (!isLoggedIn("aid")) {
    $_SESSION["login_redirect"] = $_SERVER["PHP_SELF"];
    $_SESSION["login_redirect_params"] = $_GET;
    header("Location: index.php");
    exit;
}
validation();

$h = fn($v) => htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');
$rs = fn($v) => '₹' . number_format((float)$v, 0);
$isAdmin = ($role ?? '') === 'Admin';

// Does the database have the new columns / template table yet? (migrations/salary_formula.sql)
$hasCol = function ($table, $col) use ($con) {
    $r = pg_query_params($con, "SELECT 1 FROM information_schema.columns WHERE table_name = $1 AND column_name = $2", [$table, $col]);
    return $r && pg_num_rows($r) > 0;
};
$hasConfigCol = $hasCol('salary_structures', 'calc_config');
$hasGrossCol = $hasCol('salary_structures', 'monthly_gross');
$hasTemplates = pg_fetch_result(pg_query($con, "SELECT (to_regclass('public.salary_templates') IS NOT NULL)::int"), 0, 0) === '1';

// Component types and the component list (payroll uses these names)
$types = pg_fetch_all(pg_query($con, "SELECT id, name, component_type FROM salary_component_types WHERE is_active = TRUE ORDER BY display_order")) ?: [];
$typeById = [];
foreach ($types as $t) $typeById[(int)$t['id']] = $t;
$masters = pg_fetch_all(pg_query($con, "SELECT mc.id, mc.name, mc.component_type_id, ct.component_type
    FROM salary_components_master mc JOIN salary_component_types ct ON ct.id = mc.component_type_id
    WHERE mc.is_active = TRUE ORDER BY ct.display_order, mc.name")) ?: [];
$masterByName = [];
foreach ($masters as $m) $masterByName[strtolower($m['name'])] = $m;
$deductTypeIds = array_map('intval', array_keys(array_filter($typeById, fn($t) => $t['component_type'] === 'Deduction')));

function ss_flash($type, $msg)
{
    $_SESSION[$type === 'ok' ? 'success_message' : 'error_message'] = $msg;
}

// ---------------- Actions ----------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    $back = 'salary_structure.php' . (!empty($_POST['associate_number']) ? '?associate_number=' . urlencode($_POST['associate_number']) : '');

    if ($action === 'save_structure') {
        $assoc = trim((string)($_POST['associate_number'] ?? ''));
        $name = trim((string)($_POST['structure_name'] ?? ''));
        $from = (string)($_POST['effective_from'] ?? '');
        $till = (string)($_POST['effective_till'] ?? '');
        $gross = (float)($_POST['monthly_gross'] ?? 0);
        $endPrev = !empty($_POST['end_previous']);
        $calc = sc_calculate(json_decode((string)($_POST['config'] ?? ''), true) ?: [], $gross);
        $err = null;
        $okDate = fn($d) => (bool)DateTime::createFromFormat('!Y-m-d', $d);
        if ($assoc === '' || !pg_fetch_assoc(pg_query_params($con, "SELECT 1 FROM rssimyaccount_members WHERE associatenumber = $1", [$assoc]))) $err = 'Please choose an associate.';
        elseif ($name === '') $err = 'Please give the structure a name.';
        elseif (!$okDate($from)) $err = 'Please choose the "effective from" date.';
        elseif ($till !== '' && (!$okDate($till) || $till < $from)) $err = '"Effective till" must be after "effective from".';
        elseif ($calc['totals']['has_pct'] && $gross <= 0) $err = 'Please enter the monthly gross salary.';
        elseif ($calc['totals']['gross_monthly'] <= 0) $err = 'The structure has no monthly pay.';
        elseif ($calc['totals']['pct_total'] > 0 && abs($calc['totals']['pct_total'] - 100) > 0.001) $err = 'The % items add up to ' . $calc['totals']['pct_total'] . '%. They must add up to exactly 100%.';
        elseif (!$calc['lines']) $err = 'Add at least one component.';
        if ($err) {
            ss_flash('err', $err);
            header("Location: $back");
            exit;
        }
        pg_query($con, "BEGIN");
        try {
            if ($endPrev) {
                $prevEnd = date('Y-m-d', strtotime($from . ' -1 day'));
                $r = pg_query_params($con, "UPDATE salary_structures SET effective_till = $1
                    WHERE associate_number = $2 AND effective_from < $3 AND (effective_till IS NULL OR effective_till >= $3)", [$prevEnd, $assoc, $from]);
                if (!$r) throw new Exception(pg_last_error($con));
            }
            $cols = 'associate_number, structure_name, ctc_amount, effective_from, effective_till, created_by';
            $vals = [$assoc, $name, $calc['totals']['ctc_annual'], $from, $till !== '' ? $till : null, $associatenumber];
            if ($hasConfigCol) { $cols .= ', calc_config'; $vals[] = json_encode($calc['config']); }
            if ($hasGrossCol) { $cols .= ', monthly_gross'; $vals[] = $calc['totals']['gross_monthly']; }
            $ph = implode(', ', array_map(fn($i) => '$' . $i, range(1, count($vals))));
            $r = pg_query_params($con, "INSERT INTO salary_structures ($cols) VALUES ($ph) RETURNING id", $vals);
            if (!$r) throw new Exception(pg_last_error($con));
            $sid = (int)pg_fetch_result($r, 0, 0);
            foreach ($calc['lines'] as $i => $l) {
                if ((float)$l['annual'] == 0 && !$l['payslip']) continue;            // nothing to record
                $m = $masterByName[strtolower($l['name'])] ?? null;
                $typeId = $m ? (int)$m['component_type_id'] : (int)$l['type_id'];
                if (!isset($typeById[$typeId])) $typeId = $l['is_deduction'] ? ($deductTypeIds[0] ?? 5) : 1;
                $r = pg_query_params($con, "INSERT INTO salary_components
                    (structure_id, master_component_id, component_type_id, category, component_name, monthly_amount, annual_amount, is_deduction, display_order)
                    VALUES ($1,$2,$3,$4,$5,$6,$7,$8,$9)", [
                    $sid, $m ? (int)$m['id'] : null, $typeId, $typeById[$typeId]['name'] ?? '', $l['name'],
                    $l['payslip'] ? $l['monthly'] : null,                              // empty monthly = not in payslip
                    $l['annual'], $l['is_deduction'] ? 't' : 'f', $i + 1,
                ]);
                if (!$r) throw new Exception(pg_last_error($con));
            }
            pg_query($con, "COMMIT");
            ss_flash('ok', 'Salary structure "' . $name . '" saved. CTC ' . $rs($calc['totals']['ctc_annual']) . ' a year.');
            header('Location: salary_structure.php?associate_number=' . urlencode($assoc) . '&saved=' . $sid);
            exit;
        } catch (Exception $e) {
            pg_query($con, "ROLLBACK");
            ss_flash('err', 'Could not save: ' . $e->getMessage());
            header("Location: $back");
            exit;
        }
    }

    if ($action === 'update_end_date') {
        $sid = (int)($_POST['structure_id'] ?? 0);
        $till = (string)($_POST['effective_till'] ?? '');
        $row = pg_fetch_assoc(pg_query_params($con, "SELECT effective_from FROM salary_structures WHERE id = $1", [$sid]));
        if (!$row || !DateTime::createFromFormat('!Y-m-d', $till) || $till < $row['effective_from']) {
            ss_flash('err', 'Please choose an end date on or after the start date.');
        } else {
            pg_query_params($con, "UPDATE salary_structures SET effective_till = $1 WHERE id = $2", [$till, $sid]);
            ss_flash('ok', 'End date updated.');
        }
        header("Location: $back");
        exit;
    }

    if (in_array($action, ['save_template', 'delete_template'], true)) {
        if (!$isAdmin || !$hasTemplates) {
            ss_flash('err', 'Only Admin can change templates.');
            header("Location: $back");
            exit;
        }
        if ($action === 'save_template') {
            $tname = trim((string)($_POST['template_name'] ?? ''));
            $cfg = sc_clean_config(json_decode((string)($_POST['config'] ?? ''), true));
            if ($tname === '') {
                ss_flash('err', 'Please give the template a name.');
            } else {
                pg_query_params($con, "INSERT INTO salary_templates (name, description, config, created_by) VALUES ($1, $2, $3, $4)
                    ON CONFLICT (name) DO UPDATE SET config = EXCLUDED.config, description = EXCLUDED.description, updated_by = $4, updated_at = now(), is_active = true",
                    [$tname, trim((string)($_POST['template_desc'] ?? '')), json_encode($cfg), $associatenumber]);
                ss_flash('ok', 'Template "' . $tname . '" saved.');
            }
        } else {
            pg_query_params($con, "UPDATE salary_templates SET is_active = false, updated_by = $2, updated_at = now() WHERE id = $1", [(int)($_POST['template_id'] ?? 0), $associatenumber]);
            ss_flash('ok', 'Template removed.');
        }
        header("Location: $back");
        exit;
    }
}

// ---------------- Page data ----------------
$templates = [];
if ($hasTemplates) {
    foreach (pg_fetch_all(pg_query($con, "SELECT id, name, description, config FROM salary_templates WHERE is_active ORDER BY id")) ?: [] as $t) {
        $templates[] = ['id' => (int)$t['id'], 'name' => $t['name'], 'description' => $t['description'], 'config' => sc_clean_config($t['config'])];
    }
}
if (!$templates) $templates[] = ['id' => 0, 'name' => 'Full time (FT)', 'description' => 'From the HR salary sheet', 'config' => sc_default_config()];

$assoc = trim((string)($_GET['associate_number'] ?? ''));
$member = null;
$structures = [];
$startConfig = $templates[0]['config'];
$startGross = 0;
$currentMonthly = 0;
$copyFrom = null;
if ($assoc !== '') {
    $member = pg_fetch_assoc(pg_query_params($con, "SELECT associatenumber, fullname, position, engagement, filterstatus FROM rssimyaccount_members WHERE associatenumber = $1", [$assoc]));
    $sel = 'ss.*' ;
    $structures = pg_fetch_all(pg_query_params($con, "SELECT $sel,
            (SELECT COALESCE(SUM(monthly_amount) FILTER (WHERE NOT is_deduction), 0) FROM salary_components c WHERE c.structure_id = ss.id) AS monthly_pay,
            (SELECT COALESCE(SUM(monthly_amount) FILTER (WHERE is_deduction), 0) FROM salary_components c WHERE c.structure_id = ss.id) AS monthly_ded
        FROM salary_structures ss WHERE ss.associate_number = $1 ORDER BY ss.effective_from DESC, ss.id DESC", [$assoc])) ?: [];
    $today = date('Y-m-d');
    foreach ($structures as &$s) {
        $s['active'] = $s['effective_from'] <= $today && ($s['effective_till'] === null || $s['effective_till'] >= $today);
        $s['upcoming'] = $s['effective_from'] > $today;
        // monthly gross: saved value, or (for older structures) monthly pay + annual performance pay
        $s['gross'] = ($hasGrossCol && $s['monthly_gross'] !== null) ? (float)$s['monthly_gross'] : null;
    }
    unset($s);
    // current salary = gross of the structure in force today (or the latest one)
    $cur = null;
    foreach ($structures as $s) if ($s['active']) { $cur = $s; break; }
    $cur = $cur ?? ($structures[0] ?? null);
    if ($cur) $currentMonthly = $cur['gross'] ?? (float)$cur['monthly_pay'];

    // Copy / revise an existing structure
    $copyId = (int)($_GET['copy'] ?? 0);
    foreach ($structures as $s) {
        if ((int)$s['id'] !== $copyId) continue;
        $copyFrom = $s;
        if ($hasConfigCol && !empty($s['calc_config'])) {
            $startConfig = sc_clean_config($s['calc_config']);
            $startGross = $s['gross'] ?? 0;
        } else {
            // older structure: turn its amounts into fixed rows
            $rows = [];
            foreach (pg_fetch_all(pg_query_params($con, "SELECT * FROM salary_components WHERE structure_id = $1 ORDER BY display_order, id", [$copyId])) ?: [] as $c) {
                $rows[] = [
                    'key' => 'c' . $c['id'], 'name' => $c['component_name'], 'type_id' => (int)$c['component_type_id'],
                    'rule' => $c['monthly_amount'] !== null ? 'fixed_month' : 'fixed_year',
                    'value' => $c['monthly_amount'] !== null ? (float)$c['monthly_amount'] : (float)$c['annual_amount'],
                    'payslip' => $c['monthly_amount'] !== null, 'deduct' => $c['is_deduction'] === 't',
                ];
            }
            $startConfig = sc_clean_config(['rows' => $rows]);
            $startGross = 0;
        }
    }
}
$savedId = (int)($_GET['saved'] ?? 0);
$preview = sc_calculate($startConfig, 12000);
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <?php include 'includes/meta.php' ?>
    <link href="../img/favicon.ico" rel="icon">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.0/font/bootstrap-icons.css">
    <link href="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/css/select2.min.css" rel="stylesheet" />
    <link href="../assets_new/css/style.css?v=1.1.0" rel="stylesheet">
    <style>
        .ss { --line: #eceff4; --sub: #6b7280; --soft: #f6f8fb; --blue: #1a73e8; --green: #1e8e3e; --red: #c5463c; }
        .ss-card { background: #fff; border-radius: 16px; box-shadow: 0 1px 2px rgba(15, 23, 42, .04), 0 6px 18px rgba(15, 23, 42, .05); padding: 18px 20px; margin-bottom: 18px; }
        .ss-title { font-size: 16px; font-weight: 700; color: #111827; margin: 0; }
        .ss-sub { color: var(--sub); font-size: 13px; }
        .ss-btn { border: 0; border-radius: 9px; padding: 7px 14px; font-size: 13px; font-weight: 600; display: inline-flex; align-items: center; gap: 6px; white-space: nowrap; text-decoration: none; cursor: pointer; }
        .ss-btn.soft { background: var(--soft); color: #374151; }
        .ss-btn.soft:hover { background: #eceff4; }
        .ss-btn.blue { background: var(--blue); color: #fff; }
        .ss-btn.blue:hover { background: #1557b0; }
        .ss-btn.sm { padding: 4px 10px; font-size: 12px; }
        .ss-btn:disabled { opacity: .5; cursor: not-allowed; }
        .ss-chip { display: inline-flex; align-items: center; gap: 4px; font-size: 12px; font-weight: 600; border-radius: 20px; padding: 1px 9px; white-space: nowrap; }
        .ss-chip.ok { background: #e6f4ea; color: #137333; }
        .ss-chip.grey { background: #f1f3f4; color: #5f6368; }
        .ss-chip.blue { background: #e8f0fe; color: #1a56c4; }
        .ss-chip.warn { background: #fef7e0; color: #8a5a00; }
        .ss-chip.bad { background: #fdecea; color: #b3261e; }
        .ss-person { display: flex; gap: 14px; align-items: center; flex-wrap: wrap; }
        .ss-person .who b { font-size: 16px; }
        .ss-grid { display: grid; grid-template-columns: minmax(0, 1fr) 320px; gap: 18px; align-items: start; }
        .ss-hist { display: flex; flex-direction: column; gap: 8px; }
        .ss-hrow { display: grid; grid-template-columns: 1.4fr 1fr 1fr 1fr auto; gap: 10px; align-items: center; border: 1px solid var(--line); border-radius: 12px; padding: 10px 12px; }
        .ss-hrow.on { border-color: #b7dfc2; background: #f6fbf7; }
        .ss-hrow.new { box-shadow: 0 0 0 2px #1a73e8; }
        .ss-hrow small { display: block; font-size: 11px; color: var(--sub); }
        .ss-hrow b { font-size: 14px; }
        .ss-fields { display: grid; grid-template-columns: 1.4fr 1fr 1fr 1fr; gap: 12px; }
        .ss-fields label, .ss-lbl { display: block; font-size: 12px; font-weight: 600; color: var(--sub); margin-bottom: 4px; }
        .ss-big { display: grid; grid-template-columns: 1fr 1fr 1.2fr; gap: 12px; background: var(--soft); border-radius: 12px; padding: 12px; margin: 14px 0; align-items: end; }
        .ss-big .form-control { font-size: 18px; font-weight: 700; }
        .ss-table { width: 100%; border-collapse: collapse; font-size: 14px; }
        .ss-table th { color: var(--sub); font-weight: 600; font-size: 11.5px; text-transform: uppercase; letter-spacing: .03em; padding: 8px 6px; border-bottom: 1px solid var(--line); white-space: nowrap; }
        .ss-table td { padding: 6px; border-bottom: 1px solid var(--line); vertical-align: middle; }
        .ss-table .num { text-align: right; white-space: nowrap; }
        .ss-table tr.grp td { background: #fafbfd; font-size: 11.5px; font-weight: 700; color: var(--sub); text-transform: uppercase; letter-spacing: .03em; padding: 6px; }
        .ss-table tr.ded td:first-child input { color: var(--red); }
        .ss-table tr.auto td { color: #374151; background: #fbfcfe; }
        .ss-table .form-control, .ss-table .form-select { font-size: 13.5px; padding: 4px 8px; }
        .ss-table .r-rule { min-width: 128px; padding-right: 26px; }
        .ss-val { display: flex; align-items: center; gap: 4px; }
        .ss-val input { width: 92px; text-align: right; }
        .ss-val span { font-size: 12px; color: var(--sub); width: 34px; }
        .ss-x { border: 0; background: none; color: #9aa0a6; width: 28px; height: 28px; border-radius: 50%; }
        .ss-x:hover { background: #fdecea; color: #b3261e; }
        .ss-pct { display: flex; justify-content: space-between; align-items: center; border-radius: 10px; padding: 8px 12px; font-size: 13px; margin-top: 10px; }
        .ss-pct.ok { background: #e6f4ea; color: #137333; }
        .ss-pct.bad { background: #fdecea; color: #b3261e; }
        .ss-stat { display: grid; grid-template-columns: 1fr 1fr; gap: 10px; margin-top: 10px; }
        .ss-stat .box { border: 1px solid var(--line); border-radius: 12px; padding: 10px 12px; }
        .ss-stat .box small { display: block; font-size: 11px; color: var(--sub); font-weight: 600; }
        .ss-stat .box .in { display: flex; gap: 10px; align-items: center; flex-wrap: wrap; margin-top: 4px; font-size: 13px; }
        .ss-sum { position: sticky; top: 80px; }
        .ss-sum .row1 { display: flex; justify-content: space-between; padding: 6px 0; font-size: 14px; border-bottom: 1px dashed var(--line); }
        .ss-sum .row1:last-child { border-bottom: 0; }
        .ss-sum .row1 span:first-child { color: var(--sub); }
        .ss-sum .hero { background: #e8f0fe; border-radius: 12px; padding: 12px; margin-bottom: 8px; }
        .ss-sum .hero small { font-size: 12px; color: #1a56c4; font-weight: 600; }
        .ss-sum .hero div { font-size: 24px; font-weight: 700; color: #0b3d91; }
        .ss-guide h6 { font-weight: 700; margin-top: 14px; }
        .ss-guide table { font-size: 13px; }
        .ss-steps { counter-reset: s; list-style: none; padding: 0; margin: 0; display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 10px; }
        .ss-steps li { background: var(--soft); border-radius: 12px; padding: 10px 12px 10px 42px; position: relative; font-size: 13px; }
        .ss-steps li::before { counter-increment: s; content: counter(s); position: absolute; left: 12px; top: 10px; width: 22px; height: 22px; border-radius: 50%; background: var(--blue); color: #fff; font-size: 12px; font-weight: 700; display: flex; align-items: center; justify-content: center; }
        .ss-steps b { display: block; }
        .select2-container .select2-selection--single { height: 38px; border-color: #dee2e6; }
        .select2-container .select2-selection--single .select2-selection__rendered { line-height: 36px; }
        .select2-container .select2-selection--single .select2-selection__arrow { height: 36px; }
        @media (max-width: 1200px) {
            .ss-grid { grid-template-columns: 1fr; }
            .ss-sum { position: static; }
            .ss-steps { grid-template-columns: 1fr 1fr; }
        }
        @media (max-width: 760px) {
            .ss-fields, .ss-big, .ss-hrow, .ss-stat { grid-template-columns: 1fr; }
        }
    </style>
</head>

<body>
    <?php include 'includes/header.php'; ?>
    <?php include 'inactive_session_expire_check.php'; ?>

    <main id="main" class="main">
        <div class="pagetitle">
            <h1><?php echo getPageTitle(); ?></h1>
            <?php echo generateDynamicBreadcrumb(); ?>
        </div>

        <section class="section ss">
            <?php foreach (['success_message' => 'success', 'error_message' => 'danger'] as $k => $c): if (!empty($_SESSION[$k])): ?>
                    <div class="alert alert-<?= $c ?> alert-dismissible fade show"><?= $h($_SESSION[$k]) ?><button type="button" class="btn-close" data-bs-dismiss="alert"></button></div>
            <?php unset($_SESSION[$k]); endif; endforeach; ?>

            <?php if (!$hasConfigCol || !$hasTemplates): ?>
                <div class="alert alert-warning">The salary calculator update is not fully installed on the database yet (run <code>migrations/salary_formula.sql</code>). The page works, but templates and saved rules will not be kept.</div>
            <?php endif; ?>

            <!-- Guide -->
            <div class="ss-card ss-guide">
                <div class="d-flex justify-content-between align-items-center">
                    <div>
                        <p class="ss-title">How to set a salary</p>
                        <div class="ss-sub">Enter one number – the monthly gross – and the page splits it the same way as the HR salary sheet.</div>
                    </div>
                    <button class="ss-btn soft" type="button" data-bs-toggle="collapse" data-bs-target="#guideMore"><i class="bi bi-book"></i> Full guide</button>
                </div>
                <ol class="ss-steps mt-3">
                    <li><b>Pick the associate</b>See their salary history and the salary in force today.</li>
                    <li><b>Choose a template</b>FT, Centre In-charge… It fills the % split and the yearly benefits.</li>
                    <li><b>Enter monthly gross</b>e.g. ₹12,000. Every amount, CTC and increment % update as you type.</li>
                    <li><b>Check and save</b>The % items must add up to 100%. Set the start date and save.</li>
                </ol>
                <div class="collapse" id="guideMore">
                    <h6>Rules you can use for each item</h6>
                    <table class="table table-sm">
                        <thead><tr><th>Rule</th><th>What it means</th><th>Example</th></tr></thead>
                        <tbody>
                            <tr><td><b>% of gross</b></td><td>A share of the monthly gross.</td><td>Basic 45% of ₹12,000 = ₹5,400 a month</td></tr>
                            <tr><td><b>₹ per month</b></td><td>The same fixed amount every month.</td><td>Communication ₹530 a month</td></tr>
                            <tr><td><b>₹ per year</b></td><td>A fixed yearly amount. Part of CTC only, never in the monthly payslip.</td><td>Gems ₹3,000, Diwali gift ₹700</td></tr>
                            <tr><td><b>Leave days</b></td><td>Value of paid leave: (Basic ÷ 30) × days a year.</td><td>(5,400 ÷ 30) × 18 = ₹3,240 a year</td></tr>
                        </tbody>
                    </table>
                    <h6>"In payslip"</h6>
                    <p class="mb-1">Ticked items are paid every month: payroll's <b>Fetch components</b> brings them into the payslip. Unticked items (Annual Performance Pay, Gems, Leaves, Diwali gift) only count in CTC – payroll leaves them out.</p>
                    <h6>Worked example – FT template, monthly gross ₹12,000</h6>
                    <table class="table table-sm" style="max-width:620px">
                        <thead><tr><th>Item</th><th>Rule</th><th class="text-end">Monthly</th><th class="text-end">Yearly</th><th>Payslip</th></tr></thead>
                        <tbody>
                            <?php foreach ($preview['lines'] as $l): if ((float)$l['annual'] == 0) continue; ?>
                                <tr>
                                    <td><?= $h($l['name']) ?></td>
                                    <td><?= ['pct' => $l['value'] . '%', 'fixed_month' => '₹/month', 'fixed_year' => '₹/year', 'leave' => $l['value'] . ' days', 'auto' => 'auto'][$l['rule']] ?></td>
                                    <td class="text-end"><?= $l['rule'] === 'fixed_year' || $l['rule'] === 'leave' ? '—' : $rs($l['monthly']) ?></td>
                                    <td class="text-end"><?= $rs($l['annual']) ?></td>
                                    <td><?= $l['payslip'] ? '✓' : '' ?></td>
                                </tr>
                            <?php endforeach; ?>
                            <tr class="fw-bold"><td>In hand each month</td><td></td><td class="text-end"><?= $rs($preview['totals']['in_hand']) ?></td><td></td><td></td></tr>
                            <tr class="fw-bold"><td>CTC</td><td></td><td class="text-end"><?= $rs($preview['totals']['ctc_monthly']) ?></td><td class="text-end"><?= $rs($preview['totals']['ctc_annual']) ?></td><td></td></tr>
                        </tbody>
                    </table>
                    <h6>EPF and ESI</h6>
                    <p class="mb-1">Turn them on only for associates registered for EPF / ESI.</p>
                    <ul class="mb-1">
                        <li><b>EPF:</b> employee 12% of Basic (taken off the payslip) + employer 12% of Basic (added to CTC).</li>
                        <li><b>ESI:</b> employee 0.75% of the monthly payslip pay (taken off) + employer 3.25% (added to CTC). ESI normally applies only when monthly pay is ₹21,000 or less.</li>
                    </ul>
                    <p class="ss-sub mb-1">Rates can be changed in the form if the law changes. Amounts are rounded up to the next rupee.</p>
                    <h6>Good to know</h6>
                    <ul class="mb-0">
                        <li>Amounts are whole rupees. Any paisa left from the % split is added to HRA, so the % items always total the gross exactly.</li>
                        <li><b>Increment %</b> compares the new monthly gross with the salary in force today.</li>
                        <li>Tick <b>"End the current structure"</b> when saving a revision – the old one then ends the day before the new one starts.</li>
                        <li>A saved structure is never changed. To revise, use <b>Revise</b> on it: the form opens with its numbers, you change them and save a new one.</li>
                        <?php if ($isAdmin): ?><li>Admins can save the current form as a template with <b>Save as template</b>.</li><?php endif; ?>
                    </ul>
                </div>
            </div>

            <!-- Associate -->
            <div class="ss-card">
                <form method="get" class="d-flex gap-2 align-items-end flex-wrap">
                    <div style="min-width:320px;flex:1;max-width:520px">
                        <label class="ss-lbl" for="associate_number">Associate</label>
                        <select class="form-select" id="associate_number" name="associate_number" required>
                            <?php if ($assoc !== ''): ?><option value="<?= $h($assoc) ?>" selected><?= $h(($member['fullname'] ?? '') . ' (' . $assoc . ')') ?></option><?php endif; ?>
                        </select>
                    </div>
                    <button type="submit" class="ss-btn blue" style="height:38px"><i class="bi bi-search"></i> Open</button>
                </form>
            </div>

            <?php if ($assoc !== '' && !$member): ?>
                <div class="ss-card text-center ss-sub">No associate found with ID <?= $h($assoc) ?>.</div>
            <?php elseif ($member): ?>
                <!-- History -->
                <div class="ss-card">
                    <div class="d-flex justify-content-between align-items-center mb-2 flex-wrap gap-2">
                        <div class="ss-person">
                            <div class="who"><b><?= $h($member['fullname']) ?></b>
                                <div class="ss-sub"><?= $h($member['associatenumber']) ?><?= $member['position'] ? ' · ' . $h($member['position']) : '' ?><?= $member['engagement'] ? ' · ' . $h($member['engagement']) : '' ?></div>
                            </div>
                            <span class="ss-chip <?= $member['filterstatus'] === 'Active' ? 'ok' : 'grey' ?>"><?= $h($member['filterstatus']) ?></span>
                        </div>
                        <span class="ss-sub">Salary in force today: <b><?= $currentMonthly > 0 ? $rs($currentMonthly) . ' a month' : 'none' ?></b></span>
                    </div>
                    <?php if (!$structures): ?>
                        <div class="ss-sub py-2">No salary structure yet. Create the first one below.</div>
                    <?php else: ?>
                        <div class="ss-hist">
                            <?php foreach ($structures as $s): ?>
                                <div class="ss-hrow <?= $s['active'] ? 'on' : '' ?> <?= (int)$s['id'] === $savedId ? 'new' : '' ?>">
                                    <div><b><?= $h($s['structure_name']) ?></b>
                                        <small><?= $s['active'] ? '<span class="ss-chip ok">In force</span>' : ($s['upcoming'] ? '<span class="ss-chip blue">Upcoming</span>' : '<span class="ss-chip grey">Ended</span>') ?></small>
                                    </div>
                                    <div><small>Period</small><?= $h(date('d M Y', strtotime($s['effective_from']))) ?> – <?= $s['effective_till'] ? $h(date('d M Y', strtotime($s['effective_till']))) : 'present' ?></div>
                                    <div><small>Monthly <?= $s['gross'] !== null ? 'gross' : 'pay' ?></small><b><?= $rs($s['gross'] ?? $s['monthly_pay']) ?></b></div>
                                    <div><small>CTC a year</small><b><?= $rs($s['ctc_amount']) ?></b></div>
                                    <div class="d-flex gap-1">
                                        <a href="view_structure.php?id=<?= (int)$s['id'] ?>" class="ss-btn soft sm" title="View"><i class="bi bi-eye"></i></a>
                                        <a href="salary_structure.php?associate_number=<?= urlencode($assoc) ?>&copy=<?= (int)$s['id'] ?>#builder" class="ss-btn soft sm" title="Start a new structure from this one"><i class="bi bi-arrow-repeat"></i> Revise</a>
                                        <button type="button" class="ss-btn soft sm end-date-btn" title="Set end date" data-id="<?= (int)$s['id'] ?>" data-from="<?= $h($s['effective_from']) ?>" data-till="<?= $h($s['effective_till']) ?>"><i class="bi bi-calendar-x"></i></button>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </div>

                <!-- Builder -->
                <form method="post" id="builder" autocomplete="off">
                    <input type="hidden" name="action" value="save_structure">
                    <input type="hidden" name="associate_number" value="<?= $h($assoc) ?>">
                    <input type="hidden" name="config" id="configField">
                    <div class="ss-grid">
                        <div class="ss-card mb-0">
                            <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-2">
                                <p class="ss-title"><?= $copyFrom ? 'Revise "' . $h($copyFrom['structure_name']) . '"' : 'New salary structure' ?></p>
                                <div class="d-flex gap-2 align-items-center">
                                    <label class="ss-lbl mb-0" for="templateSel">Template</label>
                                    <select id="templateSel" class="form-select form-select-sm" style="width:auto">
                                        <?php if ($copyFrom): ?><option value="-1" selected>From "<?= $h($copyFrom['structure_name']) ?>"</option><?php endif; ?>
                                        <?php foreach ($templates as $i => $t): ?><option value="<?= $i ?>" title="<?= $h($t['description']) ?>"><?= $h($t['name']) ?></option><?php endforeach; ?>
                                    </select>
                                </div>
                            </div>

                            <div class="ss-fields">
                                <div><label for="structure_name">Structure name</label><input class="form-control" id="structure_name" name="structure_name" required value="<?= $h($copyFrom ? 'Revision ' . date('M Y') : 'Salary ' . date('M Y')) ?>"></div>
                                <div><label for="effective_from">Effective from</label><input type="date" class="form-control" id="effective_from" name="effective_from" required value="<?= date('Y-m-01', strtotime('first day of next month')) ?>"></div>
                                <div><label for="effective_till">Effective till <span class="fw-normal">(optional)</span></label><input type="date" class="form-control" id="effective_till" name="effective_till"></div>
                                <div class="d-flex align-items-end"><label class="form-check mb-2" style="font-weight:500;color:#374151;font-size:13px"><input class="form-check-input" type="checkbox" name="end_previous" value="1" <?= $structures ? 'checked' : '' ?>> End the current structure the day before</label></div>
                            </div>

                            <div class="ss-big">
                                <div><label class="ss-lbl" for="current_monthly">Current monthly salary</label>
                                    <div class="input-group"><span class="input-group-text">₹</span><input type="number" min="0" step="1" class="form-control" id="current_monthly" value="<?= $currentMonthly > 0 ? round($currentMonthly) : '' ?>" placeholder="0" style="font-size:15px;font-weight:600"></div>
                                </div>
                                <div><label class="ss-lbl" for="monthly_gross">New monthly gross</label>
                                    <div class="input-group"><span class="input-group-text">₹</span><input type="number" min="0" step="1" class="form-control" id="monthly_gross" name="monthly_gross" required value="<?= $startGross > 0 ? round($startGross) : '' ?>" placeholder="e.g. 12000"></div>
                                </div>
                                <div>
                                    <label class="ss-lbl">Increment</label>
                                    <div id="incrementBox" class="ss-sub" style="font-size:14px">Enter the new gross</div>
                                </div>
                            </div>

                            <div class="table-responsive">
                                <table class="ss-table" id="rowsTable">
                                    <thead>
                                        <tr><th style="min-width:200px">Item</th><th>Rule</th><th>Value</th><th class="num">Monthly</th><th class="num">Yearly</th><th class="text-center" title="Paid every month through payroll">In payslip</th><th></th></tr>
                                    </thead>
                                    <tbody></tbody>
                                </table>
                            </div>
                            <div class="d-flex gap-2 mt-2 flex-wrap">
                                <button type="button" class="ss-btn soft sm" id="addEarning"><i class="bi bi-plus-lg"></i> Add item</button>
                                <button type="button" class="ss-btn soft sm" id="addDeduction"><i class="bi bi-dash-lg"></i> Add deduction</button>
                            </div>
                            <div id="pctBar" class="ss-pct ok"></div>

                            <div class="ss-stat">
                                <div class="box">
                                    <label class="form-check form-switch mb-0"><input class="form-check-input" type="checkbox" id="epfOn"> <b>EPF</b> <small class="d-inline">(registered associates)</small></label>
                                    <div class="in">Employee <input type="number" step="0.01" min="0" class="form-control form-control-sm" id="epfEmp" style="width:70px">% of Basic · Employer <input type="number" step="0.01" min="0" class="form-control form-control-sm" id="epfEr" style="width:70px">%</div>
                                </div>
                                <div class="box">
                                    <label class="form-check form-switch mb-0"><input class="form-check-input" type="checkbox" id="esiOn"> <b>ESI</b> <small class="d-inline">(pay ₹21,000 or less)</small></label>
                                    <div class="in">Employee <input type="number" step="0.01" min="0" class="form-control form-control-sm" id="esiEmp" style="width:70px">% · Employer <input type="number" step="0.01" min="0" class="form-control form-control-sm" id="esiEr" style="width:70px">% of pay</div>
                                </div>
                            </div>
                        </div>

                        <!-- Summary -->
                        <div class="ss-card mb-0 ss-sum">
                            <div class="hero"><small>In hand every month</small>
                                <div id="sumInHand">₹0</div>
                            </div>
                            <div class="row1"><span>Monthly gross</span><b id="sumGross">₹0</b></div>
                            <div class="row1"><span>Paid in payslip</span><b id="sumPayslip">₹0</b></div>
                            <div class="row1"><span>Deductions</span><b id="sumDed" style="color:var(--red)">₹0</b></div>
                            <div class="row1"><span>Yearly items (APP, gems, leave…)</span><b id="sumYearly">₹0</b></div>
                            <div class="row1" id="sumErRow"><span>Employer EPF / ESI</span><b id="sumEr">₹0</b></div>
                            <div class="row1"><span>CTC a month</span><b id="sumCtcM">₹0</b></div>
                            <div class="row1" style="font-size:16px"><span style="color:#111827;font-weight:700">CTC a year</span><b id="sumCtcY">₹0</b></div>
                            <div class="d-grid gap-2 mt-3">
                                <button type="submit" class="ss-btn blue justify-content-center" id="saveBtn" style="padding:10px"><i class="bi bi-check2"></i> Save structure</button>
                                <?php if ($isAdmin && $hasTemplates): ?>
                                    <button type="button" class="ss-btn soft justify-content-center" data-bs-toggle="modal" data-bs-target="#templateModal"><i class="bi bi-bookmark-plus"></i> Save as template</button>
                                <?php endif; ?>
                            </div>
                            <div class="ss-sub mt-2" id="saveHint"></div>
                        </div>
                    </div>
                </form>
            <?php endif; ?>
        </section>
    </main>

    <!-- End date -->
    <div class="modal fade" id="endDateModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-sm">
            <form method="post" class="modal-content" style="border-radius:16px">
                <div class="modal-header"><h5 class="modal-title">Set end date</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
                <div class="modal-body">
                    <input type="hidden" name="action" value="update_end_date">
                    <input type="hidden" name="associate_number" value="<?= $h($assoc) ?>">
                    <input type="hidden" name="structure_id" id="endId">
                    <label class="ss-lbl" for="endTill">Last day of this structure</label>
                    <input type="date" class="form-control" name="effective_till" id="endTill" required>
                </div>
                <div class="modal-footer"><button type="button" class="ss-btn soft" data-bs-dismiss="modal">Cancel</button><button type="submit" class="ss-btn blue">Save</button></div>
            </form>
        </div>
    </div>

    <?php if ($isAdmin && $hasTemplates): ?>
        <!-- Templates -->
        <div class="modal fade" id="templateModal" tabindex="-1" aria-hidden="true">
            <div class="modal-dialog">
                <div class="modal-content" style="border-radius:16px">
                    <div class="modal-header"><h5 class="modal-title">Save as template</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
                    <form method="post" id="templateForm">
                        <div class="modal-body">
                            <input type="hidden" name="action" value="save_template">
                            <input type="hidden" name="associate_number" value="<?= $h($assoc) ?>">
                            <input type="hidden" name="config" id="templateConfig">
                            <p class="ss-sub">Saves the items, % and benefits now in the form (not the amount). Using an existing name updates that template.</p>
                            <label class="ss-lbl" for="tName">Template name</label>
                            <input class="form-control mb-2" name="template_name" id="tName" list="tNames" required>
                            <datalist id="tNames"><?php foreach ($templates as $t) if ($t['id']) echo '<option value="' . $h($t['name']) . '">'; ?></datalist>
                            <label class="ss-lbl" for="tDesc">Short description</label>
                            <input class="form-control" name="template_desc" id="tDesc" placeholder="e.g. Part-time stipend">
                        </div>
                        <div class="modal-footer"><button type="button" class="ss-btn soft" data-bs-dismiss="modal">Cancel</button><button type="submit" class="ss-btn blue">Save template</button></div>
                    </form>
                    <?php if (count(array_filter($templates, fn($t) => $t['id'])) > 0): ?>
                        <div class="px-3 pb-3">
                            <div class="ss-lbl">Existing templates</div>
                            <?php foreach ($templates as $t): if (!$t['id']) continue; ?>
                                <form method="post" class="d-flex justify-content-between align-items-center border-bottom py-1" onsubmit="return confirm('Remove template <?= $h(addslashes($t['name'])) ?>?')">
                                    <input type="hidden" name="action" value="delete_template"><input type="hidden" name="template_id" value="<?= $t['id'] ?>"><input type="hidden" name="associate_number" value="<?= $h($assoc) ?>">
                                    <span style="font-size:13px"><?= $h($t['name']) ?></span>
                                    <button class="ss-x" title="Remove"><i class="bi bi-trash"></i></button>
                                </form>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    <?php endif; ?>

    <datalist id="masterNames"><?php foreach ($masters as $m) echo '<option value="' . $h($m['name']) . '">'; ?></datalist>

    <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script src="https://code.jquery.com/jquery-3.7.1.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/js/select2.min.js"></script>
    <script src="../assets_new/js/main.js"></script>
    <script>
        $('#associate_number').select2({
            ajax: {
                url: 'fetch_associates.php',
                dataType: 'json',
                delay: 250,
                data: p => ({
                    q: p.term
                }),
                processResults: d => ({
                    results: d.results
                }),
                cache: true
            },
            minimumInputLength: 2,
            placeholder: 'Search by name or ID',
            width: '100%'
        }).on('select2:select', function() {
            this.form.submit();
        });

        $(document).on('click', '.end-date-btn', function() {
            $('#endId').val(this.dataset.id);
            $('#endTill').attr('min', this.dataset.from).val(this.dataset.till || '');
            new bootstrap.Modal(document.getElementById('endDateModal')).show();
        });
    </script>
    <?php if ($member): ?>
        <script>
            (function() {
                const TEMPLATES = <?= json_encode(array_map(fn($t) => $t['config'], $templates)) ?>;
                const START = <?= json_encode($startConfig) ?>;
                const MASTERS = <?= json_encode(array_map(fn($m) => ['name' => $m['name'], 'type_id' => (int)$m['component_type_id'], 'deduct' => $m['component_type'] === 'Deduction'], $masters)) ?>;
                const RULES = {
                    pct: ['% of gross', '%'],
                    fixed_month: ['₹ per month', '₹/m'],
                    fixed_year: ['₹ per year', '₹/yr'],
                    leave: ['Leave days', 'days']
                };
                const inr = v => '₹' + Math.round(v || 0).toLocaleString('en-IN');
                const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({
                    '&': '&amp;',
                    '<': '&lt;',
                    '>': '&gt;',
                    '"': '&quot;',
                    "'": '&#39;'
                } [c]));
                let cfg = JSON.parse(JSON.stringify(START));
                let keySeq = 0;

                // Same calculation as util/salary_calc.php (the server recalculates on save)
                function calculate(c, gross) {
                    gross = Math.max(0, Math.round(gross || 0));
                    const lines = c.rows.map(r => {
                        const rule = r.deduct ? 'fixed_month' : r.rule;
                        let m = null;
                        if (rule === 'pct') m = Math.round(gross * (+r.value || 0) / 100);
                        else if (rule === 'fixed_month') m = Math.round(+r.value || 0);
                        const payslip = (rule === 'fixed_year' || rule === 'leave') ? false : (r.deduct ? true : !!r.payslip);
                        return Object.assign({}, r, {
                            rule,
                            payslip,
                            monthly: m,
                            annual: 0,
                            is_deduction: !!r.deduct
                        });
                    });
                    const pctIdx = lines.map((l, i) => l.rule === 'pct' ? i : -1).filter(i => i >= 0);
                    const pctSum = pctIdx.reduce((s, i) => s + (+lines[i].value || 0), 0);
                    if (pctIdx.length) {
                        const target = Math.round(gross * pctSum / 100);
                        const got = pctIdx.reduce((s, i) => s + lines[i].monthly, 0);
                        if (got !== target) {
                            let adj = pctIdx.find(i => lines[i].key === 'hra');
                            if (adj === undefined) adj = pctIdx[pctIdx.length - 1];
                            lines[adj].monthly += target - got;
                        }
                    }
                    const b = lines.find(l => l.key === 'basic' || /^basic/i.test(l.name));
                    const basic = b ? (b.monthly || 0) : 0;
                    lines.forEach(l => {
                        if (l.rule === 'fixed_year') l.annual = Math.round(+l.value || 0);
                        else if (l.rule === 'leave') l.annual = Math.round(basic / 30 * (+l.value || 0));
                        else l.annual = l.monthly * 12;
                    });
                    const payEarn = lines.reduce((s, l) => s + (l.payslip && !l.is_deduction && l.monthly !== null ? l.monthly : 0), 0);
                    const auto = [];
                    if (c.epf.on) {
                        const e = Math.ceil(basic * c.epf.emp / 100),
                            r = Math.ceil(basic * c.epf.er / 100);
                        auto.push({
                            key: 'epf_emp',
                            name: 'EPF - Employee',
                            rule: 'auto',
                            value: c.epf.emp + '% of Basic',
                            payslip: true,
                            monthly: e,
                            annual: e * 12,
                            is_deduction: true
                        }, {
                            key: 'epf_er',
                            name: 'EPF - Employer',
                            rule: 'auto',
                            value: c.epf.er + '% of Basic',
                            payslip: false,
                            monthly: r,
                            annual: r * 12,
                            is_deduction: false
                        });
                    }
                    if (c.esi.on) {
                        const e = Math.ceil(payEarn * c.esi.emp / 100),
                            r = Math.ceil(payEarn * c.esi.er / 100);
                        auto.push({
                            key: 'esi_emp',
                            name: 'ESI - Employee',
                            rule: 'auto',
                            value: c.esi.emp + '% of pay',
                            payslip: true,
                            monthly: e,
                            annual: e * 12,
                            is_deduction: true
                        }, {
                            key: 'esi_er',
                            name: 'ESI - Employer',
                            rule: 'auto',
                            value: c.esi.er + '% of pay',
                            payslip: false,
                            monthly: r,
                            annual: r * 12,
                            is_deduction: false
                        });
                    }
                    const all = lines.concat(auto);
                    const t = {
                        pct: Math.round(pctSum * 100) / 100,
                        base: gross,
                        hasPct: pctIdx.length > 0,
                        gross: lines.reduce((s, l) => s + (!l.is_deduction && l.monthly !== null ? l.monthly : 0), 0),
                        pay: 0,
                        ded: 0,
                        yearly: 0,
                        er: 0,
                        ctc: 0
                    };
                    all.forEach(l => {
                        if (l.is_deduction) {
                            t.ded += l.monthly;
                            return;
                        }
                        t.ctc += l.annual;
                        if (l.payslip) t.pay += l.monthly;
                        else if (l.key === 'epf_er' || l.key === 'esi_er') t.er += l.annual;
                        else t.yearly += l.annual;
                    });
                    t.inHand = t.pay - t.ded;
                    return {
                        lines: all,
                        auto,
                        t
                    };
                }

                function rowHtml(r, i, l) {
                    const ded = !!r.deduct;
                    const ruleSel = ded ? '<span class="ss-sub">₹ per month</span>' :
                        `<select class="form-select form-select-sm r-rule">${Object.entries(RULES).map(([k, v]) => `<option value="${k}" ${k === r.rule ? 'selected' : ''}>${v[0]}</option>`).join('')}</select>`;
                    const unit = ded ? '₹/m' : RULES[r.rule][1];
                    const yearlyOnly = !ded && (r.rule === 'fixed_year' || r.rule === 'leave');
                    return `<tr data-i="${i}" class="${ded ? 'ded' : ''}">
                        <td><input class="form-control form-control-sm r-name" list="masterNames" value="${esc(r.name)}" placeholder="${ded ? 'Deduction name' : 'Item name'}"></td>
                        <td>${ruleSel}</td>
                        <td><div class="ss-val"><input type="number" min="0" step="${r.rule === 'pct' ? '0.01' : '1'}" class="form-control form-control-sm r-val" value="${r.value}"><span>${unit}</span></div></td>
                        <td class="num">${yearlyOnly ? '<span class="ss-sub">—</span>' : (ded ? '–' : '') + inr(l.monthly)}</td>
                        <td class="num">${ded ? '<span class="ss-sub">—</span>' : inr(l.annual)}</td>
                        <td class="text-center">${yearlyOnly ? '<span class="ss-sub" title="Yearly items are part of CTC only">CTC only</span>' : (ded ? '<i class="bi bi-check2 text-muted" title="Deductions are always in the payslip"></i>' : `<input type="checkbox" class="form-check-input r-pay" ${r.payslip ? 'checked' : ''}>`)}</td>
                        <td><button type="button" class="ss-x r-del" title="Remove"><i class="bi bi-x-lg"></i></button></td>
                    </tr>`;
                }

                function draw() {
                    const gross = +$('#monthly_gross').val() || 0;
                    const res = calculate(cfg, gross);
                    const groups = [
                        ['Paid every month', i => !cfg.rows[i].deduct && res.lines[i].payslip],
                        ['Part of CTC, not monthly', i => !cfg.rows[i].deduct && !res.lines[i].payslip],
                        ['Deductions', i => cfg.rows[i].deduct]
                    ];
                    let html = '';
                    groups.forEach(([title, test]) => {
                        const idx = cfg.rows.map((r, i) => i).filter(test);
                        const autoRows = title === 'Deductions' ? res.auto.filter(a => a.is_deduction) : (title === 'Part of CTC, not monthly' ? res.auto.filter(a => !a.is_deduction) : []);
                        if (!idx.length && !autoRows.length) return;
                        html += `<tr class="grp"><td colspan="7">${title}</td></tr>`;
                        idx.forEach(i => html += rowHtml(cfg.rows[i], i, res.lines[i]));
                        autoRows.forEach(a => html += `<tr class="auto"><td>${esc(a.name)} <span class="ss-chip blue">auto</span></td><td class="ss-sub">${esc(a.value)}</td><td></td><td class="num">${a.is_deduction ? '–' : ''}${inr(a.monthly)}</td><td class="num">${a.is_deduction ? '<span class="ss-sub">—</span>' : inr(a.annual)}</td><td class="text-center ss-sub">${a.is_deduction ? '<i class="bi bi-check2"></i>' : 'CTC only'}</td><td></td></tr>`);
                    });
                    $('#rowsTable tbody').html(html);
                    summary(res);
                }

                function summary(res) {
                    const t = res.t;
                    const ok = !cfg.rows.some(r => r.rule === 'pct' && !r.deduct) || Math.abs(t.pct - 100) < 0.001;
                    $('#pctBar').toggleClass('ok', ok).toggleClass('bad', !ok)
                        .html(!t.hasPct ? `<span><i class="bi bi-info-circle"></i> No % items – all amounts are fixed, so the monthly gross is just their total.</span>` : ok ? `<span><i class="bi bi-check-circle"></i> % items add up to ${t.pct}%</span><span>${inr(Math.round(t.base * t.pct / 100))} of ${inr(t.base)}</span>` :
                            `<span><i class="bi bi-exclamation-triangle"></i> % items add up to <b>${t.pct}%</b> – they must total 100%</span><span>${t.pct > 100 ? (Math.round((t.pct - 100) * 100) / 100) + '% too much' : (Math.round((100 - t.pct) * 100) / 100) + '% missing'}</span>`);
                    $('#sumInHand').text(inr(t.inHand));
                    $('#sumGross').text(inr(t.gross));
                    $('#sumPayslip').text(inr(t.pay));
                    $('#sumDed').text(t.ded ? '–' + inr(t.ded) : '₹0');
                    $('#sumYearly').text(inr(t.yearly));
                    $('#sumEr').text(inr(t.er));
                    $('#sumErRow').toggle(t.er > 0);
                    $('#sumCtcM').text(inr(t.ctc / 12));
                    $('#sumCtcY').text(inr(t.ctc));
                    const cur = +$('#current_monthly').val() || 0;
                    if (t.gross > 0 && cur > 0) {
                        const p = (t.gross - cur) / cur * 100;
                        $('#incrementBox').html(`<b style="font-size:20px;color:${p >= 0 ? 'var(--green)' : 'var(--red)'}">${p >= 0 ? '+' : ''}${p.toFixed(1)}%</b> <span class="ss-sub">(${p >= 0 ? '+' : '–'}${inr(Math.abs(t.gross - cur))} a month)</span>`);
                    } else $('#incrementBox').text(t.gross > 0 ? 'No current salary to compare' : 'Enter the new gross');
                    const problems = [];
                    $('#monthly_gross').prop('disabled', !t.hasPct).attr('placeholder', t.hasPct ? 'e.g. 12000' : 'not needed');
                    if (t.hasPct && !(t.base > 0)) problems.push('enter the monthly gross');
                    else if (!(t.gross > 0)) problems.push('add a monthly amount');
                    if (!ok) problems.push('make the % items total 100%');
                    if (cfg.rows.some(r => !String(r.name).trim())) problems.push('name every item');
                    $('#saveBtn').prop('disabled', problems.length > 0);
                    $('#saveHint').text(problems.length ? 'To save: ' + problems.join(', ') + '.' : 'The server re-checks all amounts when you save.');
                    if (cfg.esi.on && t.pay > 21000) $('#saveHint').append(' Note: ESI usually does not apply above ₹21,000 a month.');
                    $('#configField, #templateConfig').val(JSON.stringify(cfg));
                }

                function loadConfig(c) {
                    cfg = JSON.parse(JSON.stringify(c));
                    cfg.epf = cfg.epf || {
                        on: false,
                        emp: 12,
                        er: 12
                    };
                    cfg.esi = cfg.esi || {
                        on: false,
                        emp: 0.75,
                        er: 3.25
                    };
                    $('#epfOn').prop('checked', !!cfg.epf.on);
                    $('#epfEmp').val(cfg.epf.emp);
                    $('#epfEr').val(cfg.epf.er);
                    $('#esiOn').prop('checked', !!cfg.esi.on);
                    $('#esiEmp').val(cfg.esi.emp);
                    $('#esiEr').val(cfg.esi.er);
                    draw();
                }

                // ----- events -----
                $('#monthly_gross, #current_monthly').on('input', draw);
                $('#templateSel').on('change', function() {
                    const i = +this.value;
                    loadConfig(i < 0 ? START : TEMPLATES[i]);
                });
                const rowOf = el => cfg.rows[+$(el).closest('tr').data('i')];
                $('#rowsTable').on('change', '.r-name', function() {
                    const r = rowOf(this);
                    r.name = this.value.trim();
                    const m = MASTERS.find(x => x.name.toLowerCase() === r.name.toLowerCase());
                    if (m) r.type_id = m.type_id;
                    draw();
                });
                $('#rowsTable').on('change', '.r-rule', function() {
                    const r = rowOf(this);
                    r.rule = this.value;
                    if (r.rule === 'fixed_year' || r.rule === 'leave') r.payslip = false;
                    if (r.rule === 'leave' && !(+r.value > 0)) r.value = 18;
                    draw();
                });
                // update amounts while typing, but keep the cursor in the box
                $('#rowsTable').on('input', '.r-val', function() {
                    rowOf(this).value = +this.value || 0;
                    const res = calculate(cfg, +$('#monthly_gross').val() || 0);
                    $('#rowsTable tbody tr[data-i]').each(function() {
                        const i = +$(this).data('i'),
                            l = res.lines[i],
                            r = cfg.rows[i];
                        const yearlyOnly = !r.deduct && (r.rule === 'fixed_year' || r.rule === 'leave');
                        $(this).children().eq(3).html(yearlyOnly ? '<span class="ss-sub">—</span>' : (r.deduct ? '–' : '') + inr(l.monthly));
                        if (!r.deduct) $(this).children().eq(4).text(inr(l.annual));
                    });
                    summary(res);
                });
                $('#rowsTable').on('change', '.r-val', draw);
                $('#rowsTable').on('change', '.r-pay', function() {
                    rowOf(this).payslip = this.checked;
                    draw();
                });
                $('#rowsTable').on('click', '.r-del', function() {
                    cfg.rows.splice(+$(this).closest('tr').data('i'), 1);
                    draw();
                });
                $('#addEarning').on('click', () => {
                    cfg.rows.push({
                        key: 'n' + (++keySeq),
                        name: '',
                        type_id: 1,
                        rule: 'fixed_month',
                        value: 0,
                        payslip: true
                    });
                    draw();
                    $('#rowsTable .r-name').last().trigger('focus');
                });
                $('#addDeduction').on('click', () => {
                    cfg.rows.push({
                        key: 'd' + (++keySeq),
                        name: '',
                        type_id: 5,
                        rule: 'fixed_month',
                        value: 0,
                        payslip: true,
                        deduct: true
                    });
                    draw();
                    $('#rowsTable .r-name').last().trigger('focus');
                });
                $('#epfOn, #esiOn, #epfEmp, #epfEr, #esiEmp, #esiEr').on('input change', function() {
                    cfg.epf = {
                        on: $('#epfOn').is(':checked'),
                        emp: +$('#epfEmp').val() || 0,
                        er: +$('#epfEr').val() || 0
                    };
                    cfg.esi = {
                        on: $('#esiOn').is(':checked'),
                        emp: +$('#esiEmp').val() || 0,
                        er: +$('#esiEr').val() || 0
                    };
                    draw();
                });
                $('#builder').on('submit', function(e) {
                    $('#configField').val(JSON.stringify(cfg));
                    if ($('#saveBtn').prop('disabled')) {
                        e.preventDefault();
                        return;
                    }
                    const res = calculate(cfg, +$('#monthly_gross').val() || 0);
                    if (!confirm(`Save "${$('#structure_name').val()}" from ${$('#effective_from').val()}?\n\nIn hand ${inr(res.t.inHand)} a month · CTC ${inr(res.t.ctc)} a year`)) e.preventDefault();
                });
                $('#templateForm').on('submit', () => $('#templateConfig').val(JSON.stringify(cfg)));

                loadConfig(START);
                if (location.hash === '#builder') document.getElementById('builder').scrollIntoView();
            })();
        </script>
    <?php endif; ?>
</body>

</html>
