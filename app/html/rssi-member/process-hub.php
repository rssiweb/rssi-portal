<?php
/*
 * Process Hub – what is waiting in onboarding, exit and student registration, with the visitor desk one click away.
 * Each list opens the same page as before (onboarding.php / exit.php / admission_admin.php).
 */
require_once __DIR__ . "/../../bootstrap.php";
include("../../util/login_util.php");

if (!isLoggedIn("aid")) {
    $_SESSION["login_redirect"] = $_SERVER["PHP_SELF"];
    $_SESSION["login_redirect_params"] = $_GET;
    header("Location: index.php");
    exit;
}
validation();

$h = fn($v) => htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');
$fetch = fn($sql) => (($r = @pg_query($con, $sql)) ? (pg_fetch_all($r) ?: []) : []);

$onboarding = $fetch("SELECT m.associatenumber, m.fullname, m.doj, m.engagement, m.position, m.depb, m.photo,
        o.onboard_initiated_on AS started_on, ib.fullname AS started_by
    FROM onboarding o
    JOIN rssimyaccount_members m ON m.associatenumber = o.onboarding_associate_id
    LEFT JOIN rssimyaccount_members ib ON ib.associatenumber = o.onboard_initiated_by
    WHERE o.onboarding_flag IS NULL
    ORDER BY o.onboard_initiated_on NULLS LAST, m.doj");

$exits = $fetch("SELECT m.associatenumber, m.fullname, m.effectivedate, m.engagement, m.position, m.depb, m.photo,
        x.exit_initiated_on AS started_on, ib.fullname AS started_by
    FROM associate_exit x
    JOIN rssimyaccount_members m ON m.associatenumber = x.exit_associate_id
    LEFT JOIN rssimyaccount_members ib ON ib.associatenumber = x.exit_initiated_by
    WHERE x.exit_flag IS NULL
    ORDER BY m.effectivedate NULLS LAST, x.exit_initiated_on");

// Students whose registration is not finished yet (no photo), as before.
$students = $fetch("SELECT student_id, studentname, emailaddress, contact, preferredbranch, doa, module, class, category
    FROM rssimyprofile_student
    WHERE photourl IS NULL AND (filterstatus IS NULL OR filterstatus = 'Active')
    ORDER BY doa DESC NULLS LAST, student_id DESC");

$tabs = [
    'onboarding' => ['Onboarding', 'bi-person-plus', count($onboarding)],
    'exit' => ['Exit', 'bi-person-dash', count($exits)],
    'admission' => ['Student registration', 'bi-mortarboard', count($students)],
];
$tab = isset($tabs[$_GET['tab'] ?? '']) ? $_GET['tab'] : ($onboarding ? 'onboarding' : ($exits ? 'exit' : ($students ? 'admission' : 'onboarding')));

$day = fn($d) => $d && strtotime($d) ? date('d M Y', strtotime($d)) : '–';
$ago = function ($d) {
    if (!$d || !strtotime($d)) return '';
    $n = (int)floor((strtotime(date('Y-m-d')) - strtotime(date('Y-m-d', strtotime($d)))) / 86400);
    return $n <= 0 ? 'today' : ($n === 1 ? 'yesterday' : "$n days ago");
};
$until = function ($d) {
    if (!$d || !strtotime($d)) return ['', 'muted'];
    $n = (int)floor((strtotime(date('Y-m-d', strtotime($d))) - strtotime(date('Y-m-d'))) / 86400);
    if ($n < 0) return [abs($n) . ' day' . (abs($n) === 1 ? '' : 's') . ' past', 'bad'];
    if ($n === 0) return ['today', 'wait'];
    return ["in $n day" . ($n === 1 ? '' : 's'), $n <= 7 ? 'wait' : 'info'];
};
$avatar = function ($name, $photo) use ($h) {
    $i = mb_strtoupper(mb_substr(trim((string)$name), 0, 1)) ?: '?';
    return $photo && preg_match('~^https?://~', $photo)
        ? '<span class="ph-av"><img src="' . $h($photo) . '" alt="" loading="lazy" onerror="this.remove()">' . $h($i) . '</span>'
        : '<span class="ph-av">' . $h($i) . '</span>';
};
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
    <style>
        .ph-cards { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 14px; margin-bottom: 16px; }
        @media (max-width: 1100px) { .ph-cards { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
        @media (max-width: 560px) { .ph-cards { grid-template-columns: 1fr; } }
        .ph-c { background: #fff; border: 1px solid var(--rm-line); border-radius: var(--rm-radius); padding: 16px; display: flex; flex-direction: column; gap: 8px; color: inherit; text-decoration: none; transition: border-color .15s, box-shadow .15s; }
        .ph-c:hover { border-color: #b9cbf3; box-shadow: 0 4px 14px rgba(30, 60, 120, .07); color: inherit; }
        .ph-c.on { border-color: var(--rm-brand); box-shadow: 0 0 0 3px var(--rm-brand-soft); }
        .ph-ic { width: 40px; height: 40px; border-radius: 12px; display: inline-flex; align-items: center; justify-content: center; font-size: 1.2rem; }
        .ph-ic.g { background: #e7f6ec; color: #18794e; } .ph-ic.r { background: #fdecec; color: #b42318; } .ph-ic.b { background: var(--rm-brand-soft); color: var(--rm-brand); } .ph-ic.y { background: #fff4de; color: #9a6200; }
        .ph-c .t { font-weight: 700; }
        .ph-c .d { font-size: .82rem; color: var(--rm-sub); flex: 1; }
        .ph-c .num { font-size: 1.7rem; font-weight: 700; line-height: 1; }
        .ph-c .num small { font-size: .78rem; font-weight: 500; color: var(--rm-sub); }
        .ph-box { background: #fff; border: 1px solid var(--rm-line); border-radius: var(--rm-radius); }
        .ph-tabs { display: flex; gap: 4px; border-bottom: 1px solid var(--rm-line); padding: 0 12px; overflow-x: auto; }
        .ph-tabs a { padding: 11px 12px; color: var(--rm-sub); text-decoration: none; border-bottom: 2px solid transparent; white-space: nowrap; font-weight: 600; font-size: .9rem; }
        .ph-tabs a.on { color: var(--rm-brand); border-color: var(--rm-brand); }
        .ph-tabs .cnt { display: inline-block; min-width: 20px; padding: 0 6px; border-radius: 999px; background: #eef1f5; font-size: .72rem; margin-left: 4px; text-align: center; }
        .ph-tabs a.on .cnt { background: var(--rm-brand-soft); }
        .ph-bar { display: flex; gap: 8px; align-items: center; padding: 12px 16px; flex-wrap: wrap; }
        table.ph-t { width: 100%; border-collapse: collapse; font-size: .87rem; }
        table.ph-t th { font-size: .7rem; text-transform: uppercase; letter-spacing: .04em; color: var(--rm-sub); font-weight: 600; padding: 8px 16px; border-bottom: 1px solid var(--rm-line); background: #fafbfd; white-space: nowrap; }
        table.ph-t td { padding: 10px 16px; border-bottom: 1px solid #eef1f5; vertical-align: middle; }
        table.ph-t tr:last-child td { border-bottom: 0; }
        .ph-who { display: flex; gap: 10px; align-items: center; }
        .ph-av { position: relative; width: 36px; height: 36px; border-radius: 50%; background: var(--rm-brand-soft); color: var(--rm-brand); display: inline-flex; align-items: center; justify-content: center; font-weight: 700; flex: none; overflow: hidden; }
        .ph-av img { position: absolute; inset: 0; width: 100%; height: 100%; object-fit: cover; }
        .ph-sub { font-size: .78rem; color: var(--rm-sub); }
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
            <div class="ph-cards">
                <a class="ph-c <?= $tab === 'onboarding' ? 'on' : '' ?>" href="?tab=onboarding">
                    <span class="ph-ic g"><i class="bi bi-person-plus"></i></span>
                    <span class="t">Onboarding</span>
                    <span class="d">New associates still to finish joining: documents, OTP sign-off and reporting.</span>
                    <span class="num"><?= count($onboarding) ?> <small>waiting</small></span>
                </a>
                <a class="ph-c <?= $tab === 'exit' ? 'on' : '' ?>" href="?tab=exit">
                    <span class="ph-ic r"><i class="bi bi-person-dash"></i></span>
                    <span class="t">Exit</span>
                    <span class="d">Associates leaving: clearances, exit interview and handover.</span>
                    <span class="num"><?= count($exits) ?> <small>waiting</small></span>
                </a>
                <a class="ph-c <?= $tab === 'admission' ? 'on' : '' ?>" href="?tab=admission">
                    <span class="ph-ic b"><i class="bi bi-mortarboard"></i></span>
                    <span class="t">Student registration</span>
                    <span class="d">Admissions not finished yet (no photo on the profile).</span>
                    <span class="num"><?= count($students) ?> <small>waiting</small></span>
                </a>
                <a class="ph-c" href="visitor.php">
                    <span class="ph-ic y"><i class="bi bi-door-open"></i></span>
                    <span class="t">Visitor registration</span>
                    <span class="d">Register and track visitors to the centre.</span>
                    <span class="num" style="font-size:.95rem;color:var(--rm-brand)">Open <i class="bi bi-arrow-right"></i></span>
                </a>
            </div>

            <div class="ph-box">
                <div class="ph-tabs">
                    <?php foreach ($tabs as $k => [$label, $icon, $n]): ?>
                        <a href="?tab=<?= $k ?>" class="<?= $k === $tab ? 'on' : '' ?>"><i class="bi <?= $icon ?>"></i> <?= $label ?><span class="cnt"><?= $n ?></span></a>
                    <?php endforeach; ?>
                </div>
                <div class="ph-bar">
                    <div class="input-group input-group-sm" style="max-width:320px"><span class="input-group-text bg-white"><i class="bi bi-search"></i></span>
                        <input type="search" class="form-control" id="q" placeholder="<?= $tab === 'admission' ? 'Name, ID, branch, phone' : 'Name, ID, branch' ?>"></div>
                    <span class="ph-sub ms-auto" id="shown"></span>
                </div>

                <?php if ($tab === 'onboarding'): ?>
                    <?php if (!$onboarding): ?><div class="rm-empty py-5"><i class="bi bi-check2-circle"></i>No onboarding waiting. All caught up.</div><?php else: ?>
                        <div class="table-responsive"><table class="ph-t" id="tbl">
                            <thead><tr><th>Associate</th><th>Joining</th><th>Engagement</th><th>Branch</th><th>Started</th><th></th></tr></thead>
                            <tbody>
                                <?php foreach ($onboarding as $r): [$u, $uc] = $until($r['doj']); if ($uc === 'bad') { $u = 'joined ' . $ago($r['doj']); $uc = 'muted'; } ?>
                                    <tr data-q="<?= $h(strtolower($r['fullname'] . ' ' . $r['associatenumber'] . ' ' . $r['depb'] . ' ' . $r['position'])) ?>">
                                        <td><div class="ph-who"><?= $avatar($r['fullname'], $r['photo']) ?><div><b><?= $h($r['fullname']) ?></b><div class="ph-sub"><?= $h($r['associatenumber']) ?><?= $r['position'] ? ' · ' . $h($r['position']) : '' ?></div></div></div></td>
                                        <td style="white-space:nowrap"><?= $day($r['doj']) ?><?= $u ? '<div><span class="rm-pill ' . $uc . '">' . $h($u) . '</span></div>' : '' ?></td>
                                        <td><?= $h($r['engagement']) ?></td>
                                        <td><?= $h($r['depb']) ?></td>
                                        <td class="ph-sub"><?= $r['started_on'] ? $h($ago($r['started_on'])) . ($r['started_by'] ? '<br>by ' . $h($r['started_by']) : '') : '–' ?></td>
                                        <td class="text-end"><a class="btn btn-sm btn-primary" href="onboarding.php?associate-number=<?= urlencode($r['associatenumber']) ?>">Continue <i class="bi bi-arrow-right"></i></a></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table></div>
                    <?php endif; ?>

                <?php elseif ($tab === 'exit'): ?>
                    <?php if (!$exits): ?><div class="rm-empty py-5"><i class="bi bi-check2-circle"></i>No exits waiting. All caught up.</div><?php else: ?>
                        <div class="table-responsive"><table class="ph-t" id="tbl">
                            <thead><tr><th>Associate</th><th>Last working day</th><th>Engagement</th><th>Branch</th><th>Started</th><th></th></tr></thead>
                            <tbody>
                                <?php foreach ($exits as $r): [$u, $uc] = $until($r['effectivedate']); ?>
                                    <tr data-q="<?= $h(strtolower($r['fullname'] . ' ' . $r['associatenumber'] . ' ' . $r['depb'] . ' ' . $r['position'])) ?>">
                                        <td><div class="ph-who"><?= $avatar($r['fullname'], $r['photo']) ?><div><b><?= $h($r['fullname']) ?></b><div class="ph-sub"><?= $h($r['associatenumber']) ?><?= $r['position'] ? ' · ' . $h($r['position']) : '' ?></div></div></div></td>
                                        <td style="white-space:nowrap"><?= $r['effectivedate'] ? $day($r['effectivedate']) . ($u ? '<div><span class="rm-pill ' . $uc . '">' . $h($u) . '</span></div>' : '') : '<span class="ph-sub">Not set</span>' ?></td>
                                        <td><?= $h($r['engagement']) ?></td>
                                        <td><?= $h($r['depb']) ?></td>
                                        <td class="ph-sub"><?= $r['started_on'] ? $h($ago($r['started_on'])) . ($r['started_by'] ? '<br>by ' . $h($r['started_by']) : '') : '–' ?></td>
                                        <td class="text-end"><a class="btn btn-sm btn-primary" href="exit.php?associate-number=<?= urlencode($r['associatenumber']) ?>">Continue <i class="bi bi-arrow-right"></i></a></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table></div>
                    <?php endif; ?>

                <?php else: ?>
                    <?php if (!$students): ?><div class="rm-empty py-5"><i class="bi bi-check2-circle"></i>No registrations waiting. All caught up.</div><?php else: ?>
                        <div class="table-responsive"><table class="ph-t" id="tbl">
                            <thead><tr><th>Student</th><th>Applied</th><th>Branch</th><th>Class</th><th>Contact</th><th></th></tr></thead>
                            <tbody>
                                <?php foreach ($students as $r): ?>
                                    <tr data-q="<?= $h(strtolower($r['studentname'] . ' ' . $r['student_id'] . ' ' . $r['preferredbranch'] . ' ' . $r['contact'] . ' ' . $r['emailaddress'])) ?>">
                                        <td><div class="ph-who"><?= $avatar($r['studentname'], null) ?><div><b><?= $h($r['studentname']) ?></b><div class="ph-sub"><?= $h($r['student_id']) ?><?= $r['module'] ? ' · ' . $h($r['module']) : '' ?></div></div></div></td>
                                        <td style="white-space:nowrap"><?= $day($r['doa']) ?><div class="ph-sub"><?= $h($ago($r['doa'])) ?></div></td>
                                        <td><?= $h($r['preferredbranch']) ?></td>
                                        <td><?= $h($r['class']) ?><?= $r['category'] ? '<div class="ph-sub">' . $h($r['category']) . '</div>' : '' ?></td>
                                        <td><?= $r['contact'] ? '<a href="tel:' . $h(preg_replace('/[^0-9+]/', '', $r['contact'])) . '">' . $h($r['contact']) . '</a>' : '' ?><?= $r['emailaddress'] ? '<div class="ph-sub">' . $h($r['emailaddress']) . '</div>' : '' ?></td>
                                        <td class="text-end"><a class="btn btn-sm btn-primary" href="admission_admin.php?student_id=<?= urlencode($r['student_id']) ?>">Open <i class="bi bi-arrow-right"></i></a></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table></div>
                    <?php endif; ?>
                <?php endif; ?>
                <div class="rm-empty py-4" id="noHit" hidden>Nothing matches your search.</div>
            </div>
        </section>
    </main>

    <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/js/bootstrap.bundle.min.js"></script>
    <script src="../assets_new/js/main.js"></script>
    <script>
        (function () {
            const q = document.getElementById('q'), rows = [...document.querySelectorAll('#tbl tbody tr')], shown = document.getElementById('shown');
            const apply = () => {
                const t = q.value.trim().toLowerCase(); let n = 0;
                rows.forEach(r => { r.hidden = !!t && !r.dataset.q.includes(t); n += !r.hidden; });
                shown.textContent = rows.length ? (t ? `${n} of ${rows.length}` : `${rows.length} waiting`) : '';
                document.getElementById('noHit').hidden = !(rows.length && !n);
            };
            q.addEventListener('input', apply); apply();
        })();
    </script>
</body>

</html>
