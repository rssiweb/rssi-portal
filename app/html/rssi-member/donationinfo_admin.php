<?php
require_once __DIR__ . "/../../bootstrap.php";

include("../../util/login_util.php");

if (!isLoggedIn("aid")) {
    $_SESSION["login_redirect"] = $_SERVER["PHP_SELF"];
    header("Location: index.php");
    exit;
}
validation();

$h = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$isAdmin = ($role == 'Admin');

/* ------------------------------------------------------------------ save a review (moved here from the public api/donation.php,
   so only a signed-in associate with access to this page can approve or reject; the reviewer is the signed-in person) */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['form-type'] ?? '') === 'donation_review') {
    header('Content-Type: application/json; charset=utf-8');
    $donationid = trim((string)($_POST['donationid'] ?? ''));
    $status = (string)($_POST['reviewer_status'] ?? '');
    $receipt = trim((string)($_POST['bank_receipt_date'] ?? ''));
    $remarks = trim((string)($_POST['reviewer_remarks'] ?? ''));
    if ($donationid === '' || !in_array($status, ['Approved', 'Under review', 'Rejected'], true)) {
        http_response_code(400); echo json_encode(['error' => true, 'message' => 'Missing fields']); exit;
    }
    if ($receipt !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $receipt)) {
        http_response_code(400); echo json_encode(['error' => true, 'message' => 'Please check the bank receipt date.']); exit;
    }
    $r = pg_query_params($con, "UPDATE donation_paymentdata SET reviewedby = $1, status = $2, reviewer_remarks = $3, reviewedon = $4, bank_receipt_date = NULLIF($5, '')::date WHERE donationid = $6",
        [$associatenumber, $status, $remarks === '' ? null : $remarks, date('Y-m-d H:i:s'), $receipt, $donationid]);
    if (!$r || pg_affected_rows($r) !== 1) { http_response_code(500); echo json_encode(['error' => true, 'message' => 'Update failed']); exit; }
    echo json_encode(['status' => 'success']); exit;
}

/* ------------------------------------------------------------------ filters */
// Financial year runs April to March, e.g. 2026-2027
$curStart = (int)date('m') >= 4 ? (int)date('Y') : (int)date('Y') - 1;
$fyears = [];
for ($i = 0; $i < 6; $i++) $fyears[] = ($curStart - $i) . '-' . ($curStart - $i + 1);

$searchField = trim((string)($_POST['searchField'] ?? $_GET['q'] ?? ''));
$fyear = (string)($_POST['get_fyear'] ?? $_GET['fy'] ?? $fyears[0]);   // opens on the current year
if ($fyear !== 'all' && !preg_match('/^\d{4}-\d{4}$/', $fyear)) $fyear = $fyears[0];

/* ------------------------------------------------------------------ data */
$fyExpr = "(CASE WHEN EXTRACT(MONTH FROM pd.timestamp) >= 4 THEN EXTRACT(YEAR FROM pd.timestamp) ELSE EXTRACT(YEAR FROM pd.timestamp) - 1 END)::int";
$sql = "SELECT pd.*, ud.fullname, ud.email, ud.id_type, ud.id_number,
               $fyExpr || '-' || ($fyExpr + 1) AS financial_year
          FROM donation_paymentdata AS pd
          LEFT JOIN donation_userdata AS ud ON pd.tel = ud.tel
         WHERE ($1::text IS NULL OR pd.donationid ILIKE '%' || $1 || '%' OR pd.tel ILIKE '%' || $1 || '%'
                OR ud.fullname ILIKE '%' || $1 || '%' OR ud.email ILIKE '%' || $1 || '%' OR pd.transactionid ILIKE '%' || $1 || '%')
           AND ($2::text IS NULL OR $fyExpr || '-' || ($fyExpr + 1) = $2)
         ORDER BY pd.timestamp DESC";
$res = @pg_query_params($con, $sql, [$searchField !== '' ? $searchField : null, $fyear !== 'all' ? $fyear : null]);
if (!$res) {   // older table without the ID columns: same list without them
    $sql2 = str_replace(", ud.id_type, ud.id_number", ", NULL AS id_type, NULL AS id_number", $sql);
    $res = pg_query_params($con, $sql2, [$searchField !== '' ? $searchField : null, $fyear !== 'all' ? $fyear : null]);
}
$rows = $res ? (pg_fetch_all($res) ?: []) : [];

/* ------------------------------------------------------------------ figures */
$norm = function ($s) {
    $s = trim((string)$s);
    if ($s === '' || strcasecmp($s, 'Pending') === 0 || strcasecmp($s, 'Under review') === 0) return 'review';
    if (strcasecmp($s, 'Approved') === 0) return 'approved';
    if (strcasecmp($s, 'Rejected') === 0) return 'rejected';
    return 'review';
};
$cur = fn($c) => strtoupper(trim((string)$c)) ?: 'INR';
$sym = fn($c) => ['INR' => '₹', 'USD' => '$', 'EUR' => '€', 'GBP' => '£'][$cur($c)] ?? ($cur($c) . ' ');
$money = fn($n, $c = 'INR') => $sym($c) . number_format((float)$n, 2);
$moneyShort = function ($n) {   // compact rupees for the month bars: ₹1.2 L, ₹2.5 Cr
    $n = (float)$n;
    if ($n >= 1e7) return '₹' . rtrim(rtrim(number_format($n / 1e7, 2), '0'), '.') . ' Cr';
    if ($n >= 1e5) return '₹' . rtrim(rtrim(number_format($n / 1e5, 2), '0'), '.') . ' L';
    if ($n >= 1e3) return '₹' . rtrim(rtrim(number_format($n / 1e3, 1), '0'), '.') . 'k';
    return '₹' . number_format($n, 0);
};

$count = ['approved' => 0, 'review' => 0, 'rejected' => 0];
$byCur = [];          // currency => ['approved' => sum, 'review' => sum]
$donors = [];
$approvedDonors = [];
$months = [];         // 'YYYY-MM' => approved INR
$largest = null;
foreach ($rows as $r) {
    $g = $norm($r['status']); $c = $cur($r['currency']); $amt = (float)$r['amount'];
    $count[$g]++;
    $byCur[$c][$g] = ($byCur[$c][$g] ?? 0) + $amt;
    $donors[$r['tel'] ?: $r['donationid']] = true;
    if ($g === 'approved') {
        $approvedDonors[$r['tel'] ?: $r['donationid']] = true;
        if ($c === 'INR') {
            $m = date('Y-m', strtotime($r['timestamp']));
            $months[$m] = ($months[$m] ?? 0) + $amt;
            if (!$largest || $amt > (float)$largest['amount']) $largest = $r;
        }
    }
}
$inrApproved = $byCur['INR']['approved'] ?? 0;
$inrReview = $byCur['INR']['review'] ?? 0;
$otherCur = array_filter(array_keys($byCur), fn($c) => $c !== 'INR' && !empty($byCur[$c]['approved']));
$approvedInrCount = count(array_filter($rows, fn($r) => $norm($r['status']) === 'approved' && $cur($r['currency']) === 'INR'));
$avg = $approvedInrCount ? $inrApproved / $approvedInrCount : 0;

// Month bars for the chosen financial year (April to March); for "all years", the last 12 months that have donations
$bars = [];
if ($fyear !== 'all') {
    $y0 = (int)substr($fyear, 0, 4);
    for ($i = 0; $i < 12; $i++) { $t = mktime(0, 0, 0, 4 + $i, 1, $y0); $bars[date('Y-m', $t)] = ['label' => date('M', $t), 'v' => 0]; }
} else {
    $keys = array_keys($months); sort($keys);
    foreach (array_slice($keys, -12) as $k) $bars[$k] = ['label' => date('M y', strtotime($k . '-01')), 'v' => 0];
}
foreach ($months as $k => $v) if (isset($bars[$k])) $bars[$k]['v'] = $v;
$barMax = max(1, max(array_merge([0], array_values(array_map(fn($b) => $b['v'], $bars)))));
$thisMonth = date('Y-m');

$fyLabel = $fyear === 'all' ? 'All years' : 'FY ' . substr($fyear, 0, 4) . '–' . substr($fyear, -2);
$pill = fn($g, $s) => '<span class="dn-pill ' . $g . '">' . $h($g === 'review' ? ($s ?: 'Under review') : $s) . '</span>';
?>
<!doctype html>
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
    <link rel="stylesheet" href="https://cdn.datatables.net/2.1.4/css/dataTables.bootstrap5.css">
    <script src="https://code.jquery.com/jquery-3.7.1.min.js"></script>
    <script src="https://cdn.datatables.net/2.1.4/js/dataTables.js"></script>
    <script src="https://cdn.datatables.net/2.1.4/js/dataTables.bootstrap5.js"></script>
    <style>
        .dn, #myModal { --ink: #1f2937; --sub: #64748b; --mute: #94a3b8; --line: #edf1f6; --soft: #f7f9fc; --brand: #3567d6; --tint: #e8effc;
              --ok: #1e7a46; --ok-soft: #eaf6ef; --wait: #8a5a00; --wait-soft: #fff5dc; --bad: #b42318; --bad-soft: #fdecec; color: var(--ink); }
        .dn [hidden], #myModal [hidden] { display: none !important; }
        .dn-card { background: #fff; border-radius: 16px; padding: 18px 20px; margin-bottom: 16px; box-shadow: 0 1px 2px rgba(15, 23, 42, .04), 0 4px 14px rgba(15, 23, 42, .03); }

        /* top bar: year, search, actions */
        .dn-bar { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; }
        .dn-years { display: flex; flex-wrap: wrap; gap: 6px; }
        .dn-year { border: 0; background: var(--soft); color: #475569; border-radius: 999px; padding: 7px 14px; font-size: .86rem; font-weight: 500; transition: background .15s; }
        .dn-year:hover { background: #eef2f8; }
        .dn-year.on { background: var(--tint); color: #2f55a8; }
        .dn-search { position: relative; display: flex; align-items: center; flex: 1 1 260px; max-width: 420px; height: 40px; background: var(--soft); border-radius: 12px; padding: 4px; margin-left: auto; transition: box-shadow .15s, background .15s; }
        .dn-search:focus-within { background: #fff; box-shadow: 0 0 0 2px #dce7fb; }
        .dn-search > i { position: absolute; left: 13px; color: var(--mute); pointer-events: none; }
        .dn-search input { border: 0; background: transparent; height: 100%; flex: 1; padding-left: 34px; font-size: .9rem; outline: none; color: #334155; min-width: 0; }
        .dn-search input::placeholder { color: #a3adbd; }
        .dn-btn { display: inline-flex; align-items: center; gap: 6px; height: 40px; padding: 0 14px; border: 0; border-radius: 11px; font-weight: 500; font-size: .88rem; text-decoration: none; white-space: nowrap; transition: background .15s; }
        .dn-btn.soft { background: var(--soft); color: #475569; }
        .dn-btn.soft:hover { background: #eef2f8; color: var(--ink); }
        .dn-btn.tint { background: var(--tint); color: #2f55a8; }
        .dn-btn.tint:hover { background: #dce7fb; }
        .dn-search .dn-btn { height: 100%; border-radius: 9px; padding: 0 12px; }
        @media (max-width: 767px) { .dn-search { margin-left: 0; max-width: none; flex-basis: 100%; } }

        /* number tiles */
        .dn-tiles { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 12px; margin-bottom: 16px; }
        @media (max-width: 991px) { .dn-tiles { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
        .dn-tile { background: #fff; border-radius: 16px; padding: 16px 18px; box-shadow: 0 1px 2px rgba(15, 23, 42, .04), 0 4px 14px rgba(15, 23, 42, .03); }
        .dn-tile .k { display: flex; align-items: center; gap: 8px; font-size: .8rem; color: var(--sub); }
        .dn-tile .k .ic { width: 28px; height: 28px; border-radius: 9px; display: inline-flex; align-items: center; justify-content: center; font-size: .95rem; }
        .dn-tile .v { font-size: 1.55rem; font-weight: 600; margin-top: 8px; letter-spacing: -.01em; font-variant-numeric: tabular-nums; }
        .dn-tile .n { font-size: .78rem; color: var(--mute); margin-top: 2px; }
        .ic.ok { background: var(--ok-soft); color: var(--ok); }
        .ic.wait { background: var(--wait-soft); color: var(--wait); }
        .ic.info { background: var(--tint); color: #2f55a8; }
        .ic.vio { background: #f1edfd; color: #5b45b0; }

        /* month bars */
        .dn-trend-h { display: flex; flex-wrap: wrap; align-items: baseline; gap: 6px 14px; margin-bottom: 12px; }
        .dn-trend-h .t { font-weight: 600; }
        .dn-trend-h .s { font-size: .8rem; color: var(--mute); }
        .dn-bars { display: grid; grid-auto-flow: column; grid-auto-columns: minmax(0, 1fr); gap: 8px; align-items: end; height: 150px; }
        .dn-bar-c { display: flex; flex-direction: column; align-items: center; justify-content: flex-end; height: 100%; gap: 6px; min-width: 0; }
        .dn-bar-c .b { width: 100%; max-width: 38px; border-radius: 8px 8px 4px 4px; background: #dce7fb; min-height: 4px; transition: background .15s; position: relative; }
        .dn-bar-c:hover .b { background: #b9cff6; }
        .dn-bar-c.now .b { background: #9ab8f0; }
        .dn-bar-c .b.zero { background: #f1f4f9; }
        .dn-bar-c .l { font-size: .72rem; color: var(--mute); white-space: nowrap; }
        .dn-bar-c .tip { font-size: .68rem; color: #475569; font-weight: 600; white-space: nowrap; }
        @media (max-width: 575px) { .dn-bar-c .tip { font-size: .56rem; } .dn-bars { gap: 4px; } }
        .dn-split { display: flex; flex-wrap: wrap; gap: 8px 18px; margin-top: 14px; font-size: .82rem; color: var(--sub); }
        .dn-split b { color: var(--ink); font-weight: 600; }

        /* list */
        .dn-list-h { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; margin-bottom: 10px; }
        .dn-list-h .t { font-weight: 600; margin-right: 6px; }
        .dn-chip { border: 0; background: var(--soft); color: #475569; border-radius: 999px; padding: 5px 12px; font-size: .82rem; }
        .dn-chip b { font-weight: 600; margin-left: 4px; color: var(--mute); }
        .dn-chip.on { background: var(--tint); color: #2f55a8; }
        .dn-chip.on b { color: #2f55a8; }
        .dn #table-id { font-size: .88rem; }
        .dn #table-id thead th { font-size: .7rem; text-transform: uppercase; letter-spacing: .05em; color: var(--mute); font-weight: 600; background: transparent; border-bottom: 1px solid var(--line); white-space: nowrap; text-align: left; }
        .dn #table-id td { border-color: #f3f5f9; vertical-align: middle; text-align: left; }
        .dn #table-id th.text-end, .dn #table-id td.text-end { text-align: right !important; }
        .dn #table-id tbody tr:hover > * { background: #fafbfd; }
        .dn .nm { font-weight: 500; }
        .dn .meta { font-size: .76rem; color: var(--mute); }
        .dn .amt { font-weight: 600; white-space: nowrap; font-variant-numeric: tabular-nums; }
        .dn .ref { color: var(--brand); text-decoration: none; font-weight: 500; }
        .dn .ref:hover { text-decoration: underline; }
        .dn-pill { display: inline-block; border-radius: 999px; padding: 3px 10px; font-size: .74rem; font-weight: 600; white-space: nowrap; }
        .dn-pill.approved { background: var(--ok-soft); color: var(--ok); }
        .dn-pill.review { background: var(--wait-soft); color: var(--wait); }
        .dn-pill.rejected { background: var(--bad-soft); color: var(--bad); }
        .dn-dots { border: 0; background: transparent; color: var(--sub); width: 32px; height: 32px; border-radius: 9px; }
        .dn-dots:hover { background: var(--soft); }
        .dn .dropdown-menu { border: 0; border-radius: 12px; box-shadow: 0 10px 30px rgba(15, 23, 42, .12); padding: 6px; }
        .dn .dropdown-item { border-radius: 8px; font-size: .88rem; }
        .dn-empty { text-align: center; color: var(--mute); padding: 36px 10px; }
        .dn-empty i { font-size: 1.8rem; display: block; margin-bottom: 6px; color: #c8d2e2; }
        .dn div.dt-container .dt-search input, .dn div.dt-container .dt-length select { border-radius: 9px; border: 0; background: var(--soft); }

        /* review window */
        #myModal .modal-content { border: 0; border-radius: 20px; box-shadow: 0 20px 50px rgba(15, 23, 42, .12); }
        #myModal .modal-header, #myModal .modal-footer { border: 0; padding: 20px 24px 6px; }
        #myModal .modal-footer { padding: 6px 24px 18px; }
        #myModal .modal-body { padding: 8px 24px; }
        #myModal .modal-title { font-weight: 600; }
        .rv-sum { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 10px 18px; background: var(--soft); border-radius: 14px; padding: 14px 16px; font-size: .88rem; margin-bottom: 14px; }
        .rv-sum .k { font-size: .72rem; color: var(--mute); }
        .rv-sum .v { font-weight: 500; word-break: break-word; }
        .rv-msg { background: #fff; border-radius: 12px; box-shadow: 0 0 0 1px var(--line); padding: 10px 14px; font-size: .88rem; color: #334155; margin-bottom: 16px; white-space: pre-wrap; }
        #myModal .form-label { font-size: .82rem; font-weight: 600; color: #475569; }
        #myModal .form-control, #myModal .form-select { border-radius: 10px; border: 1px solid #dfe5ee; background: #fff; color: var(--ink); }
        #myModal .form-control:hover, #myModal .form-select:hover { border-color: #cdd6e3; }
        #myModal .form-control:focus, #myModal .form-select:focus { border-color: #9ab8f0; box-shadow: 0 0 0 3px rgba(53, 103, 214, .10); }
        /* locked (approved or rejected): read-only look */
        #donation_review.locked .form-control, #donation_review.locked .form-select { background: var(--soft); border-color: transparent; color: #475569; cursor: not-allowed; }
        .dn-btn:disabled { opacity: .5; cursor: not-allowed; }
        .rv-lock { display: inline-flex; align-items: center; gap: 6px; background: var(--soft); color: var(--sub); border-radius: 999px; padding: 6px 12px; font-size: .8rem; }
        .rv-by { font-size: .76rem; color: var(--mute); font-style: italic; }
    </style>
</head>

<body>
    <?php include 'inactive_session_expire_check.php'; ?>
    <?php include 'includes/header.php'; ?>

    <main id="main" class="main">
        <div class="pagetitle">
            <h1><?php echo getPageTitle(); ?></h1>
            <?php echo generateDynamicBreadcrumb(); ?>
        </div>

        <section class="section dn">
            <!-- Year, search and actions -->
            <div class="dn-card">
                <form action="" method="POST" class="dn-bar" id="filterForm">
                    <input type="hidden" name="get_fyear" id="get_fyear" value="<?php echo $h($fyear); ?>">
                    <div class="dn-years" role="group" aria-label="Financial year">
                        <?php foreach ($fyears as $fy): ?>
                            <button type="submit" class="dn-year <?php echo $fy === $fyear ? 'on' : ''; ?>" data-fy="<?php echo $fy; ?>">FY <?php echo substr($fy, 0, 4) . '–' . substr($fy, -2); ?></button>
                        <?php endforeach; ?>
                        <button type="submit" class="dn-year <?php echo $fyear === 'all' ? 'on' : ''; ?>" data-fy="all">All years</button>
                    </div>
                    <div class="dn-search">
                        <i class="bi bi-search"></i>
                        <input name="searchField" placeholder="Donation ref, phone, name or email" value="<?php echo $h($searchField); ?>" aria-label="Search donations">
                        <?php if ($searchField !== ''): ?><a href="donationinfo_admin.php" class="dn-btn soft" title="Clear search" style="background:transparent">Clear</a><?php endif; ?>
                        <button type="submit" name="search_by_id" class="dn-btn tint">Search</button>
                    </div>
                </form>
                <div class="d-flex flex-wrap gap-2 mt-2 justify-content-end">
                    <a href="old_donationinfo_admin.php" class="dn-btn soft"><i class="bi bi-clock-history"></i> Donations till June 2023</a>
                    <?php if ($isAdmin): ?>
                        <form method="POST" action="export_function.php" class="m-0">
                            <input type="hidden" value="donation" name="export_type" />
                            <input type="hidden" value="<?php echo $h($searchField); ?>" name="searchField_export" />
                            <input type="hidden" value="<?php echo $h($fyear === 'all' ? '' : $fyear); ?>" name="fyear_export" />
                            <button type="submit" id="export" name="export" class="dn-btn soft" title="Export the donations shown as CSV"><i class="bi bi-download"></i> Export</button>
                        </form>
                    <?php endif; ?>
                </div>
            </div>

            <!-- The numbers -->
            <div class="dn-tiles">
                <div class="dn-tile">
                    <div class="k"><span class="ic ok"><i class="bi bi-check2-circle"></i></span>Received (approved)</div>
                    <div class="v" title="<?php echo $h($money($inrApproved)); ?>"><?php echo $h($money($inrApproved)); ?></div>
                    <div class="n"><?php echo $count['approved']; ?> donation<?php echo $count['approved'] == 1 ? '' : 's'; ?><?php foreach ($otherCur as $c): ?> · plus <?php echo $h($money($byCur[$c]['approved'], $c)); ?><?php endforeach; ?></div>
                </div>
                <div class="dn-tile">
                    <div class="k"><span class="ic wait"><i class="bi bi-hourglass-split"></i></span>Awaiting review</div>
                    <div class="v"><?php echo $count['review']; ?></div>
                    <div class="n"><?php echo $h($money($inrReview)); ?> not yet approved</div>
                </div>
                <div class="dn-tile">
                    <div class="k"><span class="ic info"><i class="bi bi-people"></i></span>Donors</div>
                    <div class="v"><?php echo count($approvedDonors); ?></div>
                    <div class="n">gave an approved donation · <?php echo count($donors); ?> in all, incl. pending</div>
                </div>
                <div class="dn-tile">
                    <div class="k"><span class="ic vio"><i class="bi bi-graph-up"></i></span>Average donation</div>
                    <div class="v"><?php echo $h($money($avg)); ?></div>
                    <div class="n"><?php echo $largest ? 'Largest ' . $h($money($largest['amount'])) : 'No approved donations yet'; ?></div>
                </div>
            </div>

            <!-- Month by month -->
            <?php if ($bars): ?>
                <div class="dn-card">
                    <div class="dn-trend-h">
                        <span class="t">Approved donations by month</span>
                        <span class="s"><?php echo $h($fyLabel); ?><?php echo $searchField !== '' ? ' · matching “' . $h($searchField) . '”' : ''; ?> · in ₹</span>
                    </div>
                    <div class="dn-bars" role="img" aria-label="Approved donations per month">
                        <?php foreach ($bars as $k => $b): $pct = $b['v'] > 0 ? max(4, round($b['v'] / $barMax * 100)) : 3; ?>
                            <div class="dn-bar-c <?php echo $k === $thisMonth ? 'now' : ''; ?>" title="<?php echo $h($b['label'] . ': ' . $money($b['v'])); ?>">
                                <span class="tip"><?php echo $b['v'] > 0 ? $h($moneyShort($b['v'])) : ''; ?></span>
                                <div class="b <?php echo $b['v'] > 0 ? '' : 'zero'; ?>" style="height: <?php echo $pct; ?>%"></div>
                                <span class="l"><?php echo $h($b['label']); ?></span>
                            </div>
                        <?php endforeach; ?>
                    </div>
                    <?php $best = $months ? array_keys($months, max($months))[0] : null; ?>
                    <div class="dn-split">
                        <span>Approved <b><?php echo $h($money($inrApproved)); ?></b></span>
                        <span>Awaiting review <b><?php echo $h($money($inrReview)); ?></b></span>
                        <span>Rejected <b><?php echo $h($money($byCur['INR']['rejected'] ?? 0)); ?></b></span>
                        <?php if ($best): ?><span>Best month <b><?php echo $h(date('M Y', strtotime($best . '-01')) . ' · ' . $money($months[$best])); ?></b></span><?php endif; ?>
                    </div>
                </div>
            <?php endif; ?>

            <!-- The donations -->
            <div class="dn-card">
                <div class="dn-list-h">
                    <span class="t">Donations</span>
                    <div class="d-flex flex-wrap gap-2" id="chips">
                        <button type="button" class="dn-chip on" data-f="">All<b><?php echo count($rows); ?></b></button>
                        <button type="button" class="dn-chip" data-f="review">Awaiting review<b><?php echo $count['review']; ?></b></button>
                        <button type="button" class="dn-chip" data-f="approved">Approved<b><?php echo $count['approved']; ?></b></button>
                        <button type="button" class="dn-chip" data-f="rejected">Rejected<b><?php echo $count['rejected']; ?></b></button>
                    </div>
                </div>

                <?php if ($rows): ?>
                    <div class="table-responsive">
                        <table class="table" id="table-id">
                            <thead>
                                <tr>
                                    <th>Donor</th>
                                    <th>Donation</th>
                                    <th>Submitted</th>
                                    <th>Bank receipt</th>
                                    <th class="text-end">Amount</th>
                                    <th>Status</th>
                                    <th>PAN / ID</th>
                                    <th></th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($rows as $r):
                                    $g = $norm($r['status']); $id = $r['donationid'];
                                    $idType = trim((string)($r['id_type'] ?? '')); $idNo = trim((string)($r['id_number'] ?? '')); ?>
                                    <tr data-group="<?php echo $g; ?>">
                                        <td>
                                            <div class="nm"><?php echo $h($r['fullname'] ?: '–'); ?></div>
                                            <div class="meta"><?php echo $h($r['tel']); ?><?php echo $r['email'] ? ' · ' . $h($r['email']) : ''; ?></div>
                                        </td>
                                        <td>
                                            <?php if ($g === 'approved'): ?><a class="ref" href="/donation_invoice.php?searchField=<?php echo urlencode($id); ?>" target="_blank" title="Open the invoice"><?php echo $h($id); ?></a>
                                            <?php else: ?><span class="fw-medium"><?php echo $h($id); ?></span><?php endif; ?>
                                            <div class="meta"><?php echo $h($r['financial_year']); ?> · Online<?php echo $r['transactionid'] ? ' · Txn ' . $h($r['transactionid']) : ''; ?></div>
                                        </td>
                                        <td data-order="<?php echo $h($r['timestamp']); ?>"><?php echo date('d M Y', strtotime($r['timestamp'])); ?><div class="meta"><?php echo date('g:i a', strtotime($r['timestamp'])); ?></div></td>
                                        <td data-order="<?php echo $h($r['bank_receipt_date'] ?? ''); ?>"><?php echo !empty($r['bank_receipt_date']) ? date('d M Y', strtotime($r['bank_receipt_date'])) : '<span class="meta">–</span>'; ?></td>
                                        <td class="text-end amt" data-order="<?php echo (float)$r['amount']; ?>"><?php echo $h($money($r['amount'], $r['currency'])); ?></td>
                                        <td><?php echo $pill($g, $r['status']); ?></td>
                                        <td><?php echo $idNo !== '' ? ($idType !== '' ? '<span class="meta">' . $h($idType) . '</span><br>' : '') . $h($idNo) : '<span class="meta">–</span>'; ?></td>
                                        <td class="text-end">
                                            <?php if ($isAdmin): ?>
                                                <div class="dropdown">
                                                    <button class="dn-dots" type="button" data-bs-toggle="dropdown" aria-expanded="false" aria-label="Actions for <?php echo $h($id); ?>"><i class="bi bi-three-dots-vertical"></i></button>
                                                    <ul class="dropdown-menu dropdown-menu-end">
                                                        <li><button class="dropdown-item" type="button" onclick="showDetails(<?php echo $h(json_encode((string)$id)); ?>)"><i class="bi bi-box-arrow-up-right me-2"></i> Review details</button></li>
                                                        <?php if (!empty($r['tel']) && $g === 'approved'):
                                                            $msg = "Dear {$r['fullname']} ({$r['tel']}),\n\nThank you for your generous donation! Your invoice for Donation ID $id has been issued and emailed to your registered email address.\n\nWe greatly appreciate your support for our cause. Please feel free to reach out if you have any questions or need assistance.\n\n--RSSI\n\n**This is an automatically generated SMS"; ?>
                                                            <li><a class="dropdown-item" href="<?php echo $h('https://api.whatsapp.com/send?phone=91' . urlencode($r['tel']) . '&text=' . urlencode($msg)); ?>" target="_blank" rel="noopener"><i class="bi bi-whatsapp me-2"></i> Send WhatsApp</a></li>
                                                        <?php endif; ?>
                                                        <?php if (!empty($r['email']) && $g === 'approved'): ?>
                                                            <li>
                                                                <form action="#" name="email-form-<?php echo $h($id); ?>" class="email-form m-0" method="POST">
                                                                    <input type="hidden" name="template" value="donation_invoice">
                                                                    <input type="hidden" name="data[donationid]" value="<?php echo $h($id); ?>">
                                                                    <input type="hidden" name="data[fullname]" value="<?php echo $h($r['fullname']); ?>">
                                                                    <input type="hidden" name="email" value="<?php echo $h($r['email']); ?>">
                                                                    <button type="submit" class="dropdown-item"><i class="bi bi-envelope-at me-2"></i> Email the invoice</button>
                                                                </form>
                                                            </li>
                                                        <?php endif; ?>
                                                    </ul>
                                                </div>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php else: ?>
                    <div class="dn-empty"><i class="bi bi-inbox"></i>No donations found for <?php echo $h($fyLabel); ?><?php echo $searchField !== '' ? ' matching “' . $h($searchField) . '”' : ''; ?>.</div>
                <?php endif; ?>
            </div>
        </section>
    </main>

    <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>

    <!-- Review window -->
    <div class="modal fade" id="myModal" data-bs-backdrop="static" data-bs-keyboard="false" tabindex="-1" aria-labelledby="exampleModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
            <div class="modal-content">
                <div class="modal-header">
                    <div>
                        <h5 class="modal-title mb-0" id="exampleModalLabel">Donation review</h5>
                        <div class="small text-muted"><span class="donationid"></span></div>
                    </div>
                    <span id="status" class="dn-pill review ms-auto me-3"></span>
                    <button type="button" class="btn-close m-0" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <div class="rv-sum">
                        <div><div class="k">Donor</div><div class="v" id="rvName"></div></div>
                        <div><div class="k">Amount</div><div class="v" id="rvAmount"></div></div>
                        <div><div class="k">Phone / email</div><div class="v" id="rvContact"></div></div>
                        <div><div class="k">Transaction ID</div><div class="v" id="rvTxn"></div></div>
                        <div><div class="k">Submitted</div><div class="v" id="rvWhen"></div></div>
                        <div><div class="k">PAN / ID</div><div class="v" id="rvPan"></div></div>
                    </div>
                    <div class="form-label mb-1">Message from the donor</div>
                    <div class="rv-msg"><span class="message"></span></div>

                    <form id="donation_review" action="#" method="POST">
                        <input type="hidden" name="form-type" value="donation_review" readonly>
                        <input type="hidden" name="reviewer_id" value="<?php echo $h($associatenumber); ?>" readonly>
                        <input type="hidden" name="donationid" id="donationid" readonly>
                        <div class="row g-3">
                            <div class="col-md-6">
                                <label for="bank_receipt_date" class="form-label">Bank receipt date</label>
                                <input type="date" name="bank_receipt_date" id="bank_receipt_date" class="form-control" required>
                            </div>
                            <div class="col-md-6">
                                <label for="reviewer_status" class="form-label">Status</label>
                                <select name="reviewer_status" id="reviewer_status" class="form-select" required>
                                    <option value="" disabled selected hidden>Select status</option>
                                    <option value="Approved">Approved</option>
                                    <option value="Under review">Under review</option>
                                    <option value="Rejected">Rejected</option>
                                </select>
                            </div>
                            <div class="col-12">
                                <label for="reviewer_remarks" class="form-label">Reviewer remarks</label>
                                <textarea name="reviewer_remarks" id="reviewer_remarks" class="form-control" rows="2" placeholder="Visible to the review team"></textarea>
                            </div>
                        </div>
                        <div class="d-flex align-items-center gap-2 mt-3">
                            <span class="rv-by">Updated by <span class="reviewedby"></span> on <span class="reviewedon"></span></span>
                            <span class="rv-lock ms-auto" id="lockNote" hidden><i class="bi bi-lock"></i> Approved and rejected donations can't be changed</span>
                            <button type="submit" id="donationupdate" class="dn-btn tint ms-2">
                                <span id="submitText">Update</span>
                                <span id="submitSpinner" class="spinner-border spinner-border-sm d-none" role="status" aria-hidden="true"></span>
                            </button>
                        </div>
                    </form>
                </div>
                <div class="modal-footer">
                    <button type="button" id="closedetails-footer" class="dn-btn soft" data-bs-dismiss="modal">Close</button>
                </div>
            </div>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/js/bootstrap.bundle.min.js" integrity="sha384-kenU1KFdBIe4zVF0s0G1M5b4hcpxyD9F7jL+jjXkk+Q2h455rYXK/7HAuoJl+0I4" crossorigin="anonymous"></script>
    <script src="../assets_new/js/main.js"></script>
    <script>
        var data = <?php echo json_encode(array_map(fn($r) => [
            'donationid' => $r['donationid'], 'fullname' => $r['fullname'], 'tel' => $r['tel'], 'email' => $r['email'],
            'amount' => $r['amount'], 'currency' => $r['currency'], 'transactionid' => $r['transactionid'], 'timestamp' => $r['timestamp'],
            'status' => $r['status'], 'message' => $r['message'] ?? '', 'reviewer_remarks' => $r['reviewer_remarks'] ?? '',
            'bank_receipt_date' => $r['bank_receipt_date'] ?? '', 'reviewedby' => $r['reviewedby'] ?? '', 'reviewedon' => $r['reviewedon'] ?? '',
            'id_type' => $r['id_type'] ?? '', 'id_number' => $r['id_number'] ?? '',
        ], $rows), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP); ?>;
        (function () {
            'use strict';
            const txt = (el, v) => { if (el) el.textContent = v; };
            const fmt = (n, c) => ({ INR: '₹', USD: '$', EUR: '€', GBP: '£' }[(c || 'INR').toUpperCase()] || (c + ' ')) + Number(n || 0).toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 });

            // year buttons fill the hidden year field, then the form sends
            document.querySelectorAll('.dn-year').forEach((b) => b.addEventListener('click', () => { document.getElementById('get_fyear').value = b.dataset.fy; }));

            const label = document.getElementById('submitText'), spin = document.getElementById('submitSpinner');

            // review window
            window.showDetails = function (id) {
                const d = data.find((x) => x.donationid === id);
                if (!d) return;
                txt(document.querySelector('.donationid'), d.donationid);
                txt(document.querySelector('.message'), d.message || 'No message provided.');
                txt(document.getElementById('rvName'), d.fullname || '–');
                txt(document.getElementById('rvAmount'), fmt(d.amount, d.currency));
                txt(document.getElementById('rvContact'), [d.tel, d.email].filter(Boolean).join(' · ') || '–');
                txt(document.getElementById('rvTxn'), d.transactionid || '–');
                txt(document.getElementById('rvWhen'), d.timestamp ? new Date(d.timestamp.replace(' ', 'T')).toLocaleString('en-IN', { dateStyle: 'medium', timeStyle: 'short' }) : '–');
                txt(document.getElementById('rvPan'), [d.id_type, d.id_number].filter(Boolean).join(' ') || '–');
                document.getElementById('donationid').value = d.donationid;
                document.getElementById('reviewer_status').value = d.status || '';
                document.getElementById('reviewer_remarks').value = d.reviewer_remarks || '';
                document.getElementById('bank_receipt_date').value = (d.bank_receipt_date || '').slice(0, 10);
                txt(document.querySelector('.reviewedby'), d.reviewedby || '–');
                txt(document.querySelector('.reviewedon'), d.reviewedon || '–');
                const st = document.getElementById('status'), s = (d.status || '').toLowerCase();
                st.className = 'dn-pill ms-auto me-3 ' + (s === 'approved' ? 'approved' : s === 'rejected' ? 'rejected' : 'review');
                st.textContent = d.status || 'Under review';
                // approved or rejected: show the details read-only and take the Update button away
                const locked = s === 'approved' || s === 'rejected';
                const f = document.getElementById('donation_review');
                f.classList.toggle('locked', locked);
                f.querySelectorAll('input:not([type=hidden]), select, textarea').forEach((el) => { el.disabled = locked; });
                const up = document.getElementById('donationupdate');
                up.disabled = locked; up.hidden = locked;
                label.textContent = 'Update'; spin.classList.add('d-none');
                document.getElementById('lockNote').hidden = !locked;
                bootstrap.Modal.getOrCreateInstance(document.getElementById('myModal')).show();
            };

            // save the review (handled at the top of this page; needs the login)
            const form = document.getElementById('donation_review');
            const btn = document.getElementById('donationupdate');
            const reset = () => { btn.disabled = false; label.textContent = 'Update'; spin.classList.add('d-none'); };
            form.addEventListener('submit', (e) => {
                e.preventDefault();
                if (form.classList.contains('locked')) return;
                btn.disabled = true; label.textContent = 'Updating…'; spin.classList.remove('d-none');
                fetch('donationinfo_admin.php', { method: 'POST', body: new FormData(form), credentials: 'same-origin' })
                    .then((r) => r.json())
                    .then((res) => {
                        if (res.status === 'success') { label.textContent = 'Saved'; spin.classList.add('d-none'); alert('Record has been updated.'); location.reload(); return; }
                        alert(res.message || 'Error updating record. Please try again later.'); reset();
                    })
                    .catch((err) => { console.error(err); alert('Something went wrong. Please try again later.'); reset(); });
            });

            // email the invoice (only approved donations with an email have this form)
            document.querySelectorAll('form.email-form').forEach((f) => f.addEventListener('submit', (e) => {
                e.preventDefault();
                fetch('mailer.php', { method: 'POST', body: new FormData(f) }).then(() => alert('Email has been sent.')).catch((err) => console.error(err));
            }));

            // table with status chips
            let filter = '', dt = null;
            if (window.jQuery && $.fn.DataTable && document.querySelector('#table-id tbody tr')) {
                $.fn.dataTable.ext.search.push((settings, row, i) => !filter || settings.aoData[i].nTr.dataset.group === filter);
                dt = $('#table-id').DataTable({ order: [], pageLength: 25, columnDefs: [{ orderable: false, targets: [-1] }], language: { search: '', searchPlaceholder: 'Filter this list…' } });
            }
            document.querySelectorAll('#chips .dn-chip').forEach((c) => c.addEventListener('click', () => {
                document.querySelectorAll('#chips .dn-chip').forEach((x) => x.classList.toggle('on', x === c));
                filter = c.dataset.f;
                if (dt) dt.draw();
            }));
        })();
    </script>
</body>

</html>
