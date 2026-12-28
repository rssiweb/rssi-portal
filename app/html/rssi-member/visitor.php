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

date_default_timezone_set('Asia/Kolkata');
$today = date("Y-m-d");
$isAdmin = ($role == "Admin");

// Handle POST form submissions (Admin review)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['form-type'] ?? '') === 'visitreviewform') {
    header('Content-Type: text/plain');
    if (!$isAdmin) {
        http_response_code(403);
        echo "Only Admin can update a visit.";
        exit;
    }
    $newStatus = $_POST['visitstatus'] ?? '';
    // "Visited" is set only by the OTP check at the centre desk (Verify visit)
    if (!in_array($newStatus, ['Approved', 'Rejected', 'Duplicate entry'], true)) {
        http_response_code(422);
        echo "Please choose Approved, Rejected or Duplicate entry. Visited is set by the OTP check at the centre desk.";
        exit;
    }
    $result = pg_query_params($con, "UPDATE visitor_visitdata SET
                        visitbranch = $1, visitstartdatetime = $2, visitenddate = $3, visitstatus = $4, remarks = $5,
                        visitstatusupdatedby = $6, visitstatusupdatedon = NOW()
                    WHERE visitid = $7 AND COALESCE(visitstatus, '') NOT IN ('Visited', 'Rejected')",
        [$_POST['visitbranch'] ?? '', $_POST['visitstartdatetime'] ?? '', $_POST['visitenddate'] ?? '', $newStatus,
         $_POST['hrremarks'] ?? '', $associatenumber, $_POST['visitid'] ?? '']);
    if ($result && pg_affected_rows($result) === 1) {
        echo "success";
    } else {
        http_response_code(500);
        echo "Could not update the record.";
    }
    exit;
}

// Retrieve form parameters
$visitid = isset($_GET['visitid']) ? trim($_GET['visitid']) : '';
$contact = isset($_GET['contact']) ? trim($_GET['contact']) : '';
$date_from = isset($_GET['date_from']) ? trim($_GET['date_from']) : '';
$date_to = isset($_GET['date_to']) ? trim($_GET['date_to']) : '';

// If visitid or contact is provided, ignore date filters
if ($visitid !== '' || $contact !== '') {
    $date_from = '';
    $date_to = '';
} else {
    if ($date_from === '') $date_from = date('Y-m-d');
    if ($date_to === '') $date_to = date('Y-m-d', strtotime('+1 month'));
}
$validDate = fn($d) => (bool)preg_match('/^\d{4}-\d{2}-\d{2}$/', $d);

$where = [];
$params = [];
if ($visitid !== '') { $params[] = $visitid; $where[] = "vd.visitid = $" . count($params); }
if ($contact !== '') { $params[] = $contact; $where[] = "ud.tel = $" . count($params); }
if ($date_from !== '' && $validDate($date_from)) { $params[] = $date_from; $where[] = "COALESCE(vd.visitenddate, vd.visitstartdatetime::date) >= $" . count($params) . "::date"; }   // visits still running on/after this date
if ($date_to !== '' && $validDate($date_to)) { $params[] = $date_to; $where[] = "vd.visitstartdatetime < $" . count($params) . "::date + 1"; }

$resultArr = [];
if ($where) {
    $query = "SELECT ud.*, vd.*
              FROM visitor_userdata AS ud
              JOIN visitor_visitdata AS vd ON ud.tel = vd.tel
              WHERE " . implode(' AND ', $where) . "
              ORDER BY vd.timestamp DESC";
    $result = pg_query_params($con, $query, $params);
    if (!$result) {
        echo "An error occurred.\n";
        exit;
    }
    $resultArr = pg_fetch_all($result) ?: [];
}

// Centre Incharge's number, else Chief Human Resources Officer (one query)
$pr = pg_query($con, "SELECT phone FROM rssimyaccount_members
                      WHERE position IN ('Centre Incharge', 'Chief Human Resources Officer') AND filterstatus = 'Active'
                      ORDER BY (position = 'Centre Incharge') DESC LIMIT 1");
$phoneNumber = ($pr && pg_num_rows($pr) > 0) ? pg_fetch_result($pr, 0, 0) : null;

if (!function_exists('processImageUrl') && is_file(__DIR__ . '/../image_functions.php')) include_once __DIR__ . '/../image_functions.php';
$h = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
/** Drive file id from a Drive link (for the preview iframe) */
$driveId = function ($url) {
    if (empty($url)) return '';
    if (preg_match('~/d/([A-Za-z0-9_-]+)~', $url, $m)) return $m[1];
    if (preg_match('~[?&]id=([A-Za-z0-9_-]+)~', $url, $m)) return $m[1];
    return '';
};
$thumb = fn($url) => empty($url) ? '' : (function_exists('processImageUrl') ? processImageUrl($url) : $url);
/** Visit can be verified at the desk today */
$canVerify = fn($v) => $v['visitstatus'] === 'Approved' && !empty($v['email'])
    && substr((string)$v['visitstartdatetime'], 0, 10) <= date('Y-m-d') && (string)$v['visitenddate'] >= date('Y-m-d');

/** Where a visit stands, for the tabs */
$visitState = function ($v) use ($today) {
    $st = (string)$v['visitstatus'];
    $from = substr((string)$v['visitstartdatetime'], 0, 10); $to = (string)$v['visitenddate'];
    if ($st === 'Visited') return 'visited';
    if ($st === 'Rejected') return 'rejected';
    if ($to !== '' && $to < $today) return 'expired';
    if ($st === '') return 'review';
    if ($st === 'Approved') return ($from <= $today && $to >= $today) ? 'today' : 'upcoming';
    return 'other';
};

// Data for the details / review modals (documents are loaded only when a modal is opened)
$clientData = [];
foreach ($resultArr as $v) {
    $clientData[$v['visitid']] = [
        'visitid' => $v['visitid'], 'fullname' => $v['fullname'], 'tel' => $v['tel'], 'email' => $v['email'],
        'visitpurpose' => $v['visitpurpose'], 'other_reason' => $v['other_reason'], 'mentoremail' => $v['mentoremail'],
        'enrollmentnumber' => $v['enrollmentnumber'], 'institutename' => $v['institutename'],
        'additional_services' => $v['additional_services'],
        'photo' => $driveId($v['photo']), 'instituteid' => $driveId($v['instituteid']), 'nationalid' => $driveId($v['nationalid']),
        'visitbranch' => $v['visitbranch'], 'visitstartdatetime' => $v['visitstartdatetime'], 'visitenddate' => $v['visitenddate'],
        'visitstatus' => $v['visitstatus'], 'remarks' => $v['remarks'],
        'visitstatusupdatedby' => $v['visitstatusupdatedby'], 'visitstatusupdatedon' => $v['visitstatusupdatedon'],
        'start_label' => date("d/m/Y h:i A", strtotime($v['visitstartdatetime'])),
        'verified_by' => $v['visit_verified_by'] ?? null, 'verified_on' => !empty($v['visit_verified_on']) ? date('d/m/Y h:i A', strtotime($v['visit_verified_on'])) : null,
        'end_label' => date("d/m/Y", strtotime($v['visitenddate'])),
        'state' => $visitState($v),
    ];
}

// Ready-made WhatsApp messages (same text as before)
$wa = function ($v) use ($phoneNumber) {
    $start = date("d/m/Y h:i A", strtotime($v['visitstartdatetime']));
    $end = date("d/m/Y", strtotime($v['visitenddate']));
    $purpose = $v['visitpurpose'] . ($v['other_reason'] ? ' - ' . $v['other_reason'] : '');
    $out = [];
    $link = fn($to, $text) => 'https://api.whatsapp.com/send?phone=91' . rawurlencode((string)$to) . '&text=' . rawurlencode($text);
    if (!$v['tel'] || !$v['visitstatus']) return $out;
    if ($v['visitstatus'] === 'Approved') {
        $out[] = ['Send WhatsApp to visitor', 'bi-whatsapp', $link($v['tel'], "Dear {$v['fullname']},\n\nYour visit request has been approved. Visit Id: *{$v['visitid']}*\n\nYou are all set to visit RSSI Learning Centre, Lucknow. This pass is valid for the period from $start to $end. Upon arrival at the Learning Centre, the centre in-charge will take you through visitor guidelines.\n\n*General guidelines:*\n\n✔ Please declare your identity at the security check and submit if you have prohibited items.\n✔ Please note that no weapons, flammable liquids, or gases are allowed inside the center premises.\n✔ If you wish to donate or contribute anything to the beneficiaries, please inform in advance by email to info@rssi.in. Under no circumstances are any loose food items allowed to be distributed. For any packaged food, please check the batch and expiry date properly.\n✔ Do not donate cash directly to anyone at the centre. Kindly follow the donation process, for more details please visit the donation portal https://www.rssi.in/donation-portal\n\nWe look forward to meeting you.\n\n-- RSSI NGO")];
        if ($phoneNumber) $out[] = ['Notify centre', 'bi-bell', $link($phoneNumber, "Dear Centre In-charge,\n\nA visit to RSSI Learning Centre, Lucknow has been scheduled. Please refer to the details below.\n\nVisit ID - *{$v['visitid']}*\nDate - $start to $end.\nPurpose of visit - $purpose\n\nPlease inform the students and concerned class teachers accordingly. During this period all the students and teachers should be present in the centre and the centre should be functional as per schedule including academic activities.\n\nTo check visitor details, please click here https://login.rssi.in/rssi-member/visitor.php?visitid={$v['visitid']}\n\n-- RSSI NGO\n\n**This is a system generated message.")];
    } elseif ($v['visitstatus'] === 'Rejected') {
        $out[] = ['Send WhatsApp to visitor', 'bi-whatsapp', $link($v['tel'], "Dear {$v['fullname']},\n\nYour visit request ({$v['visitid']}) has been REJECTED in the system due to the following reason(s). \n\n{$v['remarks']}\n\n-- RSSI\n\n**This is a system generated message.")];
    } elseif ($v['visitstatus'] === 'Visited') {
        $out[] = ['Send WhatsApp to visitor', 'bi-whatsapp', $link($v['tel'], "Dear {$v['fullname']} ({$v['visitid']}),\n\nThank you for visiting RSSI Offline Centre, Lucknow. Hope you have a great time with the kids.\n\nAlso, we would love to hear your feedback, please rate us and share your experience here - https://g.page/r/CQkWqmErGMS7EAg/review\n\nHope to see you again.\n\n-- Team RSSI")];
    }
    return $out;
};
$mailTemplate = ['Approved' => 'visitapprove', 'Rejected' => 'visitreject', 'Visited' => 'visited'];

$STATES = [
    'review' => ['To review', 'wait'], 'today' => ['Visiting today', 'info'], 'upcoming' => ['Approved, upcoming', 'ok'],
    'visited' => ['Visited', 'ok'], 'rejected' => ['Rejected', 'bad'], 'expired' => ['Expired', 'muted'], 'other' => ['Other', 'muted'],
];
$counts = array_fill_keys(array_keys($STATES), 0);
foreach ($clientData as $c) $counts[$c['state']]++;
$searching = $visitid !== '' || $contact !== '';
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
        .vs-box { background: #fff; border: 1px solid var(--rm-line); border-radius: var(--rm-radius); }
        .vs-filter { display: flex; flex-wrap: wrap; gap: 10px; align-items: end; padding: 14px 16px; }
        .vs-filter .form-label { font-size: .74rem; font-weight: 600; color: var(--rm-sub); margin-bottom: 3px; }
        .vs-tabs { display: flex; gap: 4px; border-bottom: 1px solid var(--rm-line); padding: 0 12px; overflow-x: auto; }
        .vs-tabs button { background: none; border: 0; padding: 11px 12px; color: var(--rm-sub); border-bottom: 2px solid transparent; white-space: nowrap; font-weight: 600; font-size: .88rem; }
        .vs-tabs button.on { color: var(--rm-brand); border-color: var(--rm-brand); }
        .vs-tabs .cnt { display: inline-block; min-width: 20px; padding: 0 6px; border-radius: 999px; background: #eef1f5; font-size: .72rem; margin-left: 4px; }
        .vs-tabs button.on .cnt { background: var(--rm-brand-soft); }
        .vs-list { padding: 8px 12px 12px; }
        .vs-row { display: grid; grid-template-columns: 56px minmax(0, 1.5fr) minmax(0, 1.2fr) minmax(0, 1fr) auto; gap: 14px; align-items: center; padding: 12px 6px; border-bottom: 1px solid #eef1f5; }
        .vs-row:last-child { border-bottom: 0; }
        @media (max-width: 900px) { .vs-row { grid-template-columns: 48px 1fr; } .vs-row > .vs-c3, .vs-row > .vs-c4 { grid-column: 2; } .vs-row > .vs-act { grid-column: 1 / -1; justify-content: flex-start; } }
        .vs-ph { width: 52px; height: 52px; border-radius: 12px; background: var(--rm-brand-soft); color: var(--rm-brand); display: flex; align-items: center; justify-content: center; font-weight: 700; font-size: 1.1rem; overflow: hidden; position: relative; cursor: pointer; }
        .vs-ph img { position: absolute; inset: 0; width: 100%; height: 100%; object-fit: cover; }
        .vs-sub { font-size: .79rem; color: var(--rm-sub); }
        .vs-act { display: flex; gap: 6px; justify-content: flex-end; flex-wrap: wrap; }
        #vPanel { width: 620px; max-width: 100%; }
        .vp-grid { display: grid; grid-template-columns: 140px 1fr; gap: 6px 12px; font-size: .88rem; }
        .vp-grid dt { color: var(--rm-sub); font-weight: 600; font-size: .78rem; padding-top: 2px; }
        .vp-grid dd { margin: 0; word-break: break-word; }
        .vp-docs { display: grid; grid-template-columns: repeat(3, 1fr); gap: 10px; }
        .vp-doc { border: 1px solid var(--rm-line); border-radius: 10px; overflow: hidden; }
        .vp-doc .t { font-size: .74rem; font-weight: 600; color: var(--rm-sub); padding: 6px 8px; border-bottom: 1px solid var(--rm-line); }
        .vp-doc iframe { width: 100%; height: 180px; border: 0; display: block; }
        .vp-doc.big { grid-column: 1 / -1; } .vp-doc.big iframe { height: 420px; }
        .vp-sec { font-size: .74rem; text-transform: uppercase; letter-spacing: .05em; color: var(--rm-sub); font-weight: 700; margin: 18px 0 8px; }
        .v-steps { padding-left: 1.2rem; color: #4b5675; font-size: 14px; }
        .v-steps li { margin-bottom: .3rem; }
        .v-code { letter-spacing: .6em; font-weight: 700; font-family: ui-monospace, Menlo, Consolas, monospace; }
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
            <?php if (!$phoneNumber): ?>
                <div class="alert alert-warning alert-dismissible fade show"><i class="bi bi-exclamation-triangle"></i> No active Centre Incharge or Chief HR Officer contact found, so "Notify centre" is not available.<button type="button" class="btn-close" data-bs-dismiss="alert"></button></div>
            <?php endif; ?>

            <div class="rm-stats mb-3">
                <div class="rm-stat <?= $counts['review'] ? 'hl' : '' ?>"><div class="k">To review</div><div class="v"><?= $counts['review'] ?></div><div class="n">new requests waiting</div></div>
                <div class="rm-stat"><div class="k">Visiting today</div><div class="v"><?= $counts['today'] ?></div><div class="n">approved, verify at the desk</div></div>
                <div class="rm-stat"><div class="k">Upcoming</div><div class="v"><?= $counts['upcoming'] ?></div><div class="n">approved, later dates</div></div>
                <div class="rm-stat"><div class="k">Visited</div><div class="v"><?= $counts['visited'] ?></div><div class="n">checked in with OTP</div></div>
            </div>

            <div class="vs-box">
                <form method="get" class="vs-filter border-bottom" autocomplete="off">
                    <div><label class="form-label" for="f_visitid">Visit ID</label><input id="f_visitid" name="visitid" class="form-control form-control-sm" style="width:150px" value="<?= $h($visitid) ?>" placeholder="e.g. RSV…"></div>
                    <div><label class="form-label" for="f_contact">Phone</label><input id="f_contact" name="contact" class="form-control form-control-sm" style="width:150px" value="<?= $h($contact) ?>" inputmode="numeric" placeholder="10 digits"></div>
                    <div><label class="form-label" for="f_from">From</label><input type="date" id="f_from" name="date_from" class="form-control form-control-sm" value="<?= $h($date_from) ?>"></div>
                    <div><label class="form-label" for="f_to">To</label><input type="date" id="f_to" name="date_to" class="form-control form-control-sm" value="<?= $h($date_to) ?>"></div>
                    <button class="btn btn-sm btn-primary"><i class="bi bi-search"></i> Search</button>
                    <?php if ($searching || isset($_GET['date_from'])): ?><a class="btn btn-sm btn-light" href="visitor.php">Reset</a><?php endif; ?>
                    <div class="ms-auto d-flex gap-2 align-items-end">
                        <div class="input-group input-group-sm" style="width:220px"><span class="input-group-text bg-white"><i class="bi bi-funnel"></i></span><input type="search" id="q" class="form-control" placeholder="Filter this list"></div>
                        <a href="https://rssi.in/visit-us" target="_blank" rel="noopener" class="btn btn-sm btn-light"><i class="bi bi-plus-lg"></i> New registration</a>
                    </div>
                    <div class="w-100 vs-sub"><?= $searching ? 'Showing the visit(s) for your Visit ID / phone, any date.' : 'Showing visits running between ' . $h(date('d M Y', strtotime($date_from))) . ' and ' . $h(date('d M Y', strtotime($date_to))) . '. Search by Visit ID or phone to look at any date.' ?></div>
                </form>

                <div class="vs-tabs" id="tabs">
                    <button type="button" data-t="all" class="on">All<span class="cnt"><?= count($clientData) ?></span></button>
                    <?php foreach ($STATES as $k => [$label]): if (!$counts[$k] && in_array($k, ['other'], true)) continue; ?>
                        <button type="button" data-t="<?= $k ?>"><?= $label ?><span class="cnt"><?= $counts[$k] ?></span></button>
                    <?php endforeach; ?>
                </div>

                <div class="vs-list" id="list">
                    <?php if (!$resultArr): ?>
                        <div class="rm-empty py-5"><i class="bi bi-door-open"></i><?= $searching ? 'No visit found for this Visit ID / phone.' : 'No visits in these dates.' ?></div>
                    <?php endif; ?>
                    <?php foreach ($resultArr as $v): $c = $clientData[$v['visitid']]; [$sl, $sc] = $STATES[$c['state']]; $acts = $isAdmin ? $wa($v) : []; ?>
                        <div class="vs-row" data-t="<?= $c['state'] ?>" data-q="<?= $h(strtolower($v['visitid'] . ' ' . $v['fullname'] . ' ' . $v['tel'] . ' ' . $v['email'] . ' ' . $v['visitpurpose'] . ' ' . $v['institutename'])) ?>">
                            <div class="vs-ph" onclick="openPanel('<?= $h($v['visitid']) ?>')" title="Open details"><?= $h(mb_strtoupper(mb_substr(trim((string)$v['fullname']), 0, 1))) ?><?php if (!empty($v['photo'])): ?><img src="<?= $h($thumb($v['photo'])) ?>" alt="" loading="lazy" decoding="async" onerror="this.remove()"><?php endif; ?></div>
                            <div class="vs-c2"><a href="javascript:void(0)" onclick="openPanel('<?= $h($v['visitid']) ?>')" class="fw-bold text-decoration-none text-reset"><?= $h($v['fullname']) ?></a>
                                <div class="vs-sub"><?= $h($v['tel']) ?><?= $v['email'] ? ' · ' . $h($v['email']) : '' ?></div>
                                <div class="vs-sub">#<?= $h($v['visitid']) ?><?= $v['institutename'] ? ' · ' . $h($v['institutename']) : '' ?></div></div>
                            <div class="vs-c3"><div><?= $h($v['visitpurpose']) ?><?= $v['other_reason'] ? ' – ' . $h($v['other_reason']) : '' ?></div><div class="vs-sub"><?= $h($v['visitbranch']) ?></div></div>
                            <div class="vs-c4"><div style="white-space:nowrap"><?= $h(date('d M, h:i A', strtotime($v['visitstartdatetime']))) ?></div><div class="vs-sub">until <?= $h(date('d M Y', strtotime($v['visitenddate']))) ?></div>
                                <div class="mt-1"><span class="rm-pill <?= $sc ?>"><?= $h($c['state'] === 'other' ? $v['visitstatus'] : $sl) ?></span><?= !empty($v['visit_verified_on']) ? ' <i class="bi bi-patch-check-fill text-success" title="OTP verified"></i>' : '' ?></div></div>
                            <div class="vs-act">
                                <?php if ($canVerify($v)): ?><button type="button" class="btn btn-sm btn-primary" onclick="openVerify('<?= $h($v['visitid']) ?>')"><i class="bi bi-shield-check"></i> Verify visit</button><?php endif; ?>
                                <?php if ($isAdmin && $c['state'] === 'review'): ?><button type="button" class="btn btn-sm btn-primary" onclick="openPanel('<?= $h($v['visitid']) ?>', true)"><i class="bi bi-check2-square"></i> Review</button><?php endif; ?>
                                <button type="button" class="btn btn-sm btn-light" onclick="openPanel('<?= $h($v['visitid']) ?>')">Details</button>
                                <?php if ($acts || ($isAdmin && !empty($v['email']) && isset($mailTemplate[$v['visitstatus'] ?? '']))): ?>
                                    <div class="dropdown"><button class="btn btn-sm btn-light" data-bs-toggle="dropdown" title="Send a message"><i class="bi bi-send"></i></button>
                                        <ul class="dropdown-menu dropdown-menu-end">
                                            <?php foreach ($acts as [$label, $icon, $url]): ?><li><a class="dropdown-item" href="<?= $h($url) ?>" target="_blank" rel="noopener"><i class="bi <?= $icon ?> me-2"></i><?= $h($label) ?></a></li><?php endforeach; ?>
                                            <?php if ($isAdmin && !empty($v['email']) && isset($mailTemplate[$v['visitstatus'] ?? ''])): ?><li><a class="dropdown-item" href="javascript:void(0)" onclick="sendMail('<?= $h($v['visitid']) ?>', this)"><i class="bi bi-envelope-at me-2"></i>Send email</a></li><?php endif; ?>
                                        </ul></div>
                                <?php endif; ?>
                            </div>
                        </div>
                    <?php endforeach; ?>
                    <div class="rm-empty py-4" id="noHit" hidden>Nothing in this tab.</div>
                </div>
            </div>
        </section>
    </main>

    <!-- Details + review side panel (documents load only when opened) -->
    <div class="offcanvas offcanvas-end" tabindex="-1" id="vPanel">
        <div class="offcanvas-header border-bottom">
            <div><h5 class="offcanvas-title mb-0" id="pTitle">Visit</h5><div class="vs-sub" id="pSub"></div></div>
            <button type="button" class="btn-close" data-bs-dismiss="offcanvas"></button>
        </div>
        <div class="offcanvas-body">
            <div class="d-flex gap-2 align-items-center mb-2" id="pState"></div>
            <div class="vp-sec">Visitor</div>
            <dl class="vp-grid">
                <dt>Name</dt><dd data-f="fullname"></dd><dt>Phone</dt><dd data-f="tel"></dd><dt>Email</dt><dd data-f="email"></dd>
                <dt>Institute</dt><dd data-f="institutename"></dd><dt>Enrolment no.</dt><dd data-f="enrollmentnumber"></dd><dt>Mentor email</dt><dd data-f="mentoremail"></dd>
            </dl>
            <div class="vp-sec">Visit</div>
            <dl class="vp-grid">
                <dt>Purpose</dt><dd data-f="purpose"></dd><dt>Extra services</dt><dd data-f="additional_services"></dd><dt>Branch</dt><dd data-f="visitbranch"></dd>
                <dt>From</dt><dd data-f="start_label"></dd><dt>Until</dt><dd data-f="end_label"></dd><dt>HR remarks</dt><dd data-f="remarks"></dd>
                <dt>Updated</dt><dd data-f="updated"></dd><dt>OTP check</dt><dd data-f="verified"></dd>
            </dl>
            <div class="vp-sec">Documents</div>
            <div class="vp-docs" id="pDocs"></div>

            <?php if ($isAdmin): ?>
                <form id="visitreviewform" class="mt-3 p-3 rounded-3" style="background:#f6f8fb" autocomplete="off">
                    <div class="fw-bold mb-2"><i class="bi bi-check2-square"></i> Review this visit</div>
                    <input type="hidden" name="form-type" value="visitreviewform">
                    <input type="hidden" name="visitid" id="visitid">
                    <div class="row g-2">
                        <div class="col-12"><label class="form-label small fw-semibold mb-1" for="visitbranch">Branch *</label>
                            <select class="form-select form-select-sm" id="visitbranch" name="visitbranch" required><option value="" disabled>Select branch</option><option value="Gomti Nagar, Lucknow">Gomti Nagar, Lucknow</option></select></div>
                        <div class="col-7"><label class="form-label small fw-semibold mb-1" for="visitstartdatetime">Starts *</label><input type="datetime-local" class="form-control form-control-sm" id="visitstartdatetime" name="visitstartdatetime" required></div>
                        <div class="col-5"><label class="form-label small fw-semibold mb-1" for="visitenddate">Ends *</label><input type="date" class="form-control form-control-sm" id="visitenddate" name="visitenddate" required></div>
                        <div class="col-12"><label class="form-label small fw-semibold mb-1">Decision *</label>
                            <div class="d-flex gap-2 flex-wrap" id="decide">
                                <input type="radio" class="btn-check" name="visitstatus" id="ds1" value="Approved" required><label class="btn btn-sm btn-outline-success" for="ds1"><i class="bi bi-check2"></i> Approve</label>
                                <input type="radio" class="btn-check" name="visitstatus" id="ds2" value="Rejected"><label class="btn btn-sm btn-outline-danger" for="ds2"><i class="bi bi-x-lg"></i> Reject</label>
                                <input type="radio" class="btn-check" name="visitstatus" id="ds3" value="Duplicate entry"><label class="btn btn-sm btn-outline-secondary" for="ds3">Duplicate entry</label>
                            </div>
                            <div class="vs-sub mt-1">"Visited" is set by the OTP check at the centre desk.</div></div>
                        <div class="col-12"><label class="form-label small fw-semibold mb-1" for="hrremarks">HR remarks *</label><textarea name="hrremarks" id="hrremarks" class="form-control form-control-sm" rows="2" required placeholder="Shown to the visitor if rejected"></textarea></div>
                        <div class="col-12"><button class="btn btn-primary btn-sm w-100" id="visitupdate">Save decision</button></div>
                    </div>
                </form>
                <div class="alert alert-light border mt-3 mb-0 small" id="reviewLocked" hidden></div>
            <?php endif; ?>
        </div>
    </div>

    <!-- Verify visit at the centre desk: email OTP -->
    <div class="modal fade" id="verifyModal" tabindex="-1" aria-labelledby="verifyTitle" aria-hidden="true" data-bs-backdrop="static">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <div class="modal-header">
                    <div><h5 class="modal-title" id="verifyTitle"><i class="bi bi-shield-check text-primary"></i> Verify visit</h5><div class="small text-muted" id="vSub"></div></div>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <ol class="v-steps">
                        <li>Check the visitor's ID and confirm the person matches the photo.</li>
                        <li>Send a one-time code to the visitor's email <strong id="vEmail"></strong>.</li>
                        <li>Ask the visitor to read out the code and enter it below.</li>
                    </ol>
                    <div class="d-flex align-items-center gap-2 mb-3">
                        <button type="button" class="btn btn-outline-primary" id="vSend"><i class="bi bi-envelope-paper"></i> Send OTP to visitor</button>
                        <span class="small text-muted" id="vSendInfo"></span>
                    </div>
                    <label for="vCode" class="form-label">OTP told by the visitor</label>
                    <input type="text" class="form-control form-control-lg text-center v-code" id="vCode" inputmode="numeric" autocomplete="one-time-code" maxlength="6" placeholder="------" disabled>
                    <div class="small mt-2" id="vMsg" role="alert"></div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="button" class="btn btn-success" id="vVerify" disabled><i class="bi bi-check2-circle"></i> Verify and mark visited</button>
                </div>
            </div>
        </div>
    </div>

    <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/js/bootstrap.bundle.min.js"></script>
    <script src="../assets_new/js/main.js"></script>
    <script>
        const visits = <?= json_encode($clientData, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
        const STATES = <?= json_encode($STATES) ?>;
        const IS_ADMIN = <?= $isAdmin ? 'true' : 'false' ?>;
        const vEl = id => document.getElementById(id);

        /* ---------- Tabs + quick filter ---------- */
        (function () {
            const rows = [...document.querySelectorAll('.vs-row')];
            let tab = 'all';
            const first = <?= json_encode($counts['review'] ? 'review' : ($counts['today'] ? 'today' : 'all')) ?>;
            const apply = () => {
                const q = vEl('q').value.trim().toLowerCase(); let n = 0;
                rows.forEach(r => { r.hidden = (tab !== 'all' && r.dataset.t !== tab) || (q && !r.dataset.q.includes(q)); n += !r.hidden; });
                vEl('noHit').hidden = !rows.length || n > 0;
            };
            document.querySelectorAll('#tabs button').forEach(b => b.onclick = () => {
                document.querySelectorAll('#tabs button').forEach(x => x.classList.toggle('on', x === b)); tab = b.dataset.t; apply();
            });
            vEl('q').addEventListener('input', apply);
            if (!<?= $searching ? 'true' : 'false' ?>) { const b = document.querySelector(`#tabs button[data-t="${first}"]`); if (b) b.click(); }
        })();

        /* ---------- Details panel ---------- */
        const panel = new bootstrap.Offcanvas('#vPanel');
        function openPanel(id, review) {
            const v = visits[id]; if (!v) return;
            const [sl, sc] = STATES[v.state] || ['', 'muted'];
            vEl('pTitle').textContent = v.fullname || 'Visit';
            vEl('pSub').textContent = 'Visit ID ' + v.visitid;
            vEl('pState').innerHTML = `<span class="rm-pill ${sc}">${esc(v.state === 'other' ? v.visitstatus : sl)}</span>`;
            const f = {
                ...v, purpose: (v.visitpurpose || '') + (v.other_reason ? ' – ' + v.other_reason : ''), additional_services: v.additional_services || 'None',
                updated: v.visitstatusupdatedby ? v.visitstatusupdatedby + (v.visitstatusupdatedon ? ' · ' + v.visitstatusupdatedon.slice(0, 16) : '') : '–',
                verified: v.verified_on ? '✓ ' + (v.verified_by || '') + ' · ' + v.verified_on : 'Not yet'
            };
            document.querySelectorAll('#vPanel [data-f]').forEach(el => el.textContent = f[el.dataset.f] || '–');
            const docs = [['photo', 'Photo'], ['instituteid', 'Institute ID'], ['nationalid', 'ID proof']].filter(([k]) => v[k]);
            vEl('pDocs').innerHTML = docs.length ? docs.map(([k, t]) => `<div class="vp-doc" data-k="${k}"><div class="t d-flex justify-content-between">${t}<a href="https://drive.google.com/file/d/${encodeURIComponent(v[k])}/view" target="_blank" rel="noopener" title="Open full size"><i class="bi bi-arrows-fullscreen"></i></a></div><iframe src="https://drive.google.com/file/d/${encodeURIComponent(v[k])}/preview" loading="lazy" allow="autoplay"></iframe></div>`).join('') : '<div class="vs-sub">No documents uploaded.</div>';
            if (IS_ADMIN) {
                const done = v.visitstatus === 'Visited' || v.visitstatus === 'Rejected';
                vEl('visitreviewform').hidden = done;
                vEl('reviewLocked').hidden = !done;
                vEl('reviewLocked').textContent = done ? 'This visit is ' + v.visitstatus.toLowerCase() + ', so it can no longer be changed.' : '';
                vEl('visitid').value = v.visitid;
                vEl('visitbranch').value = v.visitbranch || 'Gomti Nagar, Lucknow';
                vEl('visitstartdatetime').value = v.visitstartdatetime ? v.visitstartdatetime.replace(' ', 'T').slice(0, 16) : '';
                vEl('visitenddate').value = v.visitenddate || '';
                document.querySelectorAll('#decide input').forEach(i => i.checked = i.value === v.visitstatus);
                vEl('hrremarks').value = v.remarks || '';
            }
            panel.show();
            if (review && IS_ADMIN) setTimeout(() => vEl('visitreviewform').scrollIntoView({ behavior: 'smooth' }), 350);
        }
        vEl('vPanel').addEventListener('hidden.bs.offcanvas', () => vEl('pDocs').innerHTML = '');
        const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));

        /* ---------- Verify visit with an email OTP (unchanged flow) ---------- */
        let vId = null, vTimer = null;
        function vMsg(text, ok) { const m = vEl('vMsg'); m.textContent = text || ''; m.className = 'small mt-2 ' + (ok ? 'text-success' : 'text-danger'); }
        async function vPost(data) {
            const res = await fetch('visit_otp.php', { method: 'POST', body: new URLSearchParams(data), headers: { 'X-Requested-With': 'fetch' } });
            return res.json().catch(() => ({ success: false, message: 'Unexpected response from the server.' }));
        }
        function openVerify(id) {
            const v = visits[id]; if (!v) return;
            vId = id;
            vEl('vSub').textContent = v.fullname + ' · Visit ID ' + v.visitid;
            vEl('vEmail').textContent = v.email ? v.email.replace(/^(.{2})[^@]*(@.*)$/, '$1•••$2') : '';
            vEl('vCode').value = ''; vEl('vCode').disabled = true; vEl('vVerify').disabled = true;
            vEl('vSend').disabled = false; vEl('vSend').innerHTML = '<i class="bi bi-envelope-paper"></i> Send OTP to visitor';
            vEl('vSendInfo').textContent = ''; vMsg('');
            clearInterval(vTimer);
            bootstrap.Modal.getOrCreateInstance(vEl('verifyModal')).show();
        }
        vEl('vSend').addEventListener('click', async () => {
            const b = vEl('vSend');
            b.disabled = true; b.innerHTML = '<span class="spinner-border spinner-border-sm"></span> Sending...'; vMsg('');
            const d = await vPost({ action: 'send', visitid: vId });
            if (!d.success) { vMsg(d.message); b.disabled = false; b.innerHTML = '<i class="bi bi-envelope-paper"></i> Send OTP to visitor'; if (d.wait) startWait(d.wait); return; }
            vMsg(d.message, true); vEl('vCode').disabled = false; vEl('vCode').focus(); startWait(d.wait || 60);
        });
        function startWait(sec) {
            const b = vEl('vSend'); let left = sec;
            b.disabled = true; clearInterval(vTimer);
            const tick = () => {
                if (left <= 0) { clearInterval(vTimer); b.disabled = false; b.innerHTML = '<i class="bi bi-arrow-repeat"></i> Resend OTP'; vEl('vSendInfo').textContent = ''; return; }
                b.innerHTML = '<i class="bi bi-envelope-check"></i> OTP sent'; vEl('vSendInfo').textContent = 'Resend in ' + left-- + 's';
            };
            tick(); vTimer = setInterval(tick, 1000);
        }
        vEl('vCode').addEventListener('input', e => { e.target.value = e.target.value.replace(/\D/g, '').slice(0, 6); vEl('vVerify').disabled = e.target.value.length !== 6; vMsg(''); });
        vEl('vCode').addEventListener('keydown', e => { if (e.key === 'Enter' && !vEl('vVerify').disabled) vEl('vVerify').click(); });
        vEl('vVerify').addEventListener('click', async () => {
            const b = vEl('vVerify'), old = b.innerHTML;
            b.disabled = true; b.innerHTML = '<span class="spinner-border spinner-border-sm"></span> Verifying...';
            const d = await vPost({ action: 'verify', visitid: vId, otp: vEl('vCode').value });
            if (d.success) { vMsg(d.message, true); b.innerHTML = '<i class="bi bi-check2-all"></i> Verified'; setTimeout(() => location.reload(), 1200); return; }
            vMsg(d.message); b.innerHTML = old; b.disabled = false;
            if (d.locked) { vEl('vCode').value = ''; b.disabled = true; }
        });
        vEl('verifyModal').addEventListener('hidden.bs.modal', () => clearInterval(vTimer));

        <?php if ($isAdmin): ?>
        /* ---------- Admin: save decision ---------- */
        vEl('visitreviewform').addEventListener('submit', e => {
            e.preventDefault();
            const fd = new FormData(e.target);
            if (fd.get('visitstatus') === 'Rejected' && !confirm('Reject this visit? It cannot be changed afterwards.')) return;
            const b = vEl('visitupdate'); b.disabled = true; b.innerHTML = '<span class="spinner-border spinner-border-sm"></span> Saving…';
            fetch(window.location.pathname, { method: 'POST', body: fd })
                .then(r => r.text())
                .then(t => { if (t.trim() === 'success') { location.reload(); } else { alert(t || 'Could not save. Please try again.'); b.disabled = false; b.textContent = 'Save decision'; } })
                .catch(() => { alert('Could not save. Please try again.'); b.disabled = false; b.textContent = 'Save decision'; });
        });

        /* ---------- Admin: email the visitor (same templates as before) ---------- */
        const TPL = <?= json_encode($mailTemplate) ?>;
        function sendMail(id, a) {
            const v = visits[id]; if (!v || !TPL[v.visitstatus]) return;
            const fd = new FormData();
            fd.append('template', TPL[v.visitstatus]);
            fd.append('data[visitid]', v.visitid); fd.append('data[fullname]', v.fullname || '');
            fd.append('data[visitstartdatetime]', v.start_label); fd.append('data[visitenddate]', v.end_label);
            fd.append('data[visitstatus]', (v.visitstatus || '').toUpperCase()); fd.append('data[remarks]', v.remarks || '');
            fd.append('email', v.email);
            a.classList.add('disabled');
            fetch('mailer.php', { method: 'POST', body: fd })
                .then(() => alert('Email sent to ' + v.email))
                .catch(() => alert('Could not send the email. Please try again.'))
                .finally(() => a.classList.remove('disabled'));
        }
        <?php endif; ?>

        <?php if ($visitid !== '' && count($resultArr) === 1): ?>openPanel(<?= json_encode($resultArr[0]['visitid']) ?>);<?php endif; ?>
    </script>
</body>

</html>
