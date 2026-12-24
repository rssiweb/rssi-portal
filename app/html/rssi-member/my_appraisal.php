<?php
require_once __DIR__ . "/../../bootstrap.php";

include("../../util/login_util.php");
require_once __DIR__ . "/ipf_util.php";
require_once __DIR__ . "/goalsheet_thread.php";
require_once __DIR__ . '/goalsheet_copy_util.php';   // PDF copy requests (goalsheet_copy_request.php -> goalsheet_copy_approval.php)

if (!isLoggedIn("aid")) {
    $_SESSION["login_redirect"] = $_SERVER["PHP_SELF"];
    $_SESSION["login_redirect_params"] = $_GET;
    header("Location: index.php");
    exit;
}

validation();

/*
 * My Appraisal: the place to find goal sheets and act on them, as appraisee, manager (or immediate manager) and reviewer.
 * Loads only what is on screen: small counts for the tabs, then the goal sheets of the open tab and year (paged).
 * Who acts when follows goalsheet_thread.php: immediate manager first (if any), then manager, then reviewer.
 * Old links still work: ?form-type=appraisee&get_id=&get_year=, ?form-type=manager&get_yearm=, ?form-type=reviewer&get_yearr=
 */
$h = fn($v) => htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');
$me = (string)($associatenumber ?? '');
const MA_PAGE = 25;
$q = function (string $sql, array $p) use ($con) {
    $r = @pg_query_params($con, $sql, $p);
    if (!$r) { error_log('[my_appraisal] ' . pg_last_error($con)); return []; }
    return pg_fetch_all($r) ?: [];
};

// ---- which goal sheets belong to a tab, and which of them wait for this person (SQL, $1 = me)
$Y = "COALESCE(%s, '') = 'yes'";
$self = sprintf($Y, 'ar.appraisee_response_complete');
$m1ok = "(COALESCE(ar.manager1_associatenumber, '') = '' OR " . sprintf($Y, 'ar.manager1_evaluation_complete') . ")";
$mok = sprintf($Y, 'ar.manager_evaluation_complete');
$rok = sprintf($Y, 'ar.reviewer_response_complete');
$open = "ar.ipf_process_closed_on IS NULL";
$ROLE = [
    'me'     => "ar.appraisee_associatenumber = $1",
    'team'   => "(ar.manager_associatenumber = $1 OR ar.manager1_associatenumber = $1)",
    'review' => "ar.reviewer_associatenumber = $1",
];
$WAIT = [
    'me'     => "($open AND (NOT $self OR ($rok AND COALESCE(ar.ipf_response, '') = '')))",
    'team'   => "($open AND $self AND NOT $mok AND ((ar.manager1_associatenumber = $1 AND NOT " . sprintf($Y, 'ar.manager1_evaluation_complete') . ") OR (ar.manager_associatenumber = $1 AND $m1ok)))",
    'review' => "($open AND $mok AND NOT $rok)",
];
$DONE = "($rok OR ar.ipf_process_closed_on IS NOT NULL)";
// My team / To review leave out goal sheets closed as incomplete (process closed before the reviewer approved): nothing left to do or see
$closedIncomplete = "(ar.ipf_process_closed_on IS NOT NULL AND NOT $rok)";
$ROLE['team'] = "({$ROLE['team']} AND NOT $closedIncomplete)";
$ROLE['review'] = "({$ROLE['review']} AND NOT $closedIncomplete)";

// ---- tab counts in one small query (all years: waiting work from an older cycle still counts)
$c = $q("SELECT
        COUNT(*) FILTER (WHERE {$ROLE['me']}) AS me_all, COUNT(*) FILTER (WHERE {$ROLE['me']} AND {$WAIT['me']}) AS me_wait,
        COUNT(*) FILTER (WHERE {$ROLE['team']}) AS team_all, COUNT(*) FILTER (WHERE {$ROLE['team']} AND {$WAIT['team']}) AS team_wait,
        COUNT(*) FILTER (WHERE {$ROLE['review']}) AS review_all, COUNT(*) FILTER (WHERE {$ROLE['review']} AND {$WAIT['review']}) AS review_wait
    FROM appraisee_response ar WHERE ar.appraisee_associatenumber = $1 OR ar.manager_associatenumber = $1 OR ar.manager1_associatenumber = $1 OR ar.reviewer_associatenumber = $1", [$me])[0] ?? [];
$count = []; foreach (['me', 'team', 'review'] as $t) $count[$t] = ['all' => (int)($c[$t . '_all'] ?? 0), 'wait' => (int)($c[$t . '_wait'] ?? 0)];

// ---- tab: asked for, or old link, or the first one with work waiting
$ft = (string)($_GET['form-type'] ?? '');
$tab = $_GET['tab'] ?? ($ft === 'manager' ? 'team' : ($ft === 'reviewer' ? 'review' : ($ft === 'appraisee' ? 'me' : '')));
if (!isset($ROLE[$tab])) {   // first tab with work waiting, else the first one that has goal sheets
    $tab = '';
    foreach (['me', 'team', 'review'] as $t) if (!$tab && $count[$t]['wait']) $tab = $t;
    foreach (['me', 'team', 'review'] as $t) if (!$tab && $count[$t]['all']) $tab = $t;
    if (!$tab) $tab = 'me';
}
$typeF = in_array($_GET['get_id'] ?? '', ['Quarterly', 'Annual', 'Project End'], true) ? $_GET['get_id'] : '';
$show = in_array($_GET['show'] ?? '', ['wait', 'open', 'done'], true) ? $_GET['show'] : 'all';
$find = trim((string)($_GET['find'] ?? ''));
$pg = max(1, (int)($_GET['page'] ?? 1));

// ---- years that exist for this tab; default to the current cycle (April to March)
$years = array_column($q("SELECT DISTINCT ar.appraisalyear AS y FROM appraisee_response ar WHERE {$ROLE[$tab]} AND COALESCE(ar.appraisalyear, '') <> '' ORDER BY 1 DESC", [$me]), 'y');
$cy = (int)date('n') <= 3 ? (int)date('Y') - 1 : (int)date('Y');
$cycle = $cy . '-' . ($cy + 1);
$year = (string)($_GET['year'] ?? $_GET['get_year'] ?? $_GET['get_yearm'] ?? $_GET['get_yearr'] ?? '');
if ($year === '' && !isset($_GET['year'])) $year = in_array($cycle, $years, true) ? $cycle : ($years[0] ?? '');
if ($year === 'all') $year = '';

// ---- the goal sheets on screen
$w = [$ROLE[$tab]]; $p = [$me];
if ($year !== '') { $p[] = $year; $w[] = 'ar.appraisalyear = $' . count($p); }
if ($typeF !== '') { $p[] = $typeF; $w[] = 'ar.appraisaltype = $' . count($p); }
if ($find !== '') { $p[] = '%' . $find . '%'; $n = count($p); $w[] = "(ap.fullname ILIKE \$$n OR ar.appraisee_associatenumber ILIKE \$$n OR ar.goalsheetid ILIKE \$$n)"; }
$base = implode(' AND ', $w);
$sc = $q("SELECT COUNT(*) AS n, COUNT(*) FILTER (WHERE {$WAIT[$tab]}) AS wait, COUNT(*) FILTER (WHERE $DONE) AS done
          FROM appraisee_response ar LEFT JOIN rssimyaccount_members ap ON ap.associatenumber = ar.appraisee_associatenumber WHERE $base", $p)[0] ?? [];
$sc = ['all' => (int)($sc['n'] ?? 0), 'wait' => (int)($sc['wait'] ?? 0), 'done' => (int)($sc['done'] ?? 0)];
$sc['open'] = $sc['all'] - $sc['done'];
if ($show === 'wait') $base .= " AND {$WAIT[$tab]}";
elseif ($show === 'done') $base .= " AND $DONE";
elseif ($show === 'open') $base .= " AND NOT $DONE";
$total = $show === 'all' ? $sc['all'] : $sc[$show];
$pages = max(1, (int)ceil($total / MA_PAGE)); $pg = min($pg, $pages);
$rows = $q("SELECT ar.goalsheetid, ar.appraisaltype, ar.appraisalyear, ar.effective_start_date, ar.effective_end_date,
        ar.appraisee_associatenumber, ar.manager1_associatenumber, ar.manager_associatenumber, ar.reviewer_associatenumber,
        ar.appraisee_response_complete, ar.manager1_evaluation_complete, ar.manager_evaluation_complete, ar.reviewer_response_complete,
        ar.ipf, ar.ipf_response, ar.ipf_response_on, ar.ipf_process_closed_on,
        ap.fullname AS aname, m1.fullname AS m1name, mg.fullname AS mname, rv.fullname AS rname,
        ({$WAIT[$tab]}) AS waiting
    FROM appraisee_response ar
    LEFT JOIN rssimyaccount_members ap ON ap.associatenumber = ar.appraisee_associatenumber
    LEFT JOIN rssimyaccount_members m1 ON m1.associatenumber = ar.manager1_associatenumber
    LEFT JOIN rssimyaccount_members mg ON mg.associatenumber = ar.manager_associatenumber
    LEFT JOIN rssimyaccount_members rv ON rv.associatenumber = ar.reviewer_associatenumber
    WHERE $base
    ORDER BY ({$WAIT[$tab]}) DESC, ar.goalsheet_created_on DESC NULLS LAST
    LIMIT " . MA_PAGE . " OFFSET " . (($pg - 1) * MA_PAGE), $p);
// PDF copies: only for the appraisee's own released goal sheets on screen
$copyState = $tab === 'me' ? gc_latest($con, array_column(array_filter($rows, fn($a) => ($a['reviewer_response_complete'] ?? '') === 'yes'), 'goalsheetid')) : [];

/** What this person has to do on a goal sheet in this tab: [label, button] or null (the SQL already decided "waiting"). */
function ma_action(array $a, string $tab, string $me, $con): ?array
{
    if ($a['waiting'] !== 't' && $a['waiting'] !== true) return null;
    if ($tab === 'me') {
        if (($a['appraisee_response_complete'] ?? '') !== 'yes') return ['Complete and submit your self-assessment', 'Open'];
        return ipf_feedback_pending($con, $a, $me) ? ['Share feedback on your appraisal discussion to see your IPF', 'Share feedback'] : ['Your IPF is out. Accept or reject it', 'Respond'];
    }
    if ($tab === 'team') return (($a['manager1_associatenumber'] ?? '') === $me && ($a['manager1_evaluation_complete'] ?? '') !== 'yes') ? ['Evaluate as immediate manager', 'Evaluate'] : ['Evaluate as manager', 'Evaluate'];
    return ['Review and release the IPF', 'Review'];
}

$pageFor = ['me' => 'appraisee_response.php', 'team' => 'manager_response.php', 'review' => 'reviewer_response.php'];
$fmt = fn($d) => $d ? date('j M Y', strtotime($d)) : '';
$url = function (array $set = []) use ($tab, $year, $show, $find, $typeF) {
    $v = array_merge(['tab' => $tab, 'year' => $year === '' ? 'all' : $year, 'show' => $show === 'all' ? '' : $show, 'find' => $find, 'get_id' => $typeF], $set);
    return 'my_appraisal.php?' . http_build_query(array_filter($v, fn($x) => $x !== '' && $x !== null));
};

/** Steps for the progress line: [label, done|now|todo] */
function ma_steps(array $a): array
{
    $closed = !empty($a['ipf_process_closed_on']);
    $done = ['Self-assessment' => ($a['appraisee_response_complete'] ?? '') === 'yes'];
    if (!empty($a['manager1_associatenumber'])) $done['Immediate manager'] = ($a['manager1_evaluation_complete'] ?? '') === 'yes' || ($a['manager_evaluation_complete'] ?? '') === 'yes';
    $done['Manager'] = ($a['manager_evaluation_complete'] ?? '') === 'yes';
    $done['Reviewer'] = ($a['reviewer_response_complete'] ?? '') === 'yes';
    $done['IPF'] = !empty($a['ipf_response']) || ($closed && $done['Reviewer']);
    $out = []; $cur = false;
    foreach ($done as $k => $d) { $out[] = [$k, $d ? 'done' : (!$cur && !$closed ? 'now' : 'todo')]; if (!$d) $cur = true; }
    return $out;
}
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
        glowCookies.start('en', {
            analytics: 'G-S25QWTFJ2S',
            policyLink: 'https://www.rssi.in/disclaimer'
        });
    </script>
    <style>
        .ma { --line: #eceff4; --sub: #6b7280; --soft: #f6f8fb; --ink: #1f2937; --blue: #1a73e8; }
        .ma-card { background: #fff; border-radius: 16px; box-shadow: 0 1px 2px rgba(15, 23, 42, .04), 0 6px 18px rgba(15, 23, 42, .05); padding: 16px 18px; margin-bottom: 16px; }
        .ma-sub { color: var(--sub); font-size: 13px; }
        .ma-top { display: flex; flex-wrap: wrap; gap: 10px 14px; align-items: center; margin-bottom: 14px; }
        .ma-tabs { display: inline-flex; background: #eef1f5; border-radius: 12px; padding: 4px; flex-wrap: wrap; }
        .ma-tabs a { border-radius: 9px; padding: 7px 14px; font-size: 14px; font-weight: 600; color: #4b5563; text-decoration: none; display: inline-flex; gap: 7px; align-items: center; }
        .ma-tabs a.on { background: #fff; color: var(--ink); box-shadow: 0 1px 2px rgba(0, 0, 0, .08); }
        .ma-tabs .n { font-size: 11.5px; background: #fde7c4; color: #8a5a00; border-radius: 10px; padding: 0 7px; }
        .ma-admin { margin-left: auto; display: flex; gap: 8px; }
        .ma-admin a { border: 1px solid #dde3ea; border-radius: 10px; padding: 6px 12px; font-size: 13px; font-weight: 600; color: #374151; text-decoration: none; background: #fff; }
        .ma-admin a:hover { border-color: #b9c3d0; }
        .ma-filters { display: flex; flex-wrap: wrap; gap: 8px 10px; align-items: center; padding-bottom: 12px; border-bottom: 1px solid var(--line); }
        .ma-filters select { border: 1px solid #dde3ea; border-radius: 10px; padding: 6px 10px; font-size: 13.5px; background: #fff; }
        .ma-chip { border: 1px solid #dde3ea; background: #fff; border-radius: 20px; padding: 4px 12px; font-size: 13px; color: #374151; text-decoration: none; display: inline-flex; gap: 6px; align-items: center; }
        .ma-chip:hover { border-color: #b9c3d0; color: #111; }
        .ma-chip.on { background: #1f2937; border-color: #1f2937; color: #fff; }
        .ma-chip .n { font-size: 11.5px; background: var(--soft); color: var(--sub); border-radius: 10px; padding: 0 6px; }
        .ma-chip.on .n { background: rgba(255, 255, 255, .18); color: #fff; }
        .ma-chip.wait .n { background: #fde7c4; color: #8a5a00; }
        .ma-find { position: relative; margin-left: auto; min-width: 230px; }
        .ma-find i { position: absolute; left: 11px; top: 50%; transform: translateY(-50%); color: #9aa3af; }
        .ma-find input { width: 100%; border: 1px solid #dde3ea; border-radius: 10px; padding: 6px 10px 6px 32px; font-size: 14px; background: var(--soft); }
        /* list */
        .ma-list { list-style: none; margin: 0; padding: 0; }
        .ma-row { display: grid; grid-template-columns: minmax(200px, 1.4fr) minmax(260px, 1.6fr) 70px 130px; gap: 14px; align-items: center; padding: 9px 6px; border-bottom: 1px solid var(--line); }
        .ma-head { display: grid; grid-template-columns: minmax(200px, 1.4fr) minmax(260px, 1.6fr) 70px 130px; gap: 14px; padding: 10px 6px 6px; font-size: 11.5px; text-transform: uppercase; letter-spacing: .04em; color: var(--sub); font-weight: 600; border-bottom: 1px solid var(--line); }
        .ma-head span:nth-child(2), .ma-head span:nth-child(3) { text-align: center; }
        .ma-row:last-child { border-bottom: 0; }
        .ma-row.wait { background: linear-gradient(90deg, #fffaf0, #fff 60%); }
        .ma-who { display: flex; gap: 10px; align-items: center; min-width: 0; }
        .ma-who > div { min-width: 0; }
        .ma-who b { display: block; font-weight: 600; color: var(--ink); font-size: 14.5px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
        .ma-who span { font-size: 12.5px; color: var(--sub); }
        .ma-what { font-size: 12.5px; color: #8a5a00; font-weight: 600; margin-top: 2px; }
        .ma-steps { display: flex; align-items: flex-start; }
        .ma-steps .s { flex: 1; text-align: center; position: relative; font-size: 10.5px; color: var(--sub); line-height: 1.2; }
        .ma-steps .s i { display: grid; place-items: center; width: 18px; height: 18px; margin: 0 auto 3px; border-radius: 50%; background: #e8eaed; color: #9aa3af; font-size: 10px; font-style: normal; position: relative; z-index: 1; }
        .ma-steps .s::before { content: ''; position: absolute; top: 9px; left: -50%; width: 100%; height: 2px; background: #e8eaed; }
        .ma-steps .s:first-child::before { display: none; }
        .ma-steps .s.done i { background: #34a853; color: #fff; }
        .ma-steps .s.done::before, .ma-steps .s.now::before { background: #34a853; }
        .ma-steps .s.now i { background: #fff; box-shadow: 0 0 0 2px var(--blue) inset; color: var(--blue); }
        .ma-steps .s.now { color: var(--blue); font-weight: 600; }
        .ma-ipf { font-size: 12.5px; color: var(--sub); text-align: center; }
        .ma-ipf b { display: block; font-size: 16px; color: var(--ink); line-height: 1.2; }
        .ma-act { text-align: right; }
        .ma-go { border: 0; border-radius: 10px; padding: 7px 14px; font-size: 13.5px; font-weight: 600; background: #e8f0fe; color: #1967d2; text-decoration: none; white-space: nowrap; display: inline-block; }
        .ma-go:hover { background: #d7e5fd; color: #174ea6; }
        .ma-go.do { background: var(--blue); color: #fff; }
        .ma-go.do:hover { background: #1765cc; color: #fff; }
        .ma-copy { grid-column: 1 / -1; font-size: 12.5px; color: var(--sub); margin-top: -6px; }
        .ma-people { font-size: 12px; color: var(--sub); margin-top: 2px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
        .ma-pages { display: flex; justify-content: space-between; align-items: center; gap: 10px; flex-wrap: wrap; padding-top: 12px; font-size: 13px; color: var(--sub); }
        .ma-pages .b { display: flex; gap: 4px; }
        .ma-pages a, .ma-pages span.cur { border: 1px solid #dde3ea; border-radius: 9px; min-width: 34px; height: 32px; display: grid; place-items: center; padding: 0 8px; color: #374151; text-decoration: none; font-weight: 600; }
        .ma-pages span.cur { background: #1f2937; color: #fff; border-color: #1f2937; }
        .ma-empty { text-align: center; color: var(--sub); padding: 34px 10px; }
        .ma-empty i { font-size: 32px; color: #c3cfe2; display: block; margin-bottom: 6px; }
        @media (max-width: 991px) {
            .ma-head { display: none; }
            .ma-row { grid-template-columns: minmax(0, 1fr) auto; }
            .ma-ipf::before { content: 'IPF'; display: block; }
            .ma-row .ma-steps { grid-column: 1 / -1; grid-row: 2; }
            .ma-row .ma-ipf { grid-column: 2; grid-row: 1; text-align: right; }
            .ma-row .ma-act { grid-column: 1 / -1; text-align: left; }
            .ma-find { margin-left: 0; flex: 1 1 100%; }
            .ma-admin { margin-left: 0; }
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

        <section class="section ma">
            <div class="ma-top">
                <div class="ma-tabs" role="tablist">
                    <?php foreach (['me' => ['bi-person', 'My appraisals'], 'team' => ['bi-people', 'My team'], 'review' => ['bi-patch-check', 'To review']] as $t => [$ic, $lab]):
                        if ($t !== 'me' && !$count[$t]['all'] && $tab !== $t) continue; ?>
                        <a href="<?php echo $h($url(['tab' => $t, 'year' => null, 'show' => '', 'find' => '', 'page' => null, 'get_id' => ''])); ?>" class="<?php echo $tab === $t ? 'on' : ''; ?>" role="tab" aria-selected="<?php echo $tab === $t ? 'true' : 'false'; ?>">
                            <i class="bi <?php echo $ic; ?>"></i> <?php echo $lab; ?><?php if ($count[$t]['wait']): ?> <span class="n" title="Waiting for you"><?php echo $count[$t]['wait']; ?></span><?php endif; ?></a>
                    <?php endforeach; ?>
                </div>
                <?php if (($role ?? '') === 'Admin'): ?>
                    <div class="ma-admin"><a href="create_goalsheet.php"><i class="bi bi-plus-lg me-1"></i>Create goal sheet</a><a href="ipf-management.php"><i class="bi bi-diagram-3 me-1"></i>Appraisal workflow</a></div>
                <?php endif; ?>
            </div>

            <div class="ma-card">
                <form class="ma-filters" method="get" action="my_appraisal.php">
                    <input type="hidden" name="tab" value="<?php echo $h($tab); ?>">
                    <?php if ($show !== 'all'): ?><input type="hidden" name="show" value="<?php echo $h($show); ?>"><?php endif; ?>
                    <select name="year" aria-label="Appraisal year" onchange="this.form.submit()">
                        <option value="all" <?php echo $year === '' ? 'selected' : ''; ?>>All years</option>
                        <?php foreach ($years as $y): ?><option <?php echo $year === $y ? 'selected' : ''; ?>><?php echo $h($y); ?></option><?php endforeach; ?>
                        <?php if ($year !== '' && !in_array($year, $years, true)): ?><option selected><?php echo $h($year); ?></option><?php endif; ?>
                    </select>
                    <?php if ($tab === 'me'): ?>
                        <select name="get_id" aria-label="Appraisal type" onchange="this.form.submit()">
                            <option value="">All types</option>
                            <?php foreach (['Quarterly', 'Annual', 'Project End'] as $ty): ?><option <?php echo $typeF === $ty ? 'selected' : ''; ?>><?php echo $ty; ?></option><?php endforeach; ?>
                        </select>
                    <?php endif; ?>
                    <?php foreach (['all' => 'All', 'wait' => 'Waiting for you', 'open' => 'In progress', 'done' => 'IPF released'] as $k => $lab): ?>
                        <a class="ma-chip <?php echo $show === $k ? 'on' : ''; ?> <?php echo $k === 'wait' && $sc['wait'] ? 'wait' : ''; ?>" href="<?php echo $h($url(['show' => $k === 'all' ? '' : $k, 'page' => null])); ?>"><?php echo $lab; ?> <span class="n"><?php echo $sc[$k]; ?></span></a>
                    <?php endforeach; ?>
                    <?php if ($tab !== 'me'): ?>
                        <div class="ma-find"><i class="bi bi-search"></i><input type="search" name="find" value="<?php echo $h($find); ?>" placeholder="Name, associate number or goal sheet" aria-label="Find"></div>
                    <?php endif; ?>
                </form>

                <?php if (!$rows): ?>
                    <div class="ma-empty"><i class="bi bi-journal-check"></i>
                        <?php if ($find !== ''): ?>No goal sheet matches “<?php echo $h($find); ?>”.
                        <?php elseif ($show === 'wait'): ?>Nothing is waiting for you<?php echo $year ? ' in ' . $h($year) : ''; ?>.
                        <?php elseif (!$count[$tab]['all']): ?><?php echo $tab === 'me' ? 'You have no goal sheets yet. Your manager or HR creates one when your appraisal cycle starts.' : 'No goal sheets here yet.'; ?>
                        <?php else: ?>No goal sheets for these filters.<?php endif; ?>
                        <?php if ($year !== '' && $count[$tab]['all'] && $count[$tab]['wait'] > $sc['wait']): ?><div class="mt-2"><a href="<?php echo $h($url(['year' => 'all', 'show' => 'wait', 'page' => null])); ?>"><?php echo $count[$tab]['wait'] - $sc['wait']; ?> waiting in other years</a></div><?php endif; ?>
                    </div>
                <?php else: ?>
                    <?php if ($year !== '' && $count[$tab]['wait'] > $sc['wait']): ?>
                        <div class="ma-sub pt-2"><i class="bi bi-info-circle me-1"></i><?php echo $count[$tab]['wait'] - $sc['wait']; ?> more waiting for you in other years. <a href="<?php echo $h($url(['year' => 'all', 'show' => 'wait', 'page' => null])); ?>">Show them</a></div>
                    <?php endif; ?>
                    <div class="ma-head" aria-hidden="true"><span><?php echo $tab === 'me' ? 'Goal sheet' : 'Appraisee'; ?></span><span>Progress</span><span>IPF</span><span></span></div>
                    <ul class="ma-list">
                        <?php foreach ($rows as $a):
                            $act = ma_action($a, $tab, $me, $con);
                            $released = ($a['reviewer_response_complete'] ?? '') === 'yes';
                            $locked = $tab === 'me' && $released && empty($a['ipf_response']) && $act && $act[1] === 'Share feedback';
                            $link = $pageFor[$tab] . '?goalsheetid=' . urlencode($a['goalsheetid']) . ($locked ? '#discussionFeedback' : '');
                            [$stage] = gt_stage($a); ?>
                            <li class="ma-row <?php echo $act ? 'wait' : ''; ?>">
                                <div class="ma-who">
                                    <?php if ($tab === 'me'): ?>
                                        <div><b><?php echo $h($a['appraisaltype'] . ' ' . $a['appraisalyear']); ?></b>
                                            <span><?php echo $h($fmt($a['effective_start_date']) . ' – ' . $fmt($a['effective_end_date'])); ?> · #<?php echo $h($a['goalsheetid']); ?></span>
                                            <div class="ma-people">Manager <?php echo $h($a['mname'] ?: $a['manager_associatenumber']); ?> · Reviewer <?php echo $h($a['rname'] ?: $a['reviewer_associatenumber']); ?></div></div>
                                    <?php else: ?>
                                        <?php echo gt_avatar_html($a['appraisee_associatenumber'], $a['aname'] ?: $a['appraisee_associatenumber'], 36); ?>
                                        <div><b><?php echo $h($a['aname'] ?: $a['appraisee_associatenumber']); ?></b>
                                            <span><?php echo $h($a['appraisee_associatenumber'] . ' · ' . $a['appraisaltype'] . ' ' . $a['appraisalyear'] . ' · #' . $a['goalsheetid']); ?></span>
                                            <?php if ($tab === 'review'): ?><div class="ma-people">Manager <?php echo $h($a['mname'] ?: $a['manager_associatenumber']); ?></div><?php endif; ?></div>
                                    <?php endif; ?>
                                </div>
                                <div>
                                    <div class="ma-steps" title="<?php echo $h($stage); ?>"><?php foreach (ma_steps($a) as $i => [$lab, $st]): ?><div class="s <?php echo $st; ?>"><i><?php echo $st === 'done' ? '<span class="bi bi-check-lg"></span>' : $i + 1; ?></i><?php echo $h($lab); ?></div><?php endforeach; ?></div>
                                    <?php if ($act): ?><div class="ma-what text-center"><?php echo $h($act[0]); ?></div><?php endif; ?>
                                </div>
                                <div class="ma-ipf"><b><?php echo !$released ? '—' : ($locked ? '<i class="bi bi-lock" title="Share feedback to see it"></i>' : $h($a['ipf'] ?: '—')); ?></b><?php if (!empty($a['ipf_response'])): ?><?php echo $h($a['ipf_response']); ?><?php endif; ?></div>
                                <div class="ma-act"><a class="ma-go <?php echo $act ? 'do' : ''; ?>" href="<?php echo $h($link); ?>"><?php echo $h($act ? $act[1] : 'Open'); ?></a></div>
                                <?php if ($tab === 'me' && $released && !$locked):
                                    // PDF copy: after the IPF is released; Admin / HR approves; the copy is emailed
                                    $cp = $copyState[$a['goalsheetid']] ?? null; ?>
                                    <div class="ma-copy">
                                        <?php if ($cp && $cp['status'] === 'Pending'): ?><i class="bi bi-hourglass-split"></i> PDF copy requested on <?php echo date('j M Y', strtotime($cp['requested_on'])); ?>, waiting for approval
                                        <?php else: ?>
                                            <?php if ($cp && $cp['status'] === 'Approved'): ?><span class="text-success"><i class="bi bi-envelope-check"></i> Copy emailed on <?php echo date('j M Y', strtotime($cp['decided_on'])); ?>.</span>
                                            <?php elseif ($cp && $cp['status'] === 'Rejected'): ?><span class="text-danger" title="<?php echo $h($cp['remarks']); ?>"><i class="bi bi-x-circle"></i> Last request not approved.</span><?php endif; ?>
                                            <?php if (($filterstatus ?? '') === 'Active'): ?><a href="#" role="button" class="gc-request" data-id="<?php echo $h($a['goalsheetid']); ?>"><i class="bi bi-file-earmark-pdf"></i> <?php echo $cp ? 'Request another copy' : 'Request a PDF copy'; ?></a><?php endif; ?>
                                        <?php endif; ?>
                                    </div>
                                <?php endif; ?>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                    <div class="ma-pages">
                        <span><?php echo (($pg - 1) * MA_PAGE + 1) . '–' . min($pg * MA_PAGE, $total) . ' of ' . $total; ?></span>
                        <?php if ($pages > 1): ?><div class="b">
                            <?php if ($pg > 1): ?><a href="<?php echo $h($url(['page' => $pg - 1])); ?>" aria-label="Previous"><i class="bi bi-chevron-left"></i></a><?php endif; ?>
                            <?php for ($i = max(1, $pg - 2); $i <= min($pages, $pg + 2); $i++): ?><?php if ($i === $pg): ?><span class="cur"><?php echo $i; ?></span><?php else: ?><a href="<?php echo $h($url(['page' => $i])); ?>"><?php echo $i; ?></a><?php endif; ?><?php endfor; ?>
                            <?php if ($pg < $pages): ?><a href="<?php echo $h($url(['page' => $pg + 1])); ?>" aria-label="Next"><i class="bi bi-chevron-right"></i></a><?php endif; ?>
                        </div><?php endif; ?>
                    </div>
                <?php endif; ?>
            </div>
        </section>
    </main>

    <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/js/bootstrap.bundle.min.js" integrity="sha384-kenU1KFdBIe4zVF0s0G1M5b4hcpxyD9F7jL+jjXkk+Q2h455rYXK/7HAuoJl+0I4" crossorigin="anonymous"></script>
    <script src="../assets_new/js/main.js"></script>

    <!-- Request a PDF copy of the goal sheet (goalsheet_copy_request.php) -->
    <div class="modal fade" id="gcReqModal" tabindex="-1" aria-labelledby="gcReqTitle" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content" style="border-radius:16px">
                <div class="modal-header">
                    <h5 class="modal-title" id="gcReqTitle">Request a PDF copy</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <p class="small mb-2">Your request for a PDF copy of goal sheet <strong id="gcReqId"></strong> will be sent to HR for approval. Once approved, the copy is emailed to you.</p>
                    <label for="gcPurpose" class="form-label small fw-semibold">Purpose <span class="fw-normal text-muted">(optional)</span></label>
                    <input type="text" class="form-control" id="gcPurpose" maxlength="200" placeholder="e.g. To share with my college supervisor">
                    <div class="alert alert-danger small mt-3 mb-0 d-none" id="gcReqErr"></div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="button" class="btn btn-primary" id="gcReqSend"><i class="bi bi-send"></i> Send request</button>
                </div>
            </div>
        </div>
    </div>
    <script>
        (function() {
            const m = document.getElementById('gcReqModal');
            if (!m) return;
            let gid = '';
            document.addEventListener('click', e => {
                const a = e.target.closest('.gc-request');
                if (!a) return;
                e.preventDefault();
                gid = a.dataset.id;
                document.getElementById('gcReqId').textContent = gid;
                document.getElementById('gcPurpose').value = '';
                document.getElementById('gcReqErr').classList.add('d-none');
                const b = document.getElementById('gcReqSend');
                b.disabled = false;
                b.innerHTML = '<i class="bi bi-send"></i> Send request';
                bootstrap.Modal.getOrCreateInstance(m).show();
            });
            document.getElementById('gcReqSend').addEventListener('click', () => {
                const b = document.getElementById('gcReqSend'), err = document.getElementById('gcReqErr');
                b.disabled = true;
                b.innerHTML = '<span class="spinner-border spinner-border-sm"></span> Sending...';
                const fd = new FormData();
                fd.append('goalsheetid', gid);
                fd.append('purpose', document.getElementById('gcPurpose').value);
                fetch('goalsheet_copy_request.php', { method: 'POST', body: fd, headers: { 'X-Requested-With': 'fetch' } })
                    .then(r => r.text().then(t => { try { return JSON.parse(t); } catch (e) { return { success: false, message: 'The request could not be sent (server error ' + r.status + '). Please try again later or contact HR.' }; } }))
                    .catch(() => ({ success: false, message: 'Could not reach the server. Please check your connection and try again.' }))
                    .then(d => {
                        if (d.success) {
                            m.querySelector('.modal-body').innerHTML = '<div class="alert alert-success mb-0"><i class="bi bi-check2-circle"></i> ' + d.message.replace(/</g, '&lt;') + '</div>';
                            b.classList.add('d-none');
                            m.addEventListener('hidden.bs.modal', () => location.reload(), { once: true });
                        } else {
                            err.textContent = d.message || 'The request could not be sent.';
                            err.classList.remove('d-none');
                            b.disabled = false;
                            b.innerHTML = '<i class="bi bi-send"></i> Send request';
                        }
                    });
            });
        })();
    </script>
</body>

</html>
