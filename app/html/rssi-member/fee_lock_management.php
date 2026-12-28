<?php
/*
 * Fee collection lock – fees can only be collected for a month while it is open (unlocked).
 * A month that was never touched counts as locked (as before). Every lock / unlock is added to that month's history.
 */
require_once __DIR__ . "/../../bootstrap.php";
include("../../util/login_util.php");
include("../../util/ui_util.php");
include("../../util/fee_lock_util.php");

if (!isLoggedIn("aid")) {
    $_SESSION["login_redirect"] = $_SERVER["PHP_SELF"];
    $_SESSION["login_redirect_params"] = $_GET;
    header("Location: index.php");
    exit;
}
validation();
require_once __DIR__ . '/config/menu_config.php';

$h = fn($v) => htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');
$MONTHS = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $month = in_array($_POST['month'] ?? '', $MONTHS, true) ? $_POST['month'] : '';
    $year = (int)($_POST['year'] ?? 0);
    $action = ($_POST['action'] ?? '') === 'lock' ? 'lock' : (($_POST['action'] ?? '') === 'unlock' ? 'unlock' : '');
    $reason = trim((string)($_POST['reason'] ?? ''));
    if ($month && $year >= 2000 && $action) {
        $text = ($action === 'lock' ? 'Locked' : 'Unlocked') . " by $fullname on " . date('Y-m-d H:i:s') . ($reason !== '' ? " – $reason" : '');
        $ok = pg_query_params($con, "INSERT INTO fee_collection_lock (month, year, is_locked, locked_by, locked_by_name, locked_at, last_action, action_history)
              VALUES ($1, $2, $3, $4, $5, NOW(), NOW(), $6)
              ON CONFLICT (month, year) DO UPDATE SET is_locked = $3, locked_by = $4, locked_by_name = $5,
                  locked_at = CASE WHEN $3 THEN NOW() ELSE fee_collection_lock.locked_at END, last_action = NOW(),
                  action_history = COALESCE(fee_collection_lock.action_history || '\n', '') || $6",
            [$month, $year, $action === 'lock' ? 't' : 'f', $associatenumber, $fullname, $text]);
        $_SESSION['fl_msg'] = $ok ? ['ok', "$month $year " . ($action === 'lock' ? 'locked' : 'opened for collection') . '.'] : ['bad', 'Could not save. Please try again.'];
    } else {
        $_SESSION['fl_msg'] = ['bad', 'Choose the month and the action.'];
    }
    header("Location: fee_lock_management.php?year=$year");
    exit;
}

fl_auto_sync($con);   // open the new month, lock finished months (once a month)
$year = isset($_GET['year']) ? (int)$_GET['year'] : (int)date('Y');
$years = array_map('intval', pg_fetch_all_columns(pg_query($con, "SELECT DISTINCT year FROM fee_collection_lock")) ?: []);
$years = array_unique(array_merge($years, [(int)date('Y') - 1, (int)date('Y'), (int)date('Y') + 1, $year]));
rsort($years);
$recs = [];
foreach (pg_fetch_all(pg_query_params($con, "SELECT * FROM fee_collection_lock WHERE year::int = $1", [$year])) ?: [] as $r) $recs[$r['month']] = $r;
$msg = $_SESSION['fl_msg'] ?? null;
unset($_SESSION['fl_msg']);
$open = 0;
foreach ($MONTHS as $m) if (isset($recs[$m]) && $recs[$m]['is_locked'] === 'f') $open++;
?>
<!doctype html>
<html lang="en">

<head>
    <!-- Google tag (gtag.js) -->
    <script async src="https://www.googletagmanager.com/gtag/js?id=AW-11316670180"></script>
    <script>
        window.dataLayer = window.dataLayer || [];
        function gtag() { dataLayer.push(arguments); }
        gtag('js', new Date());
        gtag('config', 'AW-11316670180');
    </script>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <?php include 'includes/meta.php' ?>
    <link href="../img/favicon.ico" rel="icon">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <link href="../assets_new/css/style.css?v=1.1.0" rel="stylesheet">
    <link href="../assets_new/css/rssi-modern.css?v=1.0.0" rel="stylesheet">
    <script src="https://cdn.jsdelivr.net/gh/manucaralmo/GlowCookies@3.0.1/src/glowCookies.min.js"></script>
    <script>
        glowCookies.start('en', { analytics: 'G-S25QWTFJ2S', policyLink: 'https://www.rssi.in/disclaimer' });
    </script>
    <?= ui_css() ?>
    <style>
        .fl-grid { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 12px; padding: 16px; }
        @media (max-width: 1100px) { .fl-grid { grid-template-columns: repeat(3, minmax(0, 1fr)); } }
        @media (max-width: 700px) { .fl-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
        .fl-m { border: 1px solid var(--rm-line); border-radius: 14px; padding: 12px; display: flex; flex-direction: column; gap: 6px; background: #fff; }
        .fl-m.open { border-color: #9fd8b3; background: #f3fbf6; }
        .fl-m.now { box-shadow: 0 0 0 3px var(--rm-brand-soft); border-color: var(--rm-brand); }
        .fl-m .t { display: flex; justify-content: space-between; align-items: center; font-weight: 700; }
        .fl-m .ic { font-size: 1.4rem; }
        .fl-m.open .ic { color: #16a34a; } .fl-m .ic { color: #94a3b8; }
        .fl-m .who { font-size: .76rem; color: var(--rm-sub); min-height: 2.2em; }
        .fl-hist { font-size: .8rem; white-space: pre-line; max-height: 50vh; overflow: auto; }
        .fl-hist div { padding: 6px 0; border-bottom: 1px dashed var(--rm-line); }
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
            <?= ui_nav('fees', 'fee_lock_management.php') ?>
            <?php if ($msg): ?><div class="alert alert-<?= $msg[0] === 'ok' ? 'success' : 'danger' ?> alert-dismissible fade show"><?= $h($msg[1]) ?><button type="button" class="btn-close" data-bs-dismiss="alert"></button></div><?php endif; ?>

            <div class="ui-card">
                <div class="ui-head">
                    <div><h6><i class="bi bi-lock"></i> Fee collection lock · <?= $year ?></h6><div class="ui-sub">Fees can be collected only for open months. A month never opened stays locked.</div>
                        <div class="ui-sub mt-1"><i class="bi bi-magic text-primary"></i> <b>Automatic:</b> when a new month starts it opens by itself and earlier months are locked. You can still lock or open any month by hand; that stays until the next month starts.</div></div>
                    <div class="d-flex align-items-center gap-2">
                        <span class="rm-pill <?= $open ? 'ok' : 'muted' ?>"><?= $open ?> open</span>
                        <a class="btn btn-sm btn-light" href="?year=<?= $year - 1 ?>" title="Previous year"><i class="bi bi-chevron-left"></i></a>
                        <form method="get"><select name="year" class="form-select form-select-sm" onchange="this.form.submit()"><?php foreach ($years as $y): ?><option <?= $y === $year ? 'selected' : '' ?>><?= $y ?></option><?php endforeach; ?></select></form>
                        <a class="btn btn-sm btn-light" href="?year=<?= $year + 1 ?>" title="Next year"><i class="bi bi-chevron-right"></i></a>
                    </div>
                </div>
                <div class="fl-grid">
                    <?php foreach ($MONTHS as $i => $m): $r = $recs[$m] ?? null; $isOpen = $r && $r['is_locked'] === 'f'; $now = $m === date('F') && $year === (int)date('Y');
                        $hist = $r ? array_values(array_filter(array_map('trim', preg_split('/\\\\n|\\n/', (string)$r['action_history'])))) : []; ?>
                        <div class="fl-m <?= $isOpen ? 'open' : '' ?> <?= $now ? 'now' : '' ?>">
                            <div class="t"><span><?= $m ?><?= $now ? ' <span class="rm-pill info ms-1">This month</span>' : '' ?></span><i class="bi <?= $isOpen ? 'bi-unlock-fill' : 'bi-lock-fill' ?> ic"></i></div>
                            <div><span class="rm-pill <?= $isOpen ? 'ok' : 'muted' ?>"><?= $isOpen ? 'Open for collection' : 'Locked' ?></span></div>
                            <div class="who"><?= $r && $r['locked_by'] === 'system' ? ($isOpen ? 'Opened' : 'Locked') . ' automatically' . ($r['last_action'] ? '<br>' . $h(date('d M Y, h:i A', strtotime($r['last_action']))) : '') : ($r ? ($isOpen ? 'Opened' : 'Locked') . ($r['locked_by_name'] ? ' by ' . $h($r['locked_by_name']) : '') . ($r['last_action'] ? '<br>' . $h(date('d M Y, h:i A', strtotime($r['last_action']))) : '') : 'Never opened (locked by default)') ?></div>
                            <div class="d-flex gap-2">
                                <button type="button" class="btn btn-sm <?= $isOpen ? 'btn-outline-secondary' : 'btn-outline-success' ?> flex-fill js-act" data-m="<?= $m ?>" data-a="<?= $isOpen ? 'lock' : 'unlock' ?>"><i class="bi <?= $isOpen ? 'bi-lock' : 'bi-unlock' ?>"></i> <?= $isOpen ? 'Lock' : 'Open' ?></button>
                                <?php if ($hist): ?><button type="button" class="btn btn-sm btn-light js-hist" data-m="<?= $m ?>" data-h="<?= $h(json_encode(array_reverse($hist))) ?>" title="History"><i class="bi bi-clock-history"></i></button><?php endif; ?>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>
        </section>
    </main>

    <div class="modal fade" id="actModal" tabindex="-1">
        <div class="modal-dialog modal-dialog-centered">
            <form method="post" class="modal-content">
                <input type="hidden" name="month" id="aMonth"><input type="hidden" name="year" value="<?= $year ?>"><input type="hidden" name="action" id="aAction">
                <div class="modal-header"><h5 class="modal-title" id="aTitle"></h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
                <div class="modal-body">
                    <p class="ui-sub mb-2" id="aInfo"></p>
                    <label class="form-label small fw-semibold" for="aReason">Reason (optional, saved in the history)</label>
                    <input class="form-control" name="reason" id="aReason" maxlength="200" placeholder="e.g. late fees for March">
                </div>
                <div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button class="btn btn-primary" id="aGo"></button></div>
            </form>
        </div>
    </div>
    <div class="modal fade" id="histModal" tabindex="-1">
        <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable"><div class="modal-content">
            <div class="modal-header"><h5 class="modal-title" id="hTitle"></h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
            <div class="modal-body"><div class="fl-hist" id="hBody"></div></div>
        </div></div>
    </div>

    <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/js/bootstrap.bundle.min.js"></script>
    <script src="../assets_new/js/main.js"></script>
    <script>
        const YEAR = <?= $year ?>;
        const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
        document.querySelectorAll('.js-act').forEach(b => b.onclick = () => {
            const lock = b.dataset.a === 'lock';
            document.getElementById('aMonth').value = b.dataset.m; document.getElementById('aAction').value = b.dataset.a;
            document.getElementById('aTitle').textContent = (lock ? 'Lock ' : 'Open ') + b.dataset.m + ' ' + YEAR;
            document.getElementById('aInfo').textContent = lock ? 'No more fees can be collected for this month until it is opened again.' : 'Fees can be collected for this month until it is locked again.';
            const g = document.getElementById('aGo'); g.className = 'btn ' + (lock ? 'btn-secondary' : 'btn-success'); g.textContent = lock ? 'Lock month' : 'Open month';
            document.getElementById('aReason').value = '';
            bootstrap.Modal.getOrCreateInstance('#actModal').show();
        });
        document.querySelectorAll('.js-hist').forEach(b => b.onclick = () => {
            document.getElementById('hTitle').textContent = 'History · ' + b.dataset.m + ' ' + YEAR;
            document.getElementById('hBody').innerHTML = JSON.parse(b.dataset.h).map(x => `<div>${esc(x)}</div>`).join('');
            bootstrap.Modal.getOrCreateInstance('#histModal').show();
        });
    </script>
</body>

</html>
