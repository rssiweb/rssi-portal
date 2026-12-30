<?php
require_once __DIR__ . "/../../bootstrap.php";
include("../../util/login_util.php");
require_once __DIR__ . "/../../util/ui_util.php";

if (!isLoggedIn("aid")) {
    $_SESSION["login_redirect"] = $_SERVER["PHP_SELF"];
    $_SESSION["login_redirect_params"] = $_GET;
    header("Location: index.php");
    exit;
}
validation();
date_default_timezone_set('Asia/Kolkata');

/*
 * Job Admin Panel – the starting point for the job portal: what needs doing (jobs waiting for approval,
 * unverified recruiters), how the portal is doing (live jobs, applications) and links to every job admin page.
 * Read only; all changes happen on the linked pages (job-approval.php, recruiter-management.php, …).
 */
$h = fn($v) => htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');
$q = function (string $sql, array $p = []) use ($con): array {
    $r = $p ? @pg_query_params($con, $sql, $p) : @pg_query($con, $sql);
    if (!$r) error_log('[job-admin] ' . pg_last_error($con));
    return $r ? (pg_fetch_all($r) ?: []) : [];
};
$has = fn(string $t) => ($q("SELECT to_regclass($1) IS NOT NULL AS ok", ['public.' . $t])[0]['ok'] ?? 'f') === 't';
$hasJobs = $has('job_posts'); $hasApps = $has('job_applications'); $hasSeekers = $has('job_seeker_data');

$st = ['pending' => 0, 'live' => 0, 'closed' => 0, 'rejected' => 0, 'apps30' => 0, 'apps7' => 0, 'rec' => 0, 'rec_new' => 0, 'seekers' => 0, 'seekers30' => 0];
$pending = $closing = $recent = $newRec = [];
if ($hasJobs) {
    $st = array_merge($st, $q("SELECT COUNT(*) FILTER (WHERE status = 'pending') AS pending,
            COUNT(*) FILTER (WHERE status = 'approved' AND (apply_by IS NULL OR apply_by >= CURRENT_DATE)) AS live,
            COUNT(*) FILTER (WHERE status = 'approved' AND apply_by < CURRENT_DATE) AS closed,
            COUNT(*) FILTER (WHERE status = 'rejected') AS rejected FROM job_posts")[0] ?? []);
    $pending = $q("SELECT jp.id, jp.job_title, jp.location, jp.job_type, jp.vacancies, jp.apply_by, jp.created_at, r.company_name, r.full_name
        FROM job_posts jp JOIN recruiters r ON r.id = jp.recruiter_id WHERE jp.status = 'pending' ORDER BY jp.created_at LIMIT 6");
    $closing = $q("SELECT jp.id, jp.job_title, jp.location, jp.apply_by, r.company_name" . ($hasApps ? ", (SELECT COUNT(*) FROM job_applications ja WHERE ja.job_id = jp.id) AS apps" : ", NULL AS apps") . "
        FROM job_posts jp JOIN recruiters r ON r.id = jp.recruiter_id
        WHERE jp.status = 'approved' AND jp.apply_by BETWEEN CURRENT_DATE AND CURRENT_DATE + 7 ORDER BY jp.apply_by LIMIT 6");
}
if ($hasApps && $hasJobs) {
    $st = array_merge($st, $q("SELECT COUNT(*) FILTER (WHERE application_date >= now() - interval '30 days') AS apps30,
            COUNT(*) FILTER (WHERE application_date >= now() - interval '7 days') AS apps7 FROM job_applications")[0] ?? []);
    $recent = $q("SELECT ja.application_date, ja.status, jp.job_title, r.company_name" . ($hasSeekers ? ", s.name AS seeker, s.id AS seeker_id" : ", NULL AS seeker, NULL AS seeker_id") . "
        FROM job_applications ja JOIN job_posts jp ON jp.id = ja.job_id JOIN recruiters r ON r.id = jp.recruiter_id"
        . ($hasSeekers ? " LEFT JOIN job_seeker_data s ON s.id = ja.job_seeker_id" : "") . "
        ORDER BY ja.application_date DESC LIMIT 6");
}
$st = array_merge($st, $q("SELECT COUNT(*) AS rec, COUNT(*) FILTER (WHERE is_verified IS NOT TRUE) AS rec_new FROM recruiters")[0] ?? []);
$newRec = $q("SELECT id, full_name, company_name, email, created_at FROM recruiters WHERE is_verified IS NOT TRUE ORDER BY created_at DESC LIMIT 4");
if ($hasSeekers) $st = array_merge($st, $q("SELECT COUNT(*) AS seekers, COUNT(*) FILTER (WHERE created_at >= now() - interval '30 days') AS seekers30 FROM job_seeker_data")[0] ?? []);
$st = array_map('intval', $st);
$dt = fn($d) => $d ? date('j M Y', strtotime($d)) : '—';
$ago = function ($d): string {
    if (!$d) return '';
    $n = (int)floor((strtotime(date('Y-m-d')) - strtotime(date('Y-m-d', strtotime($d)))) / 86400);
    return $n <= 0 ? 'today' : ($n === 1 ? 'yesterday' : "$n days ago");
};
$left = function ($d): string {
    $n = (int)floor((strtotime($d) - strtotime(date('Y-m-d'))) / 86400);
    return $n <= 0 ? 'closes today' : ($n === 1 ? 'closes tomorrow' : "closes in $n days");
};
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
        .rm-stats.ja4 { grid-template-columns: repeat(4, minmax(0, 1fr)); }
        @media (max-width: 991px) { .rm-stats.ja4 { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
        a.rm-stat { text-decoration: none; color: inherit; } a.rm-stat:hover { border-color: #b9cbf3; }
        .ja-acts { display: grid; grid-template-columns: repeat(5, minmax(0, 1fr)); gap: 10px; margin-bottom: 16px; }
        @media (max-width: 991px) { .ja-acts { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
        .ja-act { display: flex; gap: 10px; align-items: center; background: #fff; border: 1px solid var(--rm-line); border-radius: 12px; padding: 12px 14px; text-decoration: none; color: #1f2937; position: relative; }
        .ja-act:hover { border-color: #b9cbf3; background: #f8faff; color: #1f2937; }
        .ja-act i { font-size: 1.25rem; color: var(--rm-brand); width: 34px; height: 34px; border-radius: 9px; background: var(--rm-brand-soft); display: inline-flex; align-items: center; justify-content: center; flex: none; }
        .ja-act b { display: block; font-size: .9rem; } .ja-act span { font-size: .76rem; color: var(--rm-sub); }
        .ja-act .badge-n { margin-left: auto; align-self: flex-start; background: #f0a92e; color: #3b2500; border-radius: 10px; padding: 0 7px; font-size: .72rem; font-weight: 700; }
        .ja-grid { display: grid; grid-template-columns: minmax(0, 1.2fr) minmax(0, 1fr); gap: 16px; }
        @media (max-width: 991px) { .ja-grid { grid-template-columns: 1fr; } }
        .ja-head { display: flex; align-items: center; gap: 10px; padding: 12px 16px 6px; }
        .ja-head h2 { font-size: 1rem; font-weight: 700; margin: 0; color: #1f2937; }
        .ja-head a { margin-left: auto; font-size: .82rem; }
        .ja-list { list-style: none; margin: 0; padding: 0 0 6px; }
        .ja-list li { display: flex; gap: 10px; align-items: center; padding: 9px 16px; border-top: 1px solid #f0f2f6; }
        .ja-list li:first-child { border-top: 0; }
        .ja-list .nm { flex: 1 1 auto; min-width: 0; }
        .ja-list .nm b { display: block; font-size: .9rem; font-weight: 600; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .ja-list .nm small { color: var(--rm-sub); font-size: .76rem; }
        .ja-list .side { text-align: right; font-size: .78rem; color: var(--rm-sub); white-space: nowrap; }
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
            <div class="rm-stats ja4">
                <a class="rm-stat<?= $st['pending'] ? ' hl' : '' ?>" href="job-approval.php"><i class="bi bi-hourglass-split"></i><div class="k">Waiting for approval</div><div class="v"><?= $st['pending'] ?></div><div class="n"><?= $st['pending'] ? 'Review them now' : 'Nothing to review' ?></div></a>
                <a class="rm-stat" href="job-approval.php?status=approved"><i class="bi bi-briefcase"></i><div class="k">Live jobs</div><div class="v"><?= $st['live'] ?></div><div class="n"><?= $st['closed'] ?> closed · <?= $st['rejected'] ?> rejected</div></a>
                <div class="rm-stat"><i class="bi bi-send-check"></i><div class="k">Applications</div><div class="v"><?= $st['apps30'] ?></div><div class="n">last 30 days · <?= $st['apps7'] ?> this week</div></div>
                <a class="rm-stat" href="recruiter-management.php"><i class="bi bi-buildings"></i><div class="k">Recruiters</div><div class="v"><?= $st['rec'] ?></div><div class="n"><?= $st['rec_new'] ? $st['rec_new'] . ' not verified yet' : 'all verified' ?></div></a>
            </div>

            <div class="ja-acts">
                <a class="ja-act" href="job-approval.php"><i class="bi bi-check2-square"></i><div><b>Job management</b><span>Approve, reject, review</span></div><?php if ($st['pending']): ?><span class="badge-n"><?= $st['pending'] ?></span><?php endif; ?></a>
                <a class="ja-act" href="job-add.php"><i class="bi bi-plus-square"></i><div><b>Add job</b><span>Post for a recruiter</span></div></a>
                <a class="ja-act" href="recruiter-management.php"><i class="bi bi-people"></i><div><b>Recruiters</b><span>Companies and contacts</span></div><?php if ($st['rec_new']): ?><span class="badge-n"><?= $st['rec_new'] ?></span><?php endif; ?></a>
                <a class="ja-act" href="recruiter-add.php"><i class="bi bi-person-plus"></i><div><b>Add recruiter</b><span>Register a company</span></div></a>
                <a class="ja-act" href="job_seekers.php"><i class="bi bi-person-vcard"></i><div><b>Job seekers</b><span><?= $st['seekers'] ?> records<?= $st['seekers30'] ? ' · ' . $st['seekers30'] . ' new' : '' ?></span></div></a>
            </div>

            <div class="ja-grid">
                <div>
                    <div class="ui-card mb-3">
                        <div class="ja-head"><h2>Waiting for approval</h2><?php if ($st['pending']): ?><a href="job-approval.php">Review all <?= $st['pending'] ?> <i class="bi bi-arrow-right"></i></a><?php endif; ?></div>
                        <?php if (!$pending): ?><div class="rm-empty py-4">No jobs waiting for approval.</div>
                        <?php else: ?><ul class="ja-list"><?php foreach ($pending as $j): ?>
                            <li><div class="nm"><b><?= $h($j['job_title']) ?></b><small><?= $h($j['company_name']) ?> · <?= $h($j['location']) ?><?= $j['job_type'] ? ' · ' . $h($j['job_type']) : '' ?><?= $j['vacancies'] ? ' · ' . (int)$j['vacancies'] . ' vacanc' . ((int)$j['vacancies'] === 1 ? 'y' : 'ies') : '' ?></small></div>
                                <div class="side">posted <?= $h($ago($j['created_at'])) ?><br>apply by <?= $h($dt($j['apply_by'])) ?></div></li>
                        <?php endforeach; ?></ul><?php endif; ?>
                    </div>
                    <div class="ui-card mb-3">
                        <div class="ja-head"><h2>Recent applications</h2><a href="job_seekers.php">Job seekers <i class="bi bi-arrow-right"></i></a></div>
                        <?php if (!$recent): ?><div class="rm-empty py-4">No applications yet.</div>
                        <?php else: ?><ul class="ja-list"><?php foreach ($recent as $a): ?>
                            <li><div class="nm"><b><?= $h($a['seeker'] ?: 'Applicant') ?></b><small>for <?= $h($a['job_title']) ?> · <?= $h($a['company_name']) ?></small></div>
                                <div class="side"><span class="rm-pill <?= strtolower((string)$a['status']) === 'applied' ? 'info' : 'muted' ?>"><?= $h($a['status'] ?: 'Applied') ?></span><br><?= $h($ago($a['application_date'])) ?></div></li>
                        <?php endforeach; ?></ul><?php endif; ?>
                    </div>
                </div>
                <div>
                    <div class="ui-card mb-3">
                        <div class="ja-head"><h2>Closing this week</h2></div>
                        <?php if (!$closing): ?><div class="rm-empty py-4">No live job closes in the next 7 days.</div>
                        <?php else: ?><ul class="ja-list"><?php foreach ($closing as $j): ?>
                            <li><div class="nm"><b><?= $h($j['job_title']) ?></b><small><?= $h($j['company_name']) ?> · <?= $h($j['location']) ?></small></div>
                                <div class="side"><?= $h($left($j['apply_by'])) ?><?php if ($j['apps'] !== null): ?><br><?= (int)$j['apps'] ?> application<?= (int)$j['apps'] === 1 ? '' : 's' ?><?php endif; ?></div></li>
                        <?php endforeach; ?></ul><?php endif; ?>
                    </div>
                    <div class="ui-card mb-3">
                        <div class="ja-head"><h2>Recruiters not verified</h2><?php if ($st['rec_new']): ?><a href="recruiter-management.php?verified=unverified">See all <i class="bi bi-arrow-right"></i></a><?php endif; ?></div>
                        <?php if (!$newRec): ?><div class="rm-empty py-4">Every recruiter is verified.</div>
                        <?php else: ?><ul class="ja-list"><?php foreach ($newRec as $r): ?>
                            <li><div class="nm"><b><?= $h($r['company_name'] ?: $r['full_name']) ?></b><small><?= $h($r['full_name']) ?> · <?= $h($r['email']) ?></small></div>
                                <div class="side">joined <?= $h($ago($r['created_at'])) ?><br><a href="recruiter-details.php?id=<?= (int)$r['id'] ?>">Open</a></div></li>
                        <?php endforeach; ?></ul><?php endif; ?>
                    </div>
                </div>
            </div>
        </section>
    </main>

    <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script src="../assets_new/js/main.js"></script>
</body>

</html>
