<?php
/**
 * Goal sheet reminder settings: business days before the goal sheet end date each step is due.
 * Used only for the reminder messages sent from IPF Management (goalsheet_remind.php).
 * Access is controlled in the Access Panel (Admin by default, see migrations/goalsheet_reminder_settings.sql).
 */
require_once __DIR__ . "/../../bootstrap.php";
include("../../util/login_util.php");

if (!isLoggedIn("aid")) {
    $_SESSION["login_redirect"] = $_SERVER["PHP_SELF"];
    header("Location: index.php");
    exit;
}
validation();   // page access (Access Panel)
require_once __DIR__ . '/goalsheet_due_util.php';
require_once __DIR__ . '/config/menu_config.php';

$h = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$errors = [];
$values = grd_settings($con);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $in = (array)($_POST['v'] ?? []);
    if ($filterstatus !== 'Active') {
        $errors[] = 'Only active members can change these settings.';
    } else {
        [$clean, $errors] = grd_validate($in);
        if (!$errors) {
            pg_query($con, 'BEGIN');
            $ok = true;
            foreach ($clean as $k => $v) {
                $ok = $ok && pg_query_params($con, "INSERT INTO goalsheet_reminder_settings (setting, value, updated_by, updated_on) VALUES ($1, $2, $3, NOW())
                    ON CONFLICT (setting) DO UPDATE SET value = EXCLUDED.value, updated_by = EXCLUDED.updated_by, updated_on = NOW()
                    WHERE goalsheet_reminder_settings.value IS DISTINCT FROM EXCLUDED.value", [$k, $v, $associatenumber]);
            }
            if ($ok) {
                pg_query($con, 'COMMIT');
                $_SESSION['grs_flash'] = 'Saved. Reminders sent from IPF Management now use these due dates.';
                header('Location: goalsheet_reminder_settings.php');
                exit;
            }
            pg_query($con, 'ROLLBACK');
            $errors[] = 'The settings could not be saved. Please check that migrations/goalsheet_reminder_settings.sql has been run.';
        }
    }
    $values = array_merge($values, array_intersect_key($in, $values));
}
$flash = $_SESSION['grs_flash'] ?? '';
unset($_SESSION['grs_flash']);

$last = null;
$lr = @pg_query($con, "SELECT s.updated_on, COALESCE(m.fullname, s.updated_by) AS by_name FROM goalsheet_reminder_settings s
    LEFT JOIN rssimyaccount_members m ON m.associatenumber = s.updated_by WHERE s.updated_by <> 'system' ORDER BY s.updated_on DESC LIMIT 1");
if ($lr && pg_num_rows($lr)) $last = pg_fetch_assoc($lr);
$exampleEnd = (date('n') >= 4 ? date('Y') + 1 : date('Y')) . '-03-31';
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
    <style>
        .grs-table td, .grs-table th { vertical-align: middle; }
        .grs-days { max-width: 150px; }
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

        <section class="section">
            <div class="row">
                <div class="col-xl-9">
                    <div class="card">
                        <div class="card-body pt-3">
                            <?php if ($flash): ?>
                                <div class="alert alert-success alert-dismissible fade show"><?= $h($flash) ?><button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button></div>
                            <?php endif; ?>
                            <?php if ($errors): ?>
                                <div class="alert alert-danger"><strong>Please fix the following:</strong>
                                    <ul class="mb-0"><?php foreach ($errors as $e): ?><li><?= $h($e) ?></li><?php endforeach; ?></ul>
                                </div>
                            <?php endif; ?>

                            <p class="mb-1">Each step is due a number of <strong>business days (Monday to Friday) before the goal sheet's end date</strong>. This works the same for short and long goal sheets.</p>
                            <p class="text-muted small mb-3">These dates are only used in the reminders sent from IPF Management. When a step is past its date, the reminder says so and the email is copied to the supervisor (reporting manager in HRMS) of the person who is late, and nobody else. The IPF response stays due 3 days after the IPF is released.</p>

                            <form method="post" id="grsForm" novalidate>
                                <div class="table-responsive">
                                    <table class="table grs-table">
                                        <thead class="table-light">
                                            <tr><th>Step</th><th>Business days before end date</th><th>Example</th></tr>
                                        </thead>
                                        <tbody>
                                            <?php foreach (['self', 'manager1', 'manager', 'reviewer'] as $k): ?>
                                                <tr>
                                                    <td><label for="v_<?= $k ?>" class="fw-semibold"><?= $h(GRD_LABELS[$k]) ?></label>
                                                        <?php if ($k === 'manager1'): ?><div class="small text-muted">Only for goal sheets that have an immediate manager.</div><?php endif; ?></td>
                                                    <td>
                                                        <div class="input-group input-group-sm grs-days">
                                                            <input type="number" class="form-control grs-in" id="v_<?= $k ?>" name="v[<?= $k ?>]" min="0" max="<?= GRD_MAX ?>" step="1" required value="<?= $h($values[$k]) ?>">
                                                            <span class="input-group-text">days</span>
                                                        </div>
                                                        <div class="small text-muted">Default: <?= GRD_DEFAULTS[$k] ?></div>
                                                    </td>
                                                    <td class="small" id="ex_<?= $k ?>"></td>
                                                </tr>
                                            <?php endforeach; ?>
                                            <tr>
                                                <td><label for="v_min_days" class="fw-semibold"><?= $h(GRD_LABELS['min_days']) ?></label>
                                                    <div class="small text-muted">If the goal sheet reaches a manager or the reviewer late, they still get this many business days from the day it reached them.</div></td>
                                                <td>
                                                    <div class="input-group input-group-sm grs-days">
                                                        <input type="number" class="form-control grs-in" id="v_min_days" name="v[min_days]" min="1" max="<?= GRD_MAX ?>" step="1" required value="<?= $h($values['min_days']) ?>">
                                                        <span class="input-group-text">days</span>
                                                    </div>
                                                    <div class="small text-muted">Default: <?= GRD_DEFAULTS['min_days'] ?></div>
                                                </td>
                                                <td></td>
                                            </tr>
                                        </tbody>
                                    </table>
                                </div>
                                <div class="d-flex flex-wrap align-items-center gap-2 small mb-3">
                                    <label for="exEnd" class="text-muted">Example for a goal sheet ending on</label>
                                    <input type="date" id="exEnd" class="form-control form-control-sm" style="max-width:170px" value="<?= $h($exampleEnd) ?>">
                                </div>
                                <div class="alert alert-danger small d-none" id="grsProblems"></div>
                                <div class="d-flex flex-wrap gap-2 align-items-center">
                                    <button type="submit" class="btn btn-primary" id="grsSave"><i class="bi bi-check2-circle"></i> Save</button>
                                    <button type="button" class="btn btn-outline-secondary" id="grsDefaults"><i class="bi bi-arrow-counterclockwise"></i> Use defaults</button>
                                    <?php if (MenuConfig::canAccessPage('ipf-management.php')): ?><a href="ipf-management.php" class="btn btn-link">Back to IPF Management</a><?php endif; ?>
                                    <?php if ($last): ?><span class="ms-auto small text-muted"><i class="bi bi-clock-history"></i> Last changed by <?= $h($last['by_name']) ?> on <?= $h(date('d M Y, g:i A', strtotime($last['updated_on']))) ?></span><?php endif; ?>
                                </div>
                            </form>
                        </div>
                    </div>
                </div>
            </div>
        </section>
    </main>

    <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/js/bootstrap.bundle.min.js" integrity="sha384-kenU1KFdBIe4zVF0s0G1M5b4hcpxyD9F7jL+jjXkk+Q2h455rYXK/7HAuoJl+0I4" crossorigin="anonymous"></script>
    <script src="../assets_new/js/main.js"></script>
    <script>
        (function() {
            const DEF = <?= json_encode(GRD_DEFAULTS) ?>, MAX = <?= GRD_MAX ?>;
            const LABELS = <?= json_encode(GRD_LABELS) ?>;
            const steps = ['self', 'manager1', 'manager', 'reviewer'];
            const $ = id => document.getElementById(id);
            const fmt = d => d.toLocaleDateString('en-GB', { weekday: 'short', day: '2-digit', month: '2-digit', year: 'numeric' });
            function bdBefore(ymd, n) {
                const d = new Date(ymd + 'T00:00');
                while (n > 0) { d.setDate(d.getDate() - 1); const w = d.getDay(); if (w !== 0 && w !== 6) n--; }
                return d;
            }
            function check() {
                const p = [];
                Object.keys(DEF).forEach(k => {
                    const v = $('v_' + k).value.trim(), min = k === 'min_days' ? 1 : 0;
                    const ok = /^\d+$/.test(v) && +v >= min && +v <= MAX;
                    $('v_' + k).classList.toggle('is-invalid', !ok);
                    if (!ok) p.push(`${LABELS[k]}: enter a whole number of business days from ${min} to ${MAX}.`);
                });
                for (let i = 1; i < steps.length; i++) {
                    const a = +$('v_' + steps[i - 1]).value, b = +$('v_' + steps[i]).value;
                    if (b > a) { $('v_' + steps[i]).classList.add('is-invalid'); p.push(`${LABELS[steps[i]]} cannot be due before ${LABELS[steps[i - 1]].toLowerCase()}.`); }
                }
                $('grsProblems').innerHTML = p.map(x => '<div>' + x + '</div>').join('');
                $('grsProblems').classList.toggle('d-none', !p.length);
                return !p.length;
            }
            function examples() {
                const end = $('exEnd').value, ok = check();
                steps.forEach(k => $('ex_' + k).textContent = end && ok ? 'Due ' + fmt(bdBefore(end, +$('v_' + k).value)) : '');
            }
            document.querySelectorAll('.grs-in').forEach(i => i.addEventListener('input', examples));
            $('exEnd').addEventListener('change', examples);
            $('grsDefaults').addEventListener('click', () => { Object.entries(DEF).forEach(([k, v]) => $('v_' + k).value = v); examples(); });
            $('grsForm').addEventListener('submit', e => {
                if (!check()) { e.preventDefault(); return; }
                $('grsSave').disabled = true;
                $('grsSave').innerHTML = '<span class="spinner-border spinner-border-sm"></span> Saving...';
            });
            examples();
        })();
    </script>
</body>

</html>
