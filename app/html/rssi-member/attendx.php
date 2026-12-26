<?php
require_once __DIR__ . "/../../bootstrap.php";
include("../../util/login_util.php");

if (!isLoggedIn("aid")) {
    $_SESSION["login_redirect"] = $_SERVER["PHP_SELF"];
    $_SESSION["login_redirect_params"] = $_GET;
    header("Location: index.php");
    exit;
}
validation();
require_once __DIR__ . '/config/menu_config.php';

/*
 * Attendance Portal: every attendance page, grouped by what you want to do.
 * Each link shows only if the person can open that page (Access Panel); a group with no links is hidden.
 * To add a page: add a line to its group below: [page, icon, title, one-line description].
 */
$groups = [
    ['Mark attendance', 'bi-fingerprint', 'Record punches for students and associates.', [
        ['scan.php', 'bi-qr-code-scan', 'QR Attendance Scanner', 'Scan ID card QR codes to record punch-in and punch-out.'],
        ['remote_attendance.php', 'bi-globe2', 'Remote Attendance', 'Mark attendance for someone by name or ID, with a reason, when they cannot scan.'],
    ]],
    ['Today', 'bi-clock', 'Who came in and who needs a follow-up.', [
        ['in_out_tracker.php', 'bi-speedometer2', 'Daily In-Out Report', 'Punch-in and punch-out times for a day, including manual entries.'],
        ['attendance_followup.php', 'bi-person-lines-fill', 'Associate Attendance Follow-up', 'Late entries, missed punches and absences to follow up.'],
    ]],
    ['Monthly reports', 'bi-calendar-check', 'Attendance for a whole month.', [
        ['monthly_attd_report.php', 'bi-people', 'Student Monthly Attendance', 'Day-by-day attendance of students for a month.'],
        ['monthly_attd_report_associate.php', 'bi-person-badge', 'Associate Monthly Attendance', 'Day-by-day attendance of teachers and staff for a month.'],
        ['sas.php', 'bi-clipboard-check', 'Student Attendance Summary (SAS)', 'Attendance of students over a date range you choose.'],
    ]],
    ['Trends', 'bi-graph-up-arrow', 'Patterns over time.', [
        ['user_trend_analytics.php', 'bi-graph-up-arrow', 'User Trend Analytics', 'Active users, active days, new joinees and leavers per month, by academic year.'],
    ]],
];
// keep only the links this person can open
foreach ($groups as $i => $g) {
    $groups[$i][3] = array_values(array_filter($g[3], fn($l) => MenuConfig::canAccessPage($l[0])));
    if (!$groups[$i][3]) unset($groups[$i]);
}
$groups = array_values($groups);
$h = fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <!-- Google tag (gtag.js) -->
    <script async src="https://www.googletagmanager.com/gtag/js?id=AW-11316670180"></script>
    <script>
        window.dataLayer = window.dataLayer || [];

        function gtag() {
            dataLayer.push(arguments);
        }
        gtag('js', new Date());

        gtag('config', 'AW-11316670180');
    </script>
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
        .em-top { display: flex; align-items: center; justify-content: space-between; gap: 12px; flex-wrap: wrap; margin-bottom: 14px; }
        .em-top p { margin: 0; color: var(--rm-sub); font-size: .92rem; }
        .em-search { position: relative; min-width: 260px; }
        .em-search i { position: absolute; left: 11px; top: 50%; transform: translateY(-50%); color: #98a2b3; }
        .em-search input { padding-left: 32px; }
        .em-group { background: #fff; border: 1px solid var(--rm-line); border-radius: var(--rm-radius); margin-bottom: 14px; }
        .em-group > .hd { display: flex; align-items: center; gap: 10px; padding: 12px 16px; border-bottom: 1px solid var(--rm-line); }
        .em-step { width: 26px; height: 26px; border-radius: 50%; background: var(--rm-brand-soft); color: var(--rm-brand); font-weight: 700; font-size: .82rem; display: inline-flex; align-items: center; justify-content: center; flex: none; }
        .em-group > .hd h2 { font-size: 1rem; font-weight: 650; margin: 0; }
        .em-group > .hd span.s { color: var(--rm-sub); font-size: .82rem; }
        .em-links { display: grid; grid-template-columns: repeat(auto-fill, minmax(270px, 1fr)); gap: 10px; padding: 14px 16px; }
        .em-link { display: flex; gap: 12px; align-items: flex-start; padding: 12px 14px; border: 1px solid var(--rm-line); border-radius: 12px; color: inherit; text-decoration: none; transition: background .12s, border-color .12s, transform .12s; }
        .em-link:hover { background: var(--rm-brand-soft); border-color: #cfdcf8; color: inherit; transform: translateY(-1px); }
        .em-link .ic { width: 38px; height: 38px; border-radius: 10px; background: #f3f5f8; color: #5f6b7a; display: inline-flex; align-items: center; justify-content: center; font-size: 1.15rem; flex: none; }
        .em-link:hover .ic { background: #fff; color: var(--rm-brand); }
        .em-link b { display: block; font-weight: 600; font-size: .93rem; color: var(--rm-ink); }
        .em-link span { display: block; font-size: .8rem; color: var(--rm-sub); line-height: 1.4; margin-top: 2px; }
        .em-none { display: none; }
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
            <div class="em-top">
                <p>Record attendance, check today’s punches and see monthly reports.</p>
                <div class="em-search"><i class="bi bi-search"></i><input type="search" class="form-control form-control-sm" id="emSearch" placeholder="Find a page" aria-label="Find a page"></div>
            </div>

            <?php if (!$groups): ?>
                <div class="rm-empty py-5"><i class="bi bi-lock"></i><div>You do not have access to any attendance pages yet.</div></div>
            <?php endif; ?>

            <?php foreach ($groups as $n => $g): ?>
                <div class="em-group">
                    <div class="hd"><span class="em-step"><i class="bi <?= $h($g[1]) ?>"></i></span><h2><?= $h($g[0]) ?></h2><span class="s"><?= $h($g[2]) ?></span></div>
                    <div class="em-links">
                        <?php foreach ($g[3] as $l): ?>
                            <a class="em-link" href="<?= $h($l[0]) ?>" data-q="<?= $h(mb_strtolower($l[2] . ' ' . $l[3] . ' ' . $g[0])) ?>">
                                <span class="ic"><i class="bi <?= $h($l[1]) ?>"></i></span>
                                <div><b><?= $h($l[2]) ?></b><span><?= $h($l[3]) ?></span></div>
                            </a>
                        <?php endforeach; ?>
                    </div>
                </div>
            <?php endforeach; ?>
            <div class="rm-empty py-4 em-none" id="emNone"><i class="bi bi-search"></i><div>No page matches your search.</div></div>
        </section>
    </main>

    <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/js/bootstrap.bundle.min.js" integrity="sha384-kenU1KFdBIe4zVF0s0G1M5b4hcpxyD9F7jL+jjXkk+Q2h455rYXK/7HAuoJl+0I4" crossorigin="anonymous"></script>
    <script src="../assets_new/js/main.js"></script>
    <script>
        // filter the links as you type; hide groups with no match
        document.getElementById('emSearch').addEventListener('input', function () {
            const q = this.value.trim().toLowerCase();
            let any = false;
            document.querySelectorAll('.em-group').forEach(g => {
                let n = 0;
                g.querySelectorAll('.em-link').forEach(a => { const on = !q || a.dataset.q.includes(q); a.style.display = on ? '' : 'none'; if (on) n++; });
                g.style.display = n ? '' : 'none';
                if (n) any = true;
            });
            document.getElementById('emNone').style.display = any ? 'none' : 'block';
        });
    </script>
</body>

</html>
