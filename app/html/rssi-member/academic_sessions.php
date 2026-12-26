<?php
require_once __DIR__ . "/../../bootstrap.php";
include("../../util/login_util.php");
require_once __DIR__ . "/../../util/report_card.php";

if (!isLoggedIn("aid")) {
    $_SESSION["login_redirect"] = $_SERVER["PHP_SELF"];
    $_SESSION["login_redirect_params"] = $_GET;
    header("Location: index.php");
    exit;
}
validation();
date_default_timezone_set('Asia/Kolkata');

/*
 * Academic sessions: the start and end date of each school session (one row per session).
 * Used by the Holistic Progress Card ("New session starts on" = start of the next session). If a session is not set,
 * the first class day from 1 April is used: no holiday and no week-off day (class scheduler), see rc_first_class_day().
 * Admins and Offline Managers can add and edit; others with page access can only view.
 */
$h = fn($v) => htmlspecialchars((string) ($v ?? ''), ENT_QUOTES, 'UTF-8');
$fmt = fn($d) => $d ? date('d/m/Y', strtotime($d)) : '';
$canEdit = ($role === 'Admin' || $role === 'Offline Manager');
$today = date('Y-m-d');
$tableOk = (bool) @pg_query($con, "SELECT 1 FROM academic_sessions LIMIT 0");
$curStart = (int) date('n') >= 4 ? (int) date('Y') : (int) date('Y') - 1;

function as_back(string $msg, bool $ok = true): void
{
    $_SESSION['as_flash'] = [$ok, $msg];
    header('Location: academic_sessions.php');
    exit;
}
$validDate = fn($d) => (bool) preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && checkdate((int) substr($d, 5, 2), (int) substr($d, 8, 2), (int) substr($d, 0, 4));

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$canEdit) as_back('Only Admins and Offline Managers can change sessions.', false);
    if (!$tableOk) as_back('The academic_sessions table is missing. Run migrations/academic_sessions.sql first.', false);
    $p = fn($k) => trim((string) ($_POST[$k] ?? ''));
    $action = $p('action');

    if ($action === 'remove') {
        $r = pg_query_params($con, "DELETE FROM academic_sessions WHERE academic_year = $1", [$p('academic_year')]);
        as_back($r && pg_affected_rows($r) ? 'Session ' . $p('academic_year') . ' removed. The HPC will use the first class day from 1 April for it.' : 'Could not remove the session.', $r && pg_affected_rows($r));
    }

    if ($action === 'save') {
        $orig = $p('orig_year');             // set when editing
        $year = $p('academic_year');
        $from = $p('starts_on');
        $to = $p('ends_on');
        if (!preg_match('/^(\d{4})-(\d{4})$/', $year, $m) || (int) $m[2] !== (int) $m[1] + 1) as_back('Choose a session such as ' . $curStart . '-' . ($curStart + 1) . '.', false);
        if (!$validDate($from) || !$validDate($to)) as_back('Enter both the start and end dates.', false);
        if ($to <= $from) as_back('The end date must be after the start date.', false);
        // the dates should sit around the session's own years (a start a few months either side of April is fine)
        if ($from < ((int) $m[1] - 1) . '-10-01' || $from > $m[1] . '-12-31') as_back('The start date does not look right for session ' . $year . '.', false);
        // no two sessions may overlap
        $o = pg_query_params($con, "SELECT academic_year FROM academic_sessions WHERE academic_year <> $1 AND academic_year <> $2 AND starts_on <= $4::date AND ends_on >= $3::date",
            [$year, $orig, $from, $to]);
        if ($o && pg_num_rows($o)) as_back('These dates overlap session ' . pg_fetch_result($o, 0, 0) . '. Change the dates of one of them first.', false);

        $remarks = $p('remarks') === '' ? null : mb_substr($p('remarks'), 0, 300);
        if ($orig !== '') {
            if ($orig !== $year) {
                $dup = pg_query_params($con, "SELECT 1 FROM academic_sessions WHERE academic_year = $1", [$year]);
                if ($dup && pg_num_rows($dup)) as_back('Session ' . $year . ' already exists.', false);
            }
            $r = pg_query_params($con, "UPDATE academic_sessions SET academic_year = $1, starts_on = $2, ends_on = $3, remarks = $4, updated_by = $5, updated_at = now()
                WHERE academic_year = $6", [$year, $from, $to, $remarks, $associatenumber, $orig]);
            $ok = $r && pg_affected_rows($r);
        } else {
            $r = @pg_query_params($con, "INSERT INTO academic_sessions (academic_year, starts_on, ends_on, remarks, created_by) VALUES ($1, $2, $3, $4, $5)
                ON CONFLICT (academic_year) DO NOTHING", [$year, $from, $to, $remarks, $associatenumber]);
            if ($r && !pg_affected_rows($r)) as_back('Session ' . $year . ' already exists. Use the edit button to change it.', false);
            $ok = $r && pg_affected_rows($r);
        }
        if (!$ok) { error_log('academic_sessions save failed: ' . pg_last_error($con)); as_back('Could not save. Please try again.', false); }
        $msg = 'Session ' . $year . ' saved: ' . $fmt($from) . ' – ' . $fmt($to) . '.';
        // a start on a holiday or week-off day is allowed, but say so
        $firstDay = rc_first_class_day($con, $from);
        if ($firstDay !== $from) $msg .= ' Note: ' . $fmt($from) . ' (' . date('l', strtotime($from)) . ') is a holiday or week-off day at one or more centres; the first class day after it is ' . $fmt($firstDay) . '.';
        as_back($msg);
    }
    as_back('Unknown action.', false);
}

$flash = $_SESSION['as_flash'] ?? null;
unset($_SESSION['as_flash']);

$rows = $tableOk ? (pg_fetch_all(pg_query($con, "SELECT s.*, m.fullname AS by_name FROM academic_sessions s
    LEFT JOIN rssimyaccount_members m ON m.associatenumber = COALESCE(s.updated_by, s.created_by) ORDER BY s.academic_year DESC")) ?: []) : [];
$byYear = array_column($rows, null, 'academic_year');
$current = null;
$next = null;
foreach ($rows as $r) {
    if ($r['starts_on'] <= $today && $r['ends_on'] >= $today) $current = $r;
    if ($r['starts_on'] > $today && (!$next || $r['starts_on'] < $next['starts_on'])) $next = $r;
}
$nextYear = ($curStart + 1) . '-' . ($curStart + 2);
$yearChoices = [];
for ($y = $curStart + 2; $y >= $curStart - 3; $y--) $yearChoices[] = $y . '-' . ($y + 1);
// default start for each session: first class day from 1 April (no holiday, no week-off at any centre)
$defaultStart = [];
foreach (array_unique(array_merge($yearChoices, [$curStart . '-' . ($curStart + 1), $nextYear])) as $y) $defaultStart[$y] = rc_first_class_day($con, substr($y, 0, 4) . '-04-01');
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
        .as-wrap { max-width: 980px; }
        .as-card { background: #fff; border: 1px solid var(--rm-line); border-radius: var(--rm-radius); }
        .as-card > .hd { padding: 12px 16px; border-bottom: 1px solid var(--rm-line); display: flex; align-items: center; gap: 8px; flex-wrap: wrap; }
        .as-card > .hd h2 { font-size: 1rem; font-weight: 650; margin: 0; }
        .as-table { margin: 0; font-size: .9rem; }
        .as-table th { font-size: .74rem; text-transform: uppercase; letter-spacing: .04em; color: var(--rm-sub); font-weight: 600; background: #fafbfc; white-space: nowrap; }
        .as-table td { vertical-align: middle; }
        .as-table tr > :first-child { padding-left: 16px; }
        .as-table tr.past td { color: #8a94a3; }
        .as-sub { font-size: .76rem; color: var(--rm-sub); }
        .as-icon { width: 30px; height: 30px; border: 1px solid var(--rm-line); border-radius: 8px; background: #fff; color: #5f6368; display: inline-flex; align-items: center; justify-content: center; }
        .as-icon:hover { color: var(--rm-brand); background: var(--rm-brand-soft); }
        .as-icon.del:hover { color: #b42318; background: #fdeeee; }
        .as-note { font-size: .82rem; color: var(--rm-sub); padding: 12px 16px; border-top: 1px solid var(--rm-line); }
        .as-modal .form-label { font-size: .82rem; font-weight: 600; margin-bottom: 3px; }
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

        <section class="section as-wrap">
            <?php if (!$tableOk): ?><div class="alert alert-warning"><i class="bi bi-exclamation-triangle"></i> The <code>academic_sessions</code> table is missing. Run <code>migrations/academic_sessions.sql</code> first.</div><?php endif; ?>
            <?php if ($flash): ?><div class="alert alert-<?= $flash[0] ? 'success' : 'danger' ?> alert-dismissible fade show"><i class="bi <?= $flash[0] ? 'bi-check2-circle' : 'bi-exclamation-triangle' ?>"></i> <?= $h($flash[1]) ?><button type="button" class="btn-close" data-bs-dismiss="alert"></button></div><?php endif; ?>
            <?php
            // Year transition reminder (util/year_transition.php)
            require_once __DIR__ . '/../../util/year_transition.php'; require_once __DIR__ . '/config/menu_config.php';
            if (class_exists('MenuConfig') && MenuConfig::canAccessPage(YT_PAGE)) { yt_apply_due($con); echo yt_alert_html($con); }
            ?>

            <div class="rm-stats" style="grid-template-columns: repeat(2, minmax(0, 1fr))">
                <div class="rm-stat hl"><i class="bi bi-calendar-check"></i><div class="k">Current session</div>
                    <div class="v"><?= $current ? $h($current['academic_year']) : $h($curStart . '-' . ($curStart + 1)) ?></div>
                    <div class="n"><?= $current ? $fmt($current['starts_on']) . ' – ' . $fmt($current['ends_on']) : 'Not set · from ' . $fmt($defaultStart[$curStart . '-' . ($curStart + 1)]) . ' assumed' ?></div></div>
                <div class="rm-stat"><i class="bi bi-calendar-plus"></i><div class="k">Next session starts on</div>
                    <?php $nx = $byYear[$nextYear] ?? null; ?>
                    <div class="v"><?= $fmt($nx ? $nx['starts_on'] : $defaultStart[$nextYear]) ?></div>
                    <div class="n"><?= $h($nextYear) ?> · <?= $nx ? 'set here' : 'not set yet · first class day from 1 April' ?></div></div>
            </div>

            <div class="as-card">
                <div class="hd">
                    <h2>Academic sessions</h2>
                    <span class="as-sub"><?= count($rows) ?> set</span>
                    <?php if ($canEdit && $tableOk): ?><button type="button" class="btn btn-primary btn-sm ms-auto js-add"><i class="bi bi-plus-lg"></i> Add session</button><?php endif; ?>
                </div>
                <?php if (!$rows): ?>
                    <div class="rm-empty py-5"><i class="bi bi-calendar3"></i><div>No sessions set yet.</div><div class="as-sub">Until a session is added, the first class day from 1 April is used.</div></div>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="table as-table">
                            <thead><tr><th>Session</th><th>Starts on</th><th>Ends on</th><th>Status</th><th>Remarks</th><?php if ($canEdit): ?><th></th><?php endif; ?></tr></thead>
                            <tbody>
                                <?php foreach ($rows as $r):
                                    $st = $r['starts_on'] > $today ? 'upcoming' : ($r['ends_on'] < $today ? 'past' : 'current'); ?>
                                    <tr class="<?= $st === 'past' ? 'past' : '' ?>">
                                        <td><b><?= $h(substr($r['academic_year'], 0, 4) . '–' . substr($r['academic_year'], -2)) ?></b><div class="as-sub"><?= $h($r['academic_year']) ?></div></td>
                                        <td class="text-nowrap"><?= $fmt($r['starts_on']) ?><div class="as-sub"><?= date('l', strtotime($r['starts_on'])) ?></div></td>
                                        <td class="text-nowrap"><?= $fmt($r['ends_on']) ?></td>
                                        <td><?= $st === 'current' ? '<span class="rm-pill ok">Current</span>' : ($st === 'upcoming' ? '<span class="rm-pill info">Upcoming</span>' : '<span class="rm-pill muted">Past</span>') ?></td>
                                        <td title="Updated by <?= $h($r['by_name'] ?: ($r['updated_by'] ?: $r['created_by'])) ?>"><?= $r['remarks'] ? $h($r['remarks']) : '<span class="as-sub">–</span>' ?></td>
                                        <?php if ($canEdit): ?>
                                            <td class="text-end text-nowrap" style="width:1%">
                                                <button type="button" class="as-icon js-edit" title="Edit" aria-label="Edit" data-year="<?= $h($r['academic_year']) ?>" data-from="<?= $h($r['starts_on']) ?>" data-to="<?= $h($r['ends_on']) ?>" data-remarks="<?= $h($r['remarks']) ?>"><i class="bi bi-pencil"></i></button>
                                                <form method="post" class="d-inline" onsubmit="return confirm('Remove session <?= $h($r['academic_year']) ?>? The HPC will use 1 April instead.')">
                                                    <input type="hidden" name="action" value="remove"><input type="hidden" name="academic_year" value="<?= $h($r['academic_year']) ?>">
                                                    <button class="as-icon del" title="Remove" aria-label="Remove"><i class="bi bi-trash3"></i></button>
                                                </form>
                                            </td>
                                        <?php endif; ?>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
                <div class="as-note"><i class="bi bi-info-circle"></i> The Holistic Progress Card prints the <b>next</b> session's start date as “New session starts on”. If that session isn't set here, it prints the first class day from 1 April at the student's centre, skipping holidays and week-off days from the class scheduler. Moving students to their next class is done on <a href="year_transition.php">Year Transition</a>.<?= $canEdit ? '' : ' Only Admins and Offline Managers can make changes.' ?></div>
            </div>
        </section>
    </main>

    <?php if ($canEdit && $tableOk): ?>
        <div class="modal fade as-modal" id="asModal" tabindex="-1" aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered">
                <form method="post" class="modal-content" id="asForm">
                    <input type="hidden" name="action" value="save">
                    <input type="hidden" name="orig_year" id="f_orig">
                    <div class="modal-header"><h5 class="modal-title" id="asTitle">Add session</h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
                    <div class="modal-body">
                        <div class="row g-3">
                            <div class="col-12"><label class="form-label" for="f_year">Session</label>
                                <select name="academic_year" id="f_year" class="form-select" required>
                                    <?php foreach ($yearChoices as $y): ?><option value="<?= $y ?>" data-start="<?= $h($defaultStart[$y] ?? '') ?>" <?= $y === $nextYear ? 'selected' : '' ?>><?= $y ?></option><?php endforeach; ?>
                                </select></div>
                            <div class="col-6"><label class="form-label" for="f_from">Starts on</label><input type="date" name="starts_on" id="f_from" class="form-control" required><div class="form-text" id="f_from_help">First class day from 1 April (no holiday or week-off)</div></div>
                            <div class="col-6"><label class="form-label" for="f_to">Ends on</label><input type="date" name="ends_on" id="f_to" class="form-control" required></div>
                            <div class="col-12"><label class="form-label" for="f_rem">Remarks <span class="text-muted fw-normal">(optional)</span></label><input name="remarks" id="f_rem" class="form-control" maxlength="300" placeholder="e.g. Classes resume after summer camp"></div>
                        </div>
                    </div>
                    <div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button class="btn btn-primary">Save</button></div>
                </form>
            </div>
        </div>
    <?php endif; ?>

    <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/js/bootstrap.bundle.min.js" integrity="sha384-kenU1KFdBIe4zVF0s0G1M5b4hcpxyD9F7jL+jjXkk+Q2h455rYXK/7HAuoJl+0I4" crossorigin="anonymous"></script>
    <script src="../assets_new/js/main.js"></script>
    <?php if ($canEdit && $tableOk): ?>
        <script>
            (() => {
                const $ = id => document.getElementById(id), year = $('f_year');
                // new session: suggest the first class day from 1 April (worked out on the server) – 31 March
                const suggest = () => { const o = year.selectedOptions[0], y = parseInt(year.value, 10);
                    if (!$('f_orig').value && y) { $('f_from').value = (o && o.dataset.start) || y + '-04-01'; $('f_to').value = (y + 1) + '-03-31'; } };
                const open = (d = {}) => {
                    $('asForm').reset();
                    $('asTitle').textContent = d.year ? 'Edit session ' + d.year : 'Add session';
                    $('f_orig').value = d.year || '';
                    if (d.year) { if (![...year.options].some(o => o.value === d.year)) year.add(new Option(d.year, d.year)); year.value = d.year; }
                    if (d.year) { $('f_from').value = d.from; $('f_to').value = d.to; $('f_rem').value = d.remarks || ''; } else suggest();
                    $('f_from_help').classList.toggle('d-none', !!d.year);
                    bootstrap.Modal.getOrCreateInstance('#asModal').show();
                };
                document.querySelector('.js-add')?.addEventListener('click', () => open());
                document.querySelectorAll('.js-edit').forEach(b => b.addEventListener('click', () => open(b.dataset)));
                year.addEventListener('change', suggest);
                $('f_from').addEventListener('change', () => { $('f_to').min = $('f_from').value; });
            })();
        </script>
    <?php endif; ?>
</body>

</html>
