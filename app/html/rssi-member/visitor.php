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
if ($date_from !== '' && $validDate($date_from)) { $params[] = $date_from; $where[] = "vd.visitstartdatetime >= $" . count($params) . "::date"; }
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
    ];
}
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

    <!-- Favicons -->
    <link href="../img/favicon.ico" rel="icon">
    <!-- Vendor CSS Files -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/css/bootstrap.min.css" rel="stylesheet"
        integrity="sha384-rbsA2VBKQhggwzxH7pPCaAqO46MgnOM80zW1RWuH61DGLwZJEdK2Kadq2F9CUG65" crossorigin="anonymous">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">

    <!-- Template Main CSS File -->
    <link href="../assets_new/css/style.css?v=1.1.0" rel="stylesheet">

    <script src="https://cdn.jsdelivr.net/gh/manucaralmo/GlowCookies@3.0.1/src/glowCookies.min.js"></script>
    <!-- Glow Cookies v3.0.1 -->
    <script>
        glowCookies.start('en', {
            analytics: 'G-S25QWTFJ2S',
            //facebookPixel: '',
            policyLink: 'https://www.rssi.in/disvisiter'
        });
    </script>
    <script src="https://code.jquery.com/jquery-3.7.1.min.js"></script>
    <style>
        .col2 {
            display: inline-block;
            vertical-align: top;
        }

        .help {
            display: block;
        }
    </style>
</head>

<body>
<body>
    <?php include 'includes/header.php'; ?>
    <?php include 'inactive_session_expire_check.php'; ?>

    <main id="main" class="main">

        <div class="pagetitle">
            <h1><?php echo getPageTitle(); ?></h1>
            <?php echo generateDynamicBreadcrumb(); ?>
        </div>

        <section class="section dashboard">
            <div class="row">
                <div class="col-12">
                    <div class="card">
                        <div class="card-body">
                            <br>
                            <?php if (!$phoneNumber) { ?>
                                <div class="alert alert-warning alert-dismissible fade show" role="alert">
                                    <i class="bi bi-exclamation-triangle-fill"></i> No active Centre Incharge or Chief HR Officer contact found.
                                    <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
                                </div>
                            <?php } ?>
                            <div class="text-end">
                                Record count: <?php echo count($resultArr) ?>
                            </div>
                            <form id="myform" action="" method="GET">
                                Customize your search by selecting any combination of filters to retrieve the data.<br><br>
                                <div class="form-group" style="display: inline-block;">
                                    <div class="col2">
                                        <input name="visitid" class="form-control" style="width: max-content; display: inline-block;" placeholder="Visit ID" value="<?= $h($visitid) ?>">
                                        <small class="form-text text-muted help">Visit ID</small>
                                    </div>
                                    <div class="col2">
                                        <input name="contact" class="form-control" style="width: max-content; display: inline-block;" placeholder="Contact" value="<?= $h($contact) ?>">
                                        <small class="form-text text-muted help">Contact</small>
                                    </div>
                                    <div class="col2">
                                        <input type="date" name="date_from" class="form-control" style="width: max-content; display: inline-block;" value="<?= $h($date_from) ?>">
                                        <small class="form-text text-muted help">Date From</small>
                                    </div>
                                    <div class="col2">
                                        <input type="date" name="date_to" class="form-control" style="width: max-content; display: inline-block;" value="<?= $h($date_to) ?>">
                                        <small class="form-text text-muted help">Date To</small>
                                    </div>
                                </div>
                                <div class="col2 left" style="display: inline-block;">
                                    <button type="submit" name="search_by_id" id="search_by_id" class="btn btn-success btn-sm" style="outline: none;">
                                        <i class="bi bi-search"></i>&nbsp;Search
                                    </button>&nbsp;
                                    <a href="https://rssi.in/visit-us" target="_blank" class="btn btn-warning btn-sm" role="button">
                                        <i class="bi bi-plus-lg"></i>&nbsp;Registration
                                    </a>
                                </div>
                            </form>
                            <br>
                            <div class="table-responsive">
                                <table class="table align-middle">
                                    <thead>
                                        <tr>
                                            <th scope="col">Visit ID</th>
                                            <th scope="col">Visitor details</th>
                                            <th scope="col">Visit date from</th>
                                            <th scope="col">Visit date to</th>
                                            <th scope="col">Photo</th>
                                            <th scope="col">Purpose of visit</th>
                                            <th scope="col">Branch name</th>
                                            <th scope="col">HR remarks</th>
                                            <th scope="col"></th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php if (count($resultArr) > 0) { ?>
                                            <?php foreach ($resultArr as $array) { ?>
                                                <tr>
                                                    <td><?= $h($array['visitid']) ?></td>
                                                    <td><?= $h($array['fullname']) ?><br><?= $h($array['tel']) ?><br><?= $h($array['email']) ?></td>
                                                    <td><?= date("d/m/Y h:i A", strtotime($array['visitstartdatetime'])) ?></td>
                                                    <td><?= date("d/m/Y", strtotime($array['visitenddate'])) ?></td>
                                                    <td>
                                                        <?php if (!empty($array['photo'])): ?>
                                                            <a href="javascript:void(0)" onclick="openVisitDetails('<?= $h($array['visitid']) ?>')" title="View details">
                                                                <img src="<?= $h($thumb($array['photo'])) ?>" alt="" loading="lazy" decoding="async" class="visitor-thumb" onerror="this.replaceWith(Object.assign(document.createElement('i'),{className:'bi bi-person-square text-muted fs-3'}))">
                                                            </a>
                                                        <?php endif; ?>
                                                    </td>
                                                    <td>
                                                        <?= $h($array['visitpurpose']) . ($array['other_reason'] ? ' - ' . $h($array['other_reason']) : '') ?>
                                                        <br>
                                                        <a href="javascript:void(0)" onclick="openVisitDetails('<?= $h($array['visitid']) ?>')" class="text-decoration-none">Details</a>
                                                    </td>
                                                    <td><?= $h($array['visitbranch']) ?></td>
                                                    <td>
                                                        <?php if ($array['visitstatus'] == 'Visited') { ?>
                                                            <p class="badge bg-warning mb-1">visited</p>
                                                            <?php if (!empty($array['visit_verified_on'])): ?>
                                                                <div class="small text-success" title="Verified by <?= $h($array['visit_verified_by']) ?> on <?= $h(date('d/m/Y h:i A', strtotime($array['visit_verified_on']))) ?>"><i class="bi bi-patch-check-fill"></i> OTP verified</div>
                                                            <?php endif; ?>
                                                        <?php } else if ($array['visitstatus'] == 'Rejected') { ?>
                                                            <p class="badge bg-danger">rejected</p>
                                                        <?php } else if ($array['visitenddate'] < $today) { ?>
                                                            <p class="badge bg-secondary">expired</p>
                                                        <?php } else if ($array['visitstatus'] == 'Approved') { ?>
                                                            <p class="badge bg-success">approved</p>
                                                        <?php } else if ($array['visitstatus'] == null) { ?>
                                                            <p class="badge bg-secondary">under review</p>
                                                        <?php } else { ?>
                                                            <p class="badge bg-secondary"><?= $h(strtolower($array['visitstatus'])) ?></p>
                                                        <?php } ?>
                                                        <?php if ($canVerify($array)): ?>
                                                            <div><button type="button" class="btn btn-sm btn-primary mt-1 text-nowrap" onclick="openVerify('<?= $h($array['visitid']) ?>')"><i class="bi bi-shield-check"></i> Verify visit</button></div>
                                                        <?php endif; ?>
                                                    </td>
                                                    <td>
                                                        <div class="dropdown">
                                                            <button class="btn btn-sm btn-link text-secondary dropdown-toggle" type="button" data-bs-toggle="dropdown" aria-expanded="false" style="padding: 0.15rem 0.5rem;">
                                                                <i class="bi bi-three-dots-vertical"></i>
                                                            </button>
                                                            <ul class="dropdown-menu">
                                                                <li><a class="dropdown-item" href="javascript:void(0)" onclick="openVisitDetails('<?= $h($array['visitid']) ?>')"><i class="bi bi-person-vcard me-2"></i>Visitor details</a></li>
                                                                <?php if ($canVerify($array)): ?>
                                                                    <li><a class="dropdown-item" href="javascript:void(0)" onclick="openVerify('<?= $h($array['visitid']) ?>')"><i class="bi bi-shield-check me-2"></i>Verify visit (OTP)</a></li>
                                                                <?php endif; ?>
                                                                <?php if ($isAdmin): ?>
                                                                    <li><a class="dropdown-item" href="javascript:void(0)" onclick="showDetails('<?= $h($array['visitid']) ?>')"><i class="bi bi-box-arrow-up-right me-2"></i>Update status</a></li>
                                                                <?php endif; ?>
<?php
                                    if ($role == "Admin") {
                                        if ($array['tel'] != null && @$array['visitstatus'] != null) {
                                            if ($array['visitstatus'] == "Approved") {
                                                echo '<li><a class="dropdown-item" href="https://api.whatsapp.com/send?phone=91' . $array['tel'] . '&text=Dear ' . $array['fullname'] . ',%0A%0AYour visit request has been approved. Visit Id: *' . $array['visitid'] . '*%0A%0AYou are all set to visit RSSI Learning Centre, Lucknow. This pass is valid for the period from ' . date("d/m/Y h:i A", strtotime($array['visitstartdatetime'])) . ' to ' . date("d/m/Y", strtotime($array['visitenddate'])) . '. Upon arrival at the Learning Centre, the centre in-charge will take you through visitor guidelines.%0A%0A*General guidelines:*%0A%0A✔ Please declare your identity at the security check and submit if you have prohibited items.%0A✔ Please note that no weapons, flammable liquids, or gases are allowed inside the center premises.%0A✔ If you wish to donate or contribute anything to the beneficiaries, please inform in advance by email to info@rssi.in. Under no circumstances are any loose food items allowed to be distributed. For any packaged food, please check the batch and expiry date properly.%0A✔ Do not donate cash directly to anyone at the centre. Kindly follow the donation process, for more details please visit the donation portal https://www.rssi.in/donation-portal%0A%0AWe look forward to meeting you.%0A%0A-- RSSI NGO" target="_blank"><i class="bi bi-whatsapp me-2"></i>Send WhatsApp</a></li>';

                                                echo '<li><a class="dropdown-item" href="https://api.whatsapp.com/send?phone=91' . $phoneNumber . '&text=Dear Centre In-charge,%0A%0AA visit to RSSI Learning Centre, Lucknow has been scheduled. Please refer to the details below.%0A%0AVisit ID - *' . $array['visitid'] . '*%0ADate - ' . date("d/m/Y h:i A", strtotime($array['visitstartdatetime'])) . ' to ' . date("d/m/Y", strtotime($array['visitenddate'])) . '.%0APurpose of visit - ' . $array['visitpurpose'] . ($array['other_reason'] ? ' - ' . $array['other_reason'] : '') . '%0A%0APlease inform the students and concerned class teachers accordingly. During this period all the students and teachers should be present in the centre and the centre should be functional as per schedule including academic activities.%0A%0ATo check visitor details, please click here https://login.rssi.in/rssi-member/visitor.php?visitid=' . $array['visitid'] . '%0A%0A-- RSSI NGO%0A%0A**This is a system generated message." target="_blank"><i class="bi bi-bell me-2"></i>Notify Centre</a></li>';
                                            } else if ($array['visitstatus'] == "Rejected") {
                                                echo '<li><a class="dropdown-item" href="https://api.whatsapp.com/send?phone=91' . $array['tel'] . '&text=Dear ' . $array['fullname'] . ',%0A%0AYour visit request (' . $array['visitid'] . ') has been REJECTED in the system due to the following reason(s). %0A%0A' . $array['remarks'] . '%0A%0A-- RSSI%0A%0A**This is a system generated message." target="_blank"><i class="bi bi-whatsapp me-2"></i>Send WhatsApp</a></li>';
                                            } else if ($array['visitstatus'] == "Visited") {
                                                echo '<li><a class="dropdown-item" href="https://api.whatsapp.com/send?phone=91' . $array['tel'] . '&text=Dear ' . $array['fullname'] . ' (' . $array['visitid'] . '),%0A%0AThank you for visiting RSSI Offline Centre, Lucknow. Hope you have a great time with the kids.%0A%0AAlso, we would love to hear your feedback, please rate us and share your experience here - https://g.page/r/CQkWqmErGMS7EAg/review%0A%0AHope to see you again.%0A%0A-- Team RSSI" target="_blank"><i class="bi bi-whatsapp me-2"></i>Send WhatsApp</a></li>';
                                            }
                                        }

                                        if (@$array['email'] != null && @$array['visitstatus'] != null) {
                                            echo '<li>
                                                    <form action="#" name="email-form-' . $array['visitid'] . '" method="POST" class="email-form">
                                                        <input type="hidden" name="template" value="';
                                            if (@$array['visitstatus'] == 'Approved') {
                                                echo 'visitapprove';
                                            } else if (@$array['visitstatus'] == 'Rejected') {
                                                echo 'visitreject';
                                            } else if (@$array['visitstatus'] == 'Visited') {
                                                echo 'visited';
                                            }
                                            echo '">
                                                        <input type="hidden" name="data[visitid]" value="' . $array['visitid'] . '">
                                                        <input type="hidden" name="data[fullname]" value="' . $array['fullname'] . '">
                                                        <input type="hidden" name="data[visitstartdatetime]" value="' . date("d/m/Y h:i A", strtotime($array['visitstartdatetime'])) . '">
                                                        <input type="hidden" name="data[visitenddate]" value="' . date("d/m/Y", strtotime($array['visitenddate'])) . '">
                                                        <input type="hidden" name="data[visitstatus]" value="' . @strtoupper($array['visitstatus']) . '">
                                                        <input type="hidden" name="email" value="' . @$array['email'] . '">
                                                        <input type="hidden" name="data[remarks]" value="' . @$array['remarks'] . '">
                                                        <button type="submit" class="dropdown-item"><i class="bi bi-envelope-at me-2"></i>Send Email</button>
                                                    </form>
                                                </li>';
                                        }
                                    }
?>
                                                            </ul>
                                                        </div>
                                                    </td>
                                                </tr>
                                            <?php } ?>
                                        <?php } else if ($visitid === '' && $contact === '' && $date_from === '' && $date_to === '') { ?>
                                            <tr><td colspan="9">Please provide either the Visit ID, Contact, or Visit Date.</td></tr>
                                        <?php } else { ?>
                                            <tr><td colspan="9">No record was found for the selected filter value.</td></tr>
                                        <?php } ?>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </section>

    </main>

    <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>

    <!-- Vendor JS Files -->
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/js/bootstrap.bundle.min.js"
        integrity="sha384-kenU1KFdBIe4zVF0s0G1M5b4hcpxyD9F7jL+jjXkk+Q2h455rYXK/7HAuoJl+0I4"
        crossorigin="anonymous"></script>

    <!-- Template Main JS File -->
    <script src="../assets_new/js/main.js"></script>

    <!-- One shared details modal: documents load only when it is opened -->
    <div class="modal fade" id="visitDetailsModal" tabindex="-1" aria-labelledby="visitDetailsTitle" aria-hidden="true">
        <div class="modal-dialog modal-dialog-scrollable modal-lg">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="visitDetailsTitle">Visit Details</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <div class="row">
                        <div class="col-md-6">
                            <h6 class="fw-bold">Visitor Information</h6>
                            <p><strong>Name:</strong> <span data-f="fullname"></span></p>
                            <p><strong>Phone:</strong> <span data-f="tel"></span></p>
                            <p><strong>Email:</strong> <span data-f="email"></span></p>
                            <div class="mt-3" data-doc="photo"><h6 class="fw-bold">Visitor Photo</h6><div class="doc-slot" data-h="150" data-w="150"></div></div>
                        </div>
                        <div class="col-md-6">
                            <h6 class="fw-bold">Visit Details</h6>
                            <p><strong>Purpose:</strong> <span data-f="visitpurpose"></span></p>
                            <p data-if="other_reason"><strong>Other Reason:</strong> <span data-f="other_reason"></span></p>
                            <p><strong>Mentor Email:</strong> <span data-f="mentoremail"></span></p>
                            <p><strong>Enrollment Number:</strong> <span data-f="enrollmentnumber"></span></p>
                            <p><strong>Institute Name:</strong> <span data-f="institutename"></span></p>
                            <p><strong>Additional Services:</strong> <span data-f="additional_services"></span></p>
                            <p data-if="verified_on" class="text-success"><i class="bi bi-patch-check-fill"></i> Visit verified by OTP: <span data-f="verified_by"></span> on <span data-f="verified_on"></span></p>
                            <div class="mt-3" data-doc="instituteid"><h6 class="fw-bold">Institute ID Card</h6><div class="doc-slot" data-h="300"></div></div>
                            <div class="mt-3" data-doc="nationalid"><h6 class="fw-bold">Identity proof</h6><div class="doc-slot" data-h="300"></div></div>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
                </div>
            </div>
        </div>
    </div>

    <!-- Verify visit at the centre desk: email OTP -->
    <div class="modal fade" id="verifyModal" tabindex="-1" aria-labelledby="verifyTitle" aria-hidden="true" data-bs-backdrop="static">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <div class="modal-header">
                    <div>
                        <h5 class="modal-title" id="verifyTitle"><i class="bi bi-shield-check text-primary"></i> Verify visit</h5>
                        <div class="small text-muted" id="vSub"></div>
                    </div>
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

    <?php if ($isAdmin) { ?>
        <div class="modal fade" id="myModal" tabindex="-1" aria-labelledby="exampleModalLabel" aria-hidden="true">
            <div class="modal-dialog modal-xl">
                <div class="modal-content">
                    <div class="modal-header">
                        <h1 class="modal-title fs-5" id="exampleModalLabel">Visitor Status Control Panel</h1>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body">
                        <div style="width:100%; text-align:right">
                            <p>Visit id: <span class="visitid"></span><br><span class="fullname"></span> | <span class="start_label"></span></p>
                        </div>
                        <form id="visitreviewform" name="visitreviewform" action="" method="POST" class="row g-3">
                            <input type="hidden" name="form-type" value="visitreviewform" readonly>
                            <input type="hidden" name="visitid" id="visitid" value="" readonly>
                            <div class="col-md-3">
                                <select class="form-select" id="visitbranch" name="visitbranch" required>
                                    <option value disabled selected>Select Branch</option>
                                    <option value="Gomti Nagar, Lucknow">Gomti Nagar, Lucknow</option>
                                </select>
                                <small class="form-text text-muted">Which branch do you want to visit?<span style="color:red">*</span></small>
                            </div>
                            <div class="col-md-3">
                                <input type="datetime-local" class="form-control" id="visitstartdatetime" name="visitstartdatetime" required>
                                <small class="form-text text-muted">Visit start date<span style="color:red">*</span></small>
                            </div>
                            <div class="col-md-3">
                                <input type="date" class="form-control" id="visitenddate" name="visitenddate" required>
                                <small class="form-text text-muted">Visit end date<span style="color:red">*</span></small>
                            </div>
                            <div class="col-md-3">
                                <select name="visitstatus" id="visitstatus" class="form-select" required>
                                    <option value="" disabled selected hidden>Status</option>
                                    <option value="Approved">Approved</option>
                                    <option value="Rejected">Rejected</option>
                                    <option value="Duplicate entry">Duplicate entry</option>
                                </select>
                                <small class="form-text text-muted">Visit status<span style="color:red">*</span> &middot; "Visited" is set by the OTP check at the centre desk</small>
                            </div>
                            <div class="col-md-6">
                                <textarea name="hrremarks" id="hrremarks" class="form-control" placeholder="HR remarks" required></textarea>
                                <small class="form-text text-muted">HR remarks<span style="color:red">*</span></small>
                            </div>
                            <div class="col-md-3">
                                <button type="submit" id="visitupdate" class="btn btn-danger btn-sm">Update</button>
                            </div>
                        </form>
                        <p style="font-size:small; text-align: right; font-style: italic; color:#A2A2A2;">Updated by: <span class="visitstatusupdatedby"></span> on <span class="visitstatusupdatedon"></span></p>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
                    </div>
                </div>
            </div>
        </div>
    <?php } ?>

    <style>
        .visitor-thumb { width: 50px; height: 50px; object-fit: cover; border-radius: 8px; border: 1px solid #e3e6ea; background: #f4f6fa; }
        .v-steps { padding-left: 1.2rem; color: #4b5675; font-size: 14px; }
        .v-steps li { margin-bottom: .3rem; }
        .v-code { letter-spacing: .6em; font-weight: 700; font-family: ui-monospace, Menlo, Consolas, monospace; }
    </style>

    <script>
        const visits = <?= json_encode($clientData, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;

        /* ---------- Details (documents load only now) ---------- */
        function openVisitDetails(id) {
            const v = visits[id];
            if (!v) return;
            const m = document.getElementById('visitDetailsModal');
            m.querySelector('#visitDetailsTitle').textContent = 'Visit Details #' + v.visitid;
            m.querySelectorAll('[data-f]').forEach(el => el.textContent = v[el.dataset.f] || (el.dataset.f === 'additional_services' ? 'None' : ''));
            m.querySelectorAll('[data-if]').forEach(el => el.style.display = v[el.dataset.if] ? '' : 'none');
            m.querySelectorAll('[data-doc]').forEach(box => {
                const fileId = v[box.dataset.doc], slot = box.querySelector('.doc-slot');
                box.style.display = fileId ? '' : 'none';
                slot.innerHTML = '';
                if (fileId) {
                    const f = document.createElement('iframe');
                    f.src = 'https://drive.google.com/file/d/' + encodeURIComponent(fileId) + '/preview';
                    f.width = slot.dataset.w || '100%'; f.height = slot.dataset.h; f.loading = 'lazy';
                    f.style.border = '1px solid #ddd'; f.allow = 'autoplay';
                    slot.appendChild(f);
                }
            });
            bootstrap.Modal.getOrCreateInstance(m).show();
        }
        // stop the Drive previews when the modal closes
        document.getElementById('visitDetailsModal').addEventListener('hidden.bs.modal', e => e.target.querySelectorAll('.doc-slot').forEach(s => s.innerHTML = ''));

        /* ---------- Verify visit with an email OTP ---------- */
        let vId = null, vTimer = null;
        const vEl = id => document.getElementById(id);
        function vMsg(text, ok) { const m = vEl('vMsg'); m.textContent = text || ''; m.className = 'small mt-2 ' + (ok ? 'text-success' : 'text-danger'); }
        async function vPost(data) {
            const res = await fetch('visit_otp.php', { method: 'POST', body: new URLSearchParams(data), headers: { 'X-Requested-With': 'fetch' } });
            return res.json().catch(() => ({ success: false, message: 'Unexpected response from the server.' }));
        }
        function openVerify(id) {
            const v = visits[id];
            if (!v) return;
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
            if (!d.success) {
                vMsg(d.message); b.disabled = false; b.innerHTML = '<i class="bi bi-envelope-paper"></i> Send OTP to visitor';
                if (d.wait) startWait(d.wait);
                return;
            }
            vMsg(d.message, true);
            vEl('vCode').disabled = false; vEl('vCode').focus();
            startWait(d.wait || 60);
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
        vEl('vCode').addEventListener('input', e => {
            e.target.value = e.target.value.replace(/\D/g, '').slice(0, 6);
            vEl('vVerify').disabled = e.target.value.length !== 6; vMsg('');
        });
        vEl('vCode').addEventListener('keydown', e => { if (e.key === 'Enter' && !vEl('vVerify').disabled) vEl('vVerify').click(); });
        vEl('vVerify').addEventListener('click', async () => {
            const b = vEl('vVerify'), old = b.innerHTML;
            b.disabled = true; b.innerHTML = '<span class="spinner-border spinner-border-sm"></span> Verifying...';
            const d = await vPost({ action: 'verify', visitid: vId, otp: vEl('vCode').value });
            if (d.success) {
                vMsg(d.message, true); b.innerHTML = '<i class="bi bi-check2-all"></i> Verified';
                setTimeout(() => location.reload(), 1200);
                return;
            }
            vMsg(d.message); b.innerHTML = old; b.disabled = false;
            if (d.locked) { vEl('vCode').value = ''; b.disabled = true; }
        });
        vEl('verifyModal').addEventListener('hidden.bs.modal', () => clearInterval(vTimer));

        <?php if ($isAdmin) { ?>
        /* ---------- Admin: update status ---------- */
        function showDetails(id) {
            const v = visits[id], m = document.getElementById('myModal');
            if (!v) return;
            ['visitid', 'fullname', 'start_label', 'visitstatusupdatedby', 'visitstatusupdatedon'].forEach(k => {
                const el = m.querySelector('.' + k); if (el) el.textContent = v[k] || '';
            });
            vEl('visitid').value = v.visitid;
            vEl('visitbranch').value = v.visitbranch || '';
            vEl('visitstartdatetime').value = v.visitstartdatetime ? v.visitstartdatetime.replace(' ', 'T').slice(0, 16) : '';
            vEl('visitenddate').value = v.visitenddate || '';
            vEl('visitstatus').value = ['Approved', 'Rejected', 'Duplicate entry'].includes(v.visitstatus) ? v.visitstatus : '';
            vEl('hrremarks').value = v.remarks || '';
            const done = v.visitstatus === 'Visited' || v.visitstatus === 'Rejected';
            vEl('visitupdate').disabled = done;
            vEl('visitupdate').textContent = done ? 'Already ' + v.visitstatus.toLowerCase() : 'Update';
            bootstrap.Modal.getOrCreateInstance(m).show();
        }
        vEl('visitreviewform').addEventListener('submit', e => {
            e.preventDefault();
            const b = vEl('visitupdate'); b.disabled = true;
            fetch(window.location.pathname, { method: 'POST', body: new FormData(e.target) })
                .then(r => r.text())
                .then(t => { if (t.trim() === 'success') { alert('Record has been updated.'); location.reload(); } else { alert(t || 'Error updating record. Please try again.'); b.disabled = false; } })
                .catch(() => { alert('Error updating record. Please try again.'); b.disabled = false; });
        });

        document.querySelectorAll('.email-form').forEach(emailForm => {
            emailForm.addEventListener('submit', e => {
                e.preventDefault();
                const email = emailForm.querySelector('input[name="email"]').value;
                fetch('mailer.php', { method: 'POST', body: new FormData(emailForm) })
                    .then(() => alert('Email has been sent to ' + email))
                    .catch(() => alert('Error sending email. Please try again.'));
            });
        });
        <?php } ?>
    </script>
</body>

</html>
