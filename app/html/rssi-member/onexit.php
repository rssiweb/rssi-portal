<?php
require_once __DIR__ . "/../../bootstrap.php";
include("../../util/login_util.php");

if (!isLoggedIn("aid")) {
    $_SESSION["login_redirect"] = $_SERVER["PHP_SELF"];
    header("Location: index.php");
    exit;
}
validation();

$h = fn($v) => htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');
$d = fn($v) => $v ? date('d M Y', strtotime($v)) : '';
$q = trim((string)($_GET['get_aid'] ?? $_GET['q'] ?? ''));

// Academic year (April–March). Opens on the current year; older years or "all" on request.
$curStart = (int)date('Y') - ((int)date('n') < 4 ? 1 : 0);
$years = [];
for ($y = $curStart; $y >= 2021; $y--) $years[] = $y . '-' . ($y + 1);
$year = $_GET['year'] ?? $years[0];
if ($year !== 'all' && !in_array($year, $years, true)) $year = $years[0];

// Everyone with an onboarding or an exit record
$params = [];
$conds = [];
if ($year !== 'all') {
    [$ys, $ye] = explode('-', $year);
    $params[] = "$ys-04-01";
    $params[] = ((int)$ye) . '-04-01';
    // any step (started or completed, onboarding or exit) inside the year
    $conds[] = '(' . implode(' OR ', array_map(fn($c) => "(t.$c >= \$1::date AND t.$c < \$2::date)", ['onboard_initiated_on', 'onboarding_submitted_on', 'exit_initiated_on', 'exit_submitted_on'])) . ')';
}
if ($q !== '') {
    $params[] = '%' . $q . '%';
    $n = '$' . count($params);
    $conds[] = "(t.associate_id ILIKE $n OR m.fullname ILIKE $n)";
}
$where = $conds ? 'WHERE ' . implode(' AND ', $conds) : '';
$r = pg_query_params($con, "SELECT t.*, m.fullname, m.filterstatus, m.position
    FROM (
        SELECT COALESCE(o.onboarding_associate_id, x.exit_associate_id) AS associate_id,
               o.onboard_initiated_on, o.onboarding_submitted_on, o.onboarding_flag,
               x.exit_initiated_on, x.exit_submitted_on, x.exit_flag
        FROM onboarding o
        FULL OUTER JOIN associate_exit x ON x.exit_associate_id = o.onboarding_associate_id
    ) t
    LEFT JOIN rssimyaccount_members m ON m.associatenumber = t.associate_id
    $where
    ORDER BY GREATEST(t.exit_initiated_on, t.onboard_initiated_on, t.onboarding_submitted_on, t.exit_submitted_on) DESC NULLS LAST", $params);
$rows = $r ? (pg_fetch_all($r) ?: []) : [];

$stage = function ($x) {
    if ($x['exit_initiated_on']) return $x['exit_flag'] === 'yes' ? 'exited' : 'exiting';
    if ($x['onboard_initiated_on']) return $x['onboarding_flag'] === 'yes' ? 'onboarded' : 'onboarding';
    return 'none';
};
$count = ['all' => count($rows), 'onboarding' => 0, 'onboarded' => 0, 'exiting' => 0, 'exited' => 0, 'none' => 0];
foreach ($rows as &$x) { $x['stage'] = $stage($x); $count[$x['stage']]++; }
unset($x);
$pill = [
    'onboarding' => ['wait', 'Onboarding pending'], 'onboarded' => ['ok', 'Onboarded'],
    'exiting' => ['wait', 'Exit pending'], 'exited' => ['muted', 'Exited'], 'none' => ['muted', 'Not started'],
];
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
        .oe-bar { display: flex; gap: 8px; align-items: center; flex-wrap: wrap; margin-bottom: 12px; }
        .oe-seg { display: inline-flex; background: #fff; border: 1px solid var(--rm-line); border-radius: 10px; padding: 3px; flex-wrap: wrap; }
        .oe-seg button { border: 0; background: none; padding: 5px 12px; border-radius: 8px; font-size: .84rem; font-weight: 600; color: #5f6368; }
        .oe-seg button.on { background: var(--rm-brand-soft); color: var(--rm-brand); }
        .oe-seg button .n { color: #9aa0a6; font-weight: 500; margin-left: 3px; }
        .oe-card { background: #fff; border: 1px solid var(--rm-line); border-radius: var(--rm-radius); padding: 6px 18px; }
        .oe-t { width: 100%; border-collapse: collapse; font-size: .9rem; }
        .oe-t th { color: var(--rm-sub); font-weight: 600; font-size: .72rem; text-transform: uppercase; letter-spacing: .04em; padding: 10px 8px; border-bottom: 1px solid var(--rm-line); white-space: nowrap; }
        .oe-t td { padding: 11px 8px; border-bottom: 1px solid #eef1f5; vertical-align: top; }
        .oe-t tr:last-child td { border-bottom: 0; }
        .oe-step { font-size: .84rem; white-space: nowrap; }
        .oe-step i { margin-right: 4px; }
        .oe-step .ok { color: var(--rm-ok); }
        .oe-step .wait { color: #b7791f; }
        .oe-acts { display: flex; gap: 6px; justify-content: flex-end; flex-wrap: wrap; }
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
            <div class="rm-stats">
                <div class="rm-stat <?= $count['onboarding'] ? 'hl' : '' ?>"><i class="bi bi-person-plus"></i><div class="k">Onboarding pending</div><div class="v"><?= $count['onboarding'] ?></div><div class="n">Started, form not done</div></div>
                <div class="rm-stat"><i class="bi bi-person-check"></i><div class="k">Onboarded</div><div class="v"><?= $count['onboarded'] ?></div><div class="n">Still with us</div></div>
                <div class="rm-stat <?= $count['exiting'] ? 'hl' : '' ?>"><i class="bi bi-person-dash"></i><div class="k">Exit pending</div><div class="v"><?= $count['exiting'] ?></div><div class="n">Started, form not done</div></div>
                <div class="rm-stat"><i class="bi bi-box-arrow-right"></i><div class="k">Exited</div><div class="v"><?= $count['exited'] ?></div><div class="n">Exit form completed</div></div>
            </div>

            <div class="oe-bar">
                <form method="GET" class="d-flex gap-2 m-0 flex-wrap">
                    <select name="year" class="form-select form-select-sm" style="width:auto" onchange="this.form.submit()" aria-label="Academic year">
                        <?php foreach ($years as $y): ?><option value="<?= $y ?>" <?= $year === $y ? 'selected' : '' ?>><?= $y ?><?= $y === $years[0] ? ' (current)' : '' ?></option><?php endforeach; ?>
                        <option value="all" <?= $year === 'all' ? 'selected' : '' ?>>All years</option>
                    </select>
                    <input type="search" name="q" class="form-control form-control-sm" style="width:260px" placeholder="Associate number or name" value="<?= $h($q) ?>">
                    <button class="btn btn-light btn-sm"><i class="bi bi-search"></i> Search</button>
                    <?php if ($q !== '' || $year !== $years[0]): ?><a href="onexit.php" class="btn btn-link btn-sm">Clear</a><?php endif; ?>
                </form>
                <div class="oe-seg ms-auto" id="tabs">
                    <?php foreach (['all' => 'All', 'onboarding' => 'Onboarding pending', 'onboarded' => 'Onboarded', 'exiting' => 'Exit pending', 'exited' => 'Exited'] as $k => $label): ?>
                        <button type="button" data-s="<?= $k ?>" class="<?= $k === 'all' ? 'on' : '' ?>"><?= $label ?><span class="n"><?= $count[$k] ?></span></button>
                    <?php endforeach; ?>
                </div>
            </div>

            <div class="oe-card">
                <?php if (!$rows): ?>
                    <div class="rm-empty"><i class="bi bi-person-x"></i><?= $q !== '' ? 'No associate matches “' . $h($q) . '”.' : ($year === 'all' ? 'No onboarding or exit records yet.' : 'Nothing started or completed in ' . $h($year) . '. Pick an earlier year or “All years” to see older records.') ?></div>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="oe-t">
                            <thead><tr><th>Associate</th><th>Stage</th><th>Onboarding</th><th>Exit</th><th></th></tr></thead>
                            <tbody>
                                <?php foreach ($rows as $x): [$pc, $pl] = $pill[$x['stage']]; ?>
                                    <tr data-s="<?= $x['stage'] ?>">
                                        <td><div class="fw-semibold"><?= $h($x['fullname'] ?: $x['associate_id']) ?></div><div class="rm-meta"><?= $h($x['associate_id']) ?><?= $x['position'] ? ' · ' . $h(implode('-', array_slice(explode('-', $x['position']), 0, 2))) : '' ?><?= $x['filterstatus'] ? ' · ' . $h($x['filterstatus']) : '' ?></div></td>
                                        <td><span class="rm-pill <?= $pc ?>"><?= $pl ?></span></td>
                                        <td class="oe-step">
                                            <?php if (!$x['onboard_initiated_on']): ?><span class="rm-meta">—</span>
                                            <?php elseif ($x['onboarding_flag'] === 'yes'): ?><span class="ok"><i class="bi bi-check-circle-fill"></i></span>Done <?= $h($d($x['onboarding_submitted_on'])) ?>
                                            <?php else: ?><span class="wait"><i class="bi bi-clock"></i></span>Started <?= $h($d($x['onboard_initiated_on'])) ?><?php endif; ?>
                                        </td>
                                        <td class="oe-step">
                                            <?php if (!$x['exit_initiated_on']): ?><span class="rm-meta">—</span>
                                            <?php elseif ($x['exit_flag'] === 'yes'): ?><span class="ok"><i class="bi bi-check-circle-fill"></i></span>Done <?= $h($d($x['exit_submitted_on'])) ?>
                                            <?php else: ?><span class="wait"><i class="bi bi-clock"></i></span>Started <?= $h($d($x['exit_initiated_on'])) ?><?php endif; ?>
                                        </td>
                                        <td>
                                            <div class="oe-acts">
                                                <?php if ($x['onboard_initiated_on']): ?><a class="btn btn-light btn-sm" href="onboarding.php?associate-number=<?= urlencode($x['associate_id']) ?>"><?= $x['onboarding_flag'] === 'yes' ? 'Onboarding form' : 'Complete onboarding' ?></a><?php endif; ?>
                                                <?php if ($x['exit_initiated_on']): ?><a class="btn btn-light btn-sm" href="exit.php?associate-number=<?= urlencode($x['associate_id']) ?>"><?= $x['exit_flag'] === 'yes' ? 'Exit form' : 'Complete exit' ?></a><?php endif; ?>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <div class="rm-empty" id="noneHere" hidden><i class="bi bi-funnel"></i>Nobody at this stage.</div>
                <?php endif; ?>
            </div>
        </section>
    </main>

    <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/js/bootstrap.bundle.min.js" integrity="sha384-kenU1KFdBIe4zVF0s0G1M5b4hcpxyD9F7jL+jjXkk+Q2h455rYXK/7HAuoJl+0I4" crossorigin="anonymous"></script>
    <script src="../assets_new/js/main.js"></script>
    <script>
        document.querySelectorAll('#tabs button').forEach(b => b.addEventListener('click', () => {
            document.querySelectorAll('#tabs button').forEach(x => x.classList.toggle('on', x === b));
            let shown = 0;
            document.querySelectorAll('.oe-t tbody tr').forEach(tr => { const ok = b.dataset.s === 'all' || tr.dataset.s === b.dataset.s; tr.hidden = !ok; if (ok) shown++; });
            const n = document.getElementById('noneHere'); if (n) n.hidden = shown > 0;
        }));
    </script>
</body>

</html>
