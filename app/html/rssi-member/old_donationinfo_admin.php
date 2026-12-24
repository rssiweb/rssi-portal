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

/* ------------------------------------------------------------------ filters (archive: donations up to June 2023) */
$yr = pg_query($con, "SELECT DISTINCT year FROM donation WHERE year IS NOT NULL AND year <> '' ORDER BY year DESC");
$years = $yr ? array_column(pg_fetch_all($yr) ?: [], 'year') : [];

$q = trim((string)($_POST['get_aid'] ?? $_GET['q'] ?? ''));          // invoice, name, phone, email or transaction
$status = (string)($_POST['get_id'] ?? $_GET['fy'] ?? 'ALL');       // a year from the archive, or ALL
if ($status !== 'ALL' && !in_array($status, $years, true)) $status = 'ALL';

$res = pg_query_params($con, "SELECT * FROM donation
     WHERE ($1::text IS NULL OR invoice::text ILIKE '%' || $1 || '%' OR transactionid::text ILIKE '%' || $1 || '%'
            OR mobilenumber::text ILIKE '%' || $1 || '%' OR emailaddress ILIKE '%' || $1 || '%'
            OR (COALESCE(firstname, '') || ' ' || COALESCE(lastname, '')) ILIKE '%' || $1 || '%')
       AND ($2::text IS NULL OR year = $2)
     ORDER BY id DESC", [$q !== '' ? $q : null, $status !== 'ALL' ? $status : null]);
if (!$res) {
    echo "An error occurred.\n";
    exit;
}
$rows = pg_fetch_all($res) ?: [];

/* ------------------------------------------------------------------ figures */
// Status as on the old page: '--' = on hold, 'rejected' = rejected, anything else = accepted (the approver's name)
$grp = function ($a) { $a = trim((string)$a); return $a === '--' ? 'hold' : (strcasecmp($a, 'rejected') === 0 ? 'rejected' : 'accepted'); };
$num = fn($v) => (float)preg_replace('/[^0-9.]/', '', (string)$v);
$cur = function ($c) { $c = strtoupper(trim((string)$c)); return in_array($c, ['', 'INR', 'RS', 'RS.', 'RUPEES', '₹'], true) ? 'INR' : $c; };
$sym = fn($c) => ['INR' => '₹', 'USD' => '$', 'EUR' => '€', 'GBP' => '£'][$cur($c)] ?? ($cur($c) . ' ');
$money = fn($n, $c = 'INR') => $sym($c) . number_format((float)$n, 2);
$short = function ($n) {
    $n = (float)$n;
    if ($n >= 1e7) return '₹' . rtrim(rtrim(number_format($n / 1e7, 2), '0'), '.') . ' Cr';
    if ($n >= 1e5) return '₹' . rtrim(rtrim(number_format($n / 1e5, 2), '0'), '.') . ' L';
    if ($n >= 1e3) return '₹' . rtrim(rtrim(number_format($n / 1e3, 1), '0'), '.') . 'k';
    return '₹' . number_format($n, 0);
};

$count = ['accepted' => 0, 'hold' => 0, 'rejected' => 0];
$sum = [];                 // currency => group => amount
$byYear = [];              // year => accepted INR
$byPurpose = [];           // purpose => accepted INR
$byMode = [];              // mode => accepted count
$donors = []; $acceptedInr = [];
foreach ($rows as $r) {
    $g = $grp($r['approvedby']); $c = $cur($r['currencyofthedonatedamount']); $a = $num($r['donatedamount']);
    $count[$g]++;
    $sum[$c][$g] = ($sum[$c][$g] ?? 0) + $a;
    if ($g === 'accepted') {
        $donors[trim((string)$r['mobilenumber']) ?: (string)$r['id']] = true;
        $byMode[trim((string)$r['modeofpayment']) ?: 'Not given'] = ($byMode[trim((string)$r['modeofpayment']) ?: 'Not given'] ?? 0) + 1;
        if ($c === 'INR') {
            $acceptedInr[] = $a;
            $y = trim((string)$r['year']) ?: 'Unknown';
            $byYear[$y] = ($byYear[$y] ?? 0) + $a;
            $p = trim((string)$r['youwantustospendyourdonationfor']) ?: 'Not specified';
            $byPurpose[$p] = ($byPurpose[$p] ?? 0) + $a;
        }
    }
}
$inrAccepted = $sum['INR']['accepted'] ?? 0;
$inrHold = $sum['INR']['hold'] ?? 0;
$otherCur = array_filter(array_keys($sum), fn($c) => $c !== 'INR' && !empty($sum[$c]['accepted']));
$avg = $acceptedInr ? array_sum($acceptedInr) / count($acceptedInr) : 0;
$largest = $acceptedInr ? max($acceptedInr) : 0;
ksort($byYear);
arsort($byPurpose);
arsort($byMode);
$yearMax = max(1, max(array_merge([0], array_values($byYear))));
$purposeTop = array_slice($byPurpose, 0, 6, true);
$purposeMax = max(1, max(array_merge([0], array_values($purposeTop))));
$label = $status === 'ALL' ? 'All years' : 'FY ' . $status;
$fyShort = fn($y) => preg_match('/^(\d{4})-(\d{4})$/', $y, $m) ? 'FY ' . $m[1] . '–' . substr($m[2], -2) : $y;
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
        .dn { --ink: #1f2937; --sub: #64748b; --mute: #94a3b8; --line: #edf1f6; --soft: #f7f9fc; --brand: #3567d6; --tint: #e8effc;
              --ok: #1e7a46; --ok-soft: #eaf6ef; --wait: #8a5a00; --wait-soft: #fff5dc; --bad: #b42318; --bad-soft: #fdecec; color: var(--ink); }
        .dn [hidden] { display: none !important; }
        .dn-card { background: #fff; border-radius: 16px; padding: 18px 20px; margin-bottom: 16px; box-shadow: 0 1px 2px rgba(15, 23, 42, .04), 0 4px 14px rgba(15, 23, 42, .03); }
        .dn-note { display: flex; align-items: center; gap: 10px; background: #f3f7fd; color: #3b5fb0; border-radius: 12px; padding: 10px 14px; font-size: .86rem; margin-bottom: 14px; }
        .dn-note a { color: #2f55a8; font-weight: 500; }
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
        .dn-two { display: grid; grid-template-columns: minmax(0, 1.2fr) minmax(0, 1fr); gap: 16px; }
        @media (max-width: 991px) { .dn-two { grid-template-columns: 1fr; } }
        .dn-h { display: flex; flex-wrap: wrap; align-items: baseline; gap: 6px 14px; margin-bottom: 12px; }
        .dn-h .t { font-weight: 600; }
        .dn-h .s { font-size: .8rem; color: var(--mute); }
        .dn-bars { display: grid; grid-auto-flow: column; grid-auto-columns: minmax(0, 1fr); gap: 10px; align-items: end; height: 160px; }
        .dn-bar-c { display: flex; flex-direction: column; align-items: center; justify-content: flex-end; height: 100%; gap: 6px; min-width: 0; }
        .dn-bar-c .b { width: 100%; max-width: 54px; border-radius: 8px 8px 4px 4px; background: #dce7fb; min-height: 4px; transition: background .15s; }
        .dn-bar-c:hover .b { background: #b9cff6; }
        .dn-bar-c .l { font-size: .72rem; color: var(--mute); white-space: nowrap; }
        .dn-bar-c .tip { font-size: .7rem; color: #475569; font-weight: 600; white-space: nowrap; }
        .dn-rows .r { display: grid; grid-template-columns: minmax(0, 1fr) auto; gap: 4px 10px; padding: 7px 0; font-size: .86rem; }
        .dn-rows .r .p { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .dn-rows .r .a { font-weight: 600; font-variant-numeric: tabular-nums; }
        .dn-rows .r .track { grid-column: 1 / -1; height: 6px; border-radius: 99px; background: #f1f4f9; overflow: hidden; }
        .dn-rows .r .track i { display: block; height: 100%; border-radius: 99px; background: #c9dafa; }
        .dn-split { display: flex; flex-wrap: wrap; gap: 8px 18px; margin-top: 14px; font-size: .82rem; color: var(--sub); }
        .dn-split b { color: var(--ink); font-weight: 600; }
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
        .dn .purpose { max-width: 220px; }
        .dn-pill { display: inline-block; border-radius: 999px; padding: 3px 10px; font-size: .74rem; font-weight: 600; white-space: nowrap; }
        .dn-pill.accepted { background: var(--ok-soft); color: var(--ok); }
        .dn-pill.hold { background: var(--wait-soft); color: var(--wait); }
        .dn-pill.rejected { background: var(--bad-soft); color: var(--bad); }
        .dn-empty { text-align: center; color: var(--mute); padding: 36px 10px; }
        .dn-empty i { font-size: 1.8rem; display: block; margin-bottom: 6px; color: #c8d2e2; }
        .dn div.dt-container .dt-search input, .dn div.dt-container .dt-length select { border-radius: 9px; border: 0; background: var(--soft); }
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
            <div class="dn-note"><i class="bi bi-archive"></i><span>This is the archive of donations received <b>up to June 2023</b>. Newer donations are on <a href="donationinfo_admin.php">the donations page</a>.</span></div>

            <!-- Year, search and actions -->
            <div class="dn-card">
                <form action="" method="POST" class="dn-bar" id="filterForm">
                    <input type="hidden" name="get_id" id="get_id" value="<?php echo $h($status); ?>">
                    <div class="dn-years" role="group" aria-label="Financial year">
                        <button type="submit" class="dn-year <?php echo $status === 'ALL' ? 'on' : ''; ?>" data-fy="ALL">All years</button>
                        <?php foreach ($years as $y): ?>
                            <button type="submit" class="dn-year <?php echo $y === $status ? 'on' : ''; ?>" data-fy="<?php echo $h($y); ?>"><?php echo $h($fyShort($y)); ?></button>
                        <?php endforeach; ?>
                    </div>
                    <div class="dn-search">
                        <i class="bi bi-search"></i>
                        <input name="get_aid" placeholder="Invoice, name, phone, email or transaction" value="<?php echo $h($q); ?>" aria-label="Search the archive">
                        <?php if ($q !== ''): ?><a href="old_donationinfo_admin.php" class="dn-btn soft" style="background:transparent">Clear</a><?php endif; ?>
                        <button type="submit" name="search_by_id" class="dn-btn tint">Search</button>
                    </div>
                </form>
                <div class="d-flex flex-wrap gap-2 mt-2 justify-content-end">
                    <a href="donationinfo_admin.php" class="dn-btn soft"><i class="bi bi-arrow-left"></i> New donations</a>
                    <?php if ($isAdmin): ?>
                        <form method="POST" action="export_function.php" class="m-0">
                            <input type="hidden" value="donation_old" name="export_type" />
                            <input type="hidden" value="<?php echo $h(ctype_digit($q) ? $q : ''); ?>" name="invoice" /><!-- the export matches an exact invoice number only -->
                            <input type="hidden" value="<?php echo $h($status); ?>" name="fyear" />
                            <button type="submit" id="export" name="export" class="dn-btn soft" title="Export as CSV"><i class="bi bi-download"></i> Export</button>
                        </form>
                    <?php endif; ?>
                </div>
            </div>

            <!-- The numbers -->
            <div class="dn-tiles">
                <div class="dn-tile">
                    <div class="k"><span class="ic ok"><i class="bi bi-check2-circle"></i></span>Received (accepted)</div>
                    <div class="v"><?php echo $h($money($inrAccepted)); ?></div>
                    <div class="n"><?php echo $count['accepted']; ?> donation<?php echo $count['accepted'] == 1 ? '' : 's'; ?><?php foreach ($otherCur as $c): ?> · plus <?php echo $h($money($sum[$c]['accepted'], $c)); ?><?php endforeach; ?></div>
                </div>
                <div class="dn-tile">
                    <div class="k"><span class="ic wait"><i class="bi bi-pause-circle"></i></span>On hold</div>
                    <div class="v"><?php echo $count['hold']; ?></div>
                    <div class="n"><?php echo $h($money($inrHold)); ?> never accepted · <?php echo $count['rejected']; ?> rejected</div>
                </div>
                <div class="dn-tile">
                    <div class="k"><span class="ic info"><i class="bi bi-people"></i></span>Donors</div>
                    <div class="v"><?php echo count($donors); ?></div>
                    <div class="n">with an accepted donation</div>
                </div>
                <div class="dn-tile">
                    <div class="k"><span class="ic vio"><i class="bi bi-graph-up"></i></span>Average donation</div>
                    <div class="v"><?php echo $h($money($avg)); ?></div>
                    <div class="n"><?php echo $largest ? 'Largest ' . $h($money($largest)) : 'No accepted donations'; ?></div>
                </div>
            </div>

            <?php if ($byYear || $byPurpose): ?>
                <div class="dn-two">
                    <div class="dn-card">
                        <div class="dn-h"><span class="t">Accepted donations by year</span><span class="s"><?php echo $h($label); ?> · in ₹</span></div>
                        <div class="dn-bars" role="img" aria-label="Accepted donations per financial year">
                            <?php foreach ($byYear as $y => $v): $pct = $v > 0 ? max(4, round($v / $yearMax * 100)) : 3; ?>
                                <div class="dn-bar-c" title="<?php echo $h($fyShort($y) . ': ' . $money($v)); ?>">
                                    <span class="tip"><?php echo $h($short($v)); ?></span>
                                    <div class="b" style="height: <?php echo $pct; ?>%"></div>
                                    <span class="l"><?php echo $h($fyShort($y)); ?></span>
                                </div>
                            <?php endforeach; ?>
                        </div>
                        <div class="dn-split">
                            <span>Accepted <b><?php echo $h($money($inrAccepted)); ?></b></span>
                            <span>On hold <b><?php echo $h($money($inrHold)); ?></b></span>
                            <span>Rejected <b><?php echo $h($money($sum['INR']['rejected'] ?? 0)); ?></b></span>
                        </div>
                    </div>
                    <div class="dn-card">
                        <div class="dn-h"><span class="t">What donors gave for</span><span class="s">accepted, in ₹</span></div>
                        <div class="dn-rows">
                            <?php foreach ($purposeTop as $p => $v): ?>
                                <div class="r" title="<?php echo $h($p); ?>">
                                    <span class="p"><?php echo $h($p); ?></span><span class="a"><?php echo $h($money($v)); ?></span>
                                    <span class="track"><i style="width: <?php echo max(3, round($v / $purposeMax * 100)); ?>%"></i></span>
                                </div>
                            <?php endforeach; ?>
                        </div>
                        <?php if ($byMode): ?>
                            <div class="dn-split"><?php foreach (array_slice($byMode, 0, 4, true) as $m => $n): ?><span><?php echo $h($m); ?> <b><?php echo $n; ?></b></span><?php endforeach; ?></div>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endif; ?>

            <!-- The donations -->
            <div class="dn-card">
                <div class="dn-list-h">
                    <span class="t">Donations</span>
                    <div class="d-flex flex-wrap gap-2" id="chips">
                        <button type="button" class="dn-chip on" data-f="">All<b><?php echo count($rows); ?></b></button>
                        <button type="button" class="dn-chip" data-f="accepted">Accepted<b><?php echo $count['accepted']; ?></b></button>
                        <button type="button" class="dn-chip" data-f="hold">On hold<b><?php echo $count['hold']; ?></b></button>
                        <button type="button" class="dn-chip" data-f="rejected">Rejected<b><?php echo $count['rejected']; ?></b></button>
                    </div>
                </div>
                <?php if ($rows): ?>
                    <div class="table-responsive">
                        <table class="table" id="table-id">
                            <thead>
                                <tr>
                                    <th>Donor</th>
                                    <th>Invoice</th>
                                    <th>Date</th>
                                    <th class="text-end">Amount</th>
                                    <th>For</th>
                                    <th>Status</th>
                                    <th>National ID</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($rows as $r):
                                    $g = $grp($r['approvedby']);
                                    $name = trim(($r['firstname'] ?? '') . ' ' . ($r['lastname'] ?? '')); ?>
                                    <tr data-group="<?php echo $g; ?>">
                                        <td>
                                            <div class="nm"><?php echo $h($name ?: '—'); ?></div>
                                            <div class="meta"><?php echo $h($r['mobilenumber']); ?><?php echo $r['emailaddress'] ? ' · ' . $h($r['emailaddress']) : ''; ?></div>
                                        </td>
                                        <td>
                                            <?php if (!empty($r['profile'])): ?><a class="ref" href="<?php echo $h($r['profile']); ?>" target="_blank" rel="noopener" title="Open the invoice"><?php echo $h($r['invoice']); ?></a>
                                            <?php else: ?><span class="fw-medium"><?php echo $h($r['invoice']); ?></span><?php endif; ?>
                                            <div class="meta"><?php echo $h($r['year']); ?><?php echo $r['transactionid'] ? ' · Txn ' . $h($r['transactionid']) : ''; ?></div>
                                        </td>
                                        <td data-order="<?php echo $h($r['timestamp']); ?>"><?php echo $r['timestamp'] ? date('d M Y', strtotime($r['timestamp'])) : '—'; ?><div class="meta"><?php echo $h($r['modeofpayment']); ?></div></td>
                                        <td class="text-end amt" data-order="<?php echo $num($r['donatedamount']); ?>"><?php echo $h($money($num($r['donatedamount']), $r['currencyofthedonatedamount'])); ?></td>
                                        <td class="purpose"><?php echo $h($r['youwantustospendyourdonationfor'] ?: '—'); ?></td>
                                        <td>
                                            <span class="dn-pill <?php echo $g; ?>"><?php echo ['accepted' => 'Accepted', 'hold' => 'On hold', 'rejected' => 'Rejected'][$g]; ?></span>
                                            <?php if ($g === 'accepted' && trim((string)$r['approvedby']) !== ''): ?><div class="meta">by <?php echo $h($r['approvedby']); ?></div><?php endif; ?>
                                        </td>
                                        <td><?php echo trim((string)$r['uinumber']) !== '' ? '<span class="meta">' . $h($r['uitype']) . '</span><br>' . $h($r['uinumber']) : '<span class="meta">—</span>'; ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php else: ?>
                    <div class="dn-empty"><i class="bi bi-inbox"></i>No archived donations found for <?php echo $h($label); ?><?php echo $q !== '' ? ' matching “' . $h($q) . '”' : ''; ?>.</div>
                <?php endif; ?>
            </div>
        </section>
    </main>

    <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/js/bootstrap.bundle.min.js" integrity="sha384-kenU1KFdBIe4zVF0s0G1M5b4hcpxyD9F7jL+jjXkk+Q2h455rYXK/7HAuoJl+0I4" crossorigin="anonymous"></script>
    <script src="../assets_new/js/main.js"></script>
    <script>
        (function () {
            'use strict';
            document.querySelectorAll('.dn-year').forEach((b) => b.addEventListener('click', () => { document.getElementById('get_id').value = b.dataset.fy; }));
            let filter = '', dt = null;
            if (window.jQuery && $.fn.DataTable && document.querySelector('#table-id tbody tr')) {
                $.fn.dataTable.ext.search.push((settings, row, i) => !filter || settings.aoData[i].nTr.dataset.group === filter);
                dt = $('#table-id').DataTable({ order: [], pageLength: 25, language: { search: '', searchPlaceholder: 'Filter this list…' } });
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
