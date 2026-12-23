<?php
require_once __DIR__ . "/../../bootstrap.php";

include("../../util/login_util.php");
include("../../util/email.php");

if (!isLoggedIn("aid")) {
  $_SESSION["login_redirect"] = $_SERVER["PHP_SELF"];
  header("Location: index.php");
  exit;
}
validation();

// Determine the academic year
if (date('m') == 1 || date('m') == 2 || date('m') == 3) {
  $academic_year = (date('Y') - 1) . '-' . date('Y');
} else {
  $academic_year = date('Y') . '-' . (date('Y') + 1);
}
$currentAcademicYear = $academic_year;

// Retrieve the filters based on the role and filter status
$isAdminUser = ($role == 'Admin' && $filterstatus == 'Active');
$filterSubmitted = $_SERVER['REQUEST_METHOD'] === 'POST' && (isset($_POST['get_id']) || isset($_POST['reimbid']) || isset($_POST['get_aid']));

$status = isset($_POST['get_id']) ? $_POST['get_id'] : $currentAcademicYear;
if ($isAdminUser) {
  $id = isset($_POST['get_aid']) ? strtoupper(trim($_POST['get_aid'])) : null;
} else {
  $id = $associatenumber; // others only ever see their own claims
}

$reimbid = isset($_POST['reimbid']) ? trim($_POST['reimbid']) : trim((string)($_GET['reimbid'] ?? ''));   // ?reimbid= from reimbursement.php links

// "Pending only": on by default when an Admin opens the page from the Work menu (?source=work)
$pendingOnly = $isAdminUser && ($filterSubmitted ? !empty($_POST['pending_only']) : (($_GET['source'] ?? '') === 'work'));
$pendingStatuses = "('Under review', 'Review', 'In progress', 'Approved')"; // same rule as the header bell

// Initialize query conditions
$queryConditions = [];

if ($reimbid !== '') {
  // Claim numbers are unique, so look them up whatever the year / associate / pending filters say
  $reimbidConditions = [];
  foreach (explode(',', $reimbid) as $item) {
    if (trim($item) !== '') $reimbidConditions[] = "'" . pg_escape_string($con, trim($item)) . "'";
  }
  if ($reimbidConditions) {
    $queryConditions[] = "claim.reimbid IN (" . implode(',', $reimbidConditions) . ")";
    $status = 'ALL';
    $pendingOnly = false;
    if ($isAdminUser) $id = null;
  }
} elseif ($pendingOnly) {
  // Pending claims are shown from every year
  $status = 'ALL';
  $queryConditions[] = "(claim.claimstatus IS NULL OR claim.claimstatus IN $pendingStatuses OR (claim.claimstatus = 'Claim settled' AND NULLIF(claim.closedon::text, '') IS NULL))";
}

if ($id !== null && $id !== "") {
  $queryConditions[] = "claim.registrationid = '" . pg_escape_string($con, $id) . "'";
}

if ($status !== null && $status !== "" && $status !== 'ALL') {
  $queryConditions[] = "claim.year = '" . pg_escape_string($con, $status) . "'";
}

// Build the condition string
$conditionString = implode(' AND ', $queryConditions);

// Main query to fetch claim data
// bills of claims with several bills (reimbursement.php, migrations/claim_items.sql)
$itemsSql = '';
$ir = @pg_query($con, "SELECT to_regclass('public.claim_items') IS NOT NULL");
if ($ir && pg_fetch_result($ir, 0, 0) === 't') {
  $itemsSql = "(SELECT json_agg(json_build_object('line', ci.line_no, 'head', ci.claim_head, 'details', ci.details, 'bill_no', ci.bill_no,
                  'bill_date', ci.bill_date, 'vendor', ci.vendor, 'amount', ci.amount, 'documents', ci.documents, 'read', ci.read_from_bill) ORDER BY ci.line_no)
               FROM claim_items ci WHERE ci.reimbid = claim.reimbid) AS items,";
}
$query = "SELECT claim.*, $itemsSql
               REPLACE(claim.uploadeddocuments, 'view', 'preview') AS docp,
               faculty.fullname AS fullname, 
               faculty.phone AS phone,
               faculty.email AS email,
               student.studentname AS studentname, 
               student.contact AS contact,
               student.emailaddress AS emailaddress
        FROM claim
        LEFT JOIN rssimyaccount_members AS faculty ON claim.registrationid = faculty.associatenumber
        LEFT JOIN rssimyprofile_student AS student ON claim.registrationid = student.student_id";

// Append the conditions and order by timestamp
if (!empty($conditionString)) {
  $query .= " WHERE $conditionString";
}

$query .= " ORDER BY claim.timestamp DESC";

// Execute the query
$result = pg_query($con, $query);

// Queries for total approved and claimed amounts
$totalapprovedamountQuery = "SELECT SUM(approvedamount) FROM claim";
$totalclaimedamountQuery = "SELECT SUM(totalbillamount) FROM claim WHERE (claimstatus IS NULL OR claimstatus <> 'Rejected')";

if (!empty($conditionString)) {
  $totalapprovedamountQuery .= " WHERE $conditionString";
  $totalclaimedamountQuery .= " AND $conditionString";
}

$totalapprovedamount = pg_query($con, $totalapprovedamountQuery);
$totalclaimedamount = pg_query($con, $totalclaimedamountQuery);

if (!$result) {
  echo "An error occurred.\n";
  exit;
}

$resultArr = pg_fetch_all($result);
$resultArrr = pg_fetch_result($totalapprovedamount, 0, 0);
$resultArrrr = pg_fetch_result($totalclaimedamount, 0, 0);
?>
<?php
/* ---------------------------------------------------------------- figures for the cards and chips */
$h = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$rows = $resultArr ?: [];
$group = function ($r) {
  $s = $r['claimstatus'] ?? '';
  if ($s === 'Claim settled') return empty($r['closedon']) ? 'settled open' : 'settled';
  if ($s === 'Approved') return 'approved';
  if (in_array($s, ['Rejected', 'On hold', 'Withdrawn'], true)) return 'rejected';
  return 'pending';
};
$cnt = ['all' => count($rows), 'pending' => 0, 'approved' => 0, 'settled' => 0, 'rejected' => 0];
foreach ($rows as $r) { $g = explode(' ', $group($r))[0]; $cnt[$g]++; }
$inr = fn($n) => '₹' . number_format((float)$n, 2);
$statusPill = function ($s, $closedon) {
  $s = $s ?: 'Under review';
  $cls = ['Claim settled' => 'ok', 'Approved' => 'ok-soft', 'Rejected' => 'bad', 'On hold' => 'bad', 'Withdrawn' => 'muted', 'Under review' => 'wait', 'Review' => 'wait', 'In progress' => 'wait'][$s] ?? 'wait';
  return '<span class="pill ' . $cls . '">' . htmlspecialchars($s) . '</span>';
};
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
  <link rel="stylesheet" href="https://cdn.datatables.net/2.1.4/css/dataTables.bootstrap5.css">
  <script src="https://code.jquery.com/jquery-3.7.1.min.js"></script>
  <script src="https://cdn.datatables.net/2.1.4/js/dataTables.js"></script>
  <script src="https://cdn.datatables.net/2.1.4/js/dataTables.bootstrap5.js"></script>
  <style>
    .rs { --ink: #1f2937; --sub: #64748b; --line: #e3e8ef; --soft: #f7f9fc; --brand: #3567d6; --brand-soft: #eef3fd; color: var(--ink); }
    .rs-card { background: #fff; border: 1px solid var(--line); border-radius: 14px; padding: 18px 20px; margin-bottom: 16px; box-shadow: 0 1px 3px rgba(15, 23, 42, .04); }
    .rs-top { display: flex; flex-wrap: wrap; align-items: center; gap: 10px; margin-bottom: 14px; }
    .rs-top h5 { margin: 0; font-weight: 650; }
    .rs-top .sub { color: var(--sub); font-size: .88rem; }
    .rs .btn-primary { background: var(--brand); border-color: var(--brand); border-radius: 9px; font-weight: 600; }
    .rs .btn-primary:hover { background: #2c58bb; border-color: #2c58bb; }
    .rs .btn-light, .rs .btn-outline-secondary { border-radius: 9px; }
    .stats { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 12px; margin-bottom: 16px; }
    @media (max-width: 767px) { .stats { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
    .stat { background: #fff; border: 1px solid var(--line); border-radius: 14px; padding: 14px 16px; }
    .stat .k { font-size: .78rem; color: var(--sub); text-transform: uppercase; letter-spacing: .04em; }
    .stat .v { font-size: 1.45rem; font-weight: 700; line-height: 1.2; margin-top: 2px; }
    .stat .v small { font-size: .8rem; color: var(--sub); font-weight: 500; }
    .stat i { float: right; font-size: 1.3rem; color: #c3cfe2; }
    .filters { display: flex; flex-wrap: wrap; gap: 10px; align-items: flex-end; }
    .filters .f label { display: block; font-size: .78rem; font-weight: 600; color: #475569; margin-bottom: 4px; }
    .filters .form-control, .filters .form-select { border-radius: 9px; border-color: #d5dde7; min-width: 180px; }
    .filters .grow { flex: 1 1 260px; }
    .chips { display: flex; flex-wrap: wrap; gap: 8px; margin: 4px 0 12px; }
    .chip { border: 1px solid var(--line); background: #fff; border-radius: 999px; padding: 5px 14px; font-size: .86rem; color: #334155; }
    .chip b { font-weight: 700; margin-left: 4px; color: var(--sub); }
    .chip.on { background: var(--brand-soft); border-color: var(--brand); color: var(--brand); }
    .chip.on b { color: var(--brand); }
    .tools { margin-left: auto; display: flex; gap: 6px; }
    .tools .btn { font-size: .85rem; }
    .selbar { display: none; align-items: center; gap: 10px; background: var(--brand-soft); border: 1px solid #c9d8f7; border-radius: 10px; padding: 8px 12px; margin-bottom: 10px; font-size: .88rem; }
    .selbar.on { display: flex; }
    .rs table.dataTable, .rs #table-id { border-collapse: separate; border-spacing: 0; }
    .rs #table-id thead th { font-size: .76rem; text-transform: uppercase; letter-spacing: .04em; color: var(--sub); font-weight: 600; background: var(--soft); border-bottom: 1px solid var(--line); white-space: nowrap; }
    .rs #table-id td { vertical-align: middle; border-color: #eef1f5; font-size: .9rem; }
    .rs #table-id tbody tr { cursor: pointer; }
    .rs #table-id tbody tr:hover > * { background: #fafbfd; }
    .rs #table-id tbody tr.picked > * { background: rgba(53, 103, 214, .07) !important; box-shadow: none !important; color: inherit !important; }
    .rs #table-id th, .rs #table-id td { text-align: left; }
    .rs #table-id th.text-end, .rs #table-id td.text-end { text-align: right !important; }
    .claimno { font-weight: 650; color: var(--brand); text-decoration: none; }
    .claimno:hover { text-decoration: underline; }
    .meta { font-size: .78rem; color: var(--sub); }
    .purpose { max-width: 340px; }
    .purpose .d { color: #475569; font-size: .84rem; display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden; }
    .amt { font-weight: 650; white-space: nowrap; }
    .pill { display: inline-block; border-radius: 999px; padding: 3px 10px; font-size: .76rem; font-weight: 600; white-space: nowrap; }
    .pill.ok { background: #e6f4ea; color: #1e6b3a; }
    .pill.ok-soft { background: #e8f0fe; color: #1a4fb0; }
    .pill.bad { background: #fde8e8; color: #a61b1b; }
    .pill.wait { background: #fff4d6; color: #7a5600; }
    .pill.muted { background: #eef1f5; color: #475569; }
    .tag { display: inline-block; font-size: .7rem; font-weight: 600; border-radius: 6px; padding: 1px 6px; background: #eef1f5; color: #475569; margin-left: 4px; }
    .tag.medi { background: #e0f2fe; color: #075985; }
    .empty { text-align: center; color: var(--sub); padding: 40px 10px; }
    .empty i { font-size: 2rem; display: block; color: #c3cfe2; margin-bottom: 6px; }
    /* details */
    .timeline { display: flex; gap: 0; margin: 4px 0 16px; }
    .timeline .st { flex: 1; text-align: center; position: relative; font-size: .76rem; color: var(--sub); }
    .timeline .st::before { content: ''; position: absolute; top: 11px; left: -50%; width: 100%; height: 2px; background: #e2e8f0; z-index: 0; }
    .timeline .st:first-child::before { display: none; }
    .timeline .dot { width: 24px; height: 24px; border-radius: 50%; background: #e2e8f0; color: #fff; display: flex; align-items: center; justify-content: center; margin: 0 auto 4px; position: relative; z-index: 1; font-size: .7rem; }
    .timeline .st.done .dot { background: #2f855a; }
    .timeline .st.done::before { background: #2f855a; }
    .timeline .st.now .dot { background: var(--brand); box-shadow: 0 0 0 4px rgba(53, 103, 214, .15); }
    .timeline .st.bad .dot { background: #dc2626; }
    .kv { display: grid; grid-template-columns: 140px minmax(0, 1fr); gap: 6px 12px; font-size: .88rem; }
    .kv .k { color: var(--sub); }
    .sec-h { font-size: .78rem; text-transform: uppercase; letter-spacing: .05em; color: var(--sub); font-weight: 700; margin: 16px 0 8px; }
    .bill-doc.active { background: var(--brand); color: #fff; border-color: var(--brand); }
  </style>
</head>

<body>
  <?php include 'inactive_session_expire_check.php'; ?>
  <?php include 'includes/header.php'; ?>

  <main id="main" class="main">
    <div class="d-flex flex-wrap align-items-center gap-2">
      <div class="pagetitle">
        <h1><?php echo getPageTitle(); ?></h1>
        <?php echo generateDynamicBreadcrumb(); ?>
      </div>
      <a href="reimbursement.php" class="btn btn-primary ms-auto mb-3" style="border-radius:9px;font-weight:600;background:#3567d6;border-color:#3567d6"><i class="bi bi-plus-lg"></i> New claim</a>
    </div>

    <section class="section rs">
      <!-- Figures for the claims shown -->
      <div class="stats">
        <div class="stat"><i class="bi bi-files"></i><div class="k">Claims</div><div class="v"><?php echo count($rows); ?></div></div>
        <div class="stat"><i class="bi bi-receipt"></i><div class="k">Claimed</div><div class="v"><?php echo $inr($resultArrrr); ?></div></div>
        <div class="stat"><i class="bi bi-check2-circle"></i><div class="k">Approved</div><div class="v"><?php echo $inr($resultArrr); ?></div></div>
        <div class="stat"><i class="bi bi-hourglass-split"></i><div class="k">Pending</div><div class="v"><?php $np = $cnt['pending'] + $cnt['approved']; echo $np; ?> <small>claim<?php echo $np === 1 ? '' : 's'; ?></small></div></div>
      </div>

      <!-- Filters -->
      <div class="rs-card">
        <form action="" method="POST" id="filterForm" class="filters">
          <div class="f grow">
            <label for="reimbidFilter">Claim number(s)</label>
            <input name="reimbid" id="reimbidFilter" class="form-control" placeholder="e.g. RSC1798062248, RSC1798000000" value="<?php echo $h($reimbid); ?>">
          </div>
          <?php if ($role == 'Admin' && $filterstatus == 'Active') { ?>
            <div class="f">
              <label for="get_aid">Associate</label>
              <input name="get_aid" id="get_aid" class="form-control" placeholder="Associate number" value="<?php echo $h((string)$id); ?>">
            </div>
          <?php } ?>
          <div class="f">
            <label for="get_id">Policy year</label>
            <select name="get_id" id="get_id" class="form-select" required>
              <?php if ($status == null) { ?>
                <option hidden selected>Select policy year</option>
              <?php } else { ?>
                <option hidden selected><?php echo $h($status); ?></option>
              <?php } ?>
              <option>ALL</option>
            </select>
          </div>
          <?php if ($isAdminUser) { ?>
            <div class="f pb-2">
              <div class="form-check form-switch m-0" title="Claims not yet settled or rejected, from every year">
                <input class="form-check-input" type="checkbox" role="switch" name="pending_only" id="pendingOnly" value="1" <?= $pendingOnly ? 'checked' : '' ?>>
                <label class="form-check-label" for="pendingOnly">Pending only</label>
              </div>
            </div>
          <?php } ?>
          <div class="f d-flex gap-2">
            <button type="submit" name="search_by_id" class="btn btn-primary"><i class="bi bi-search"></i> Search</button>
            <?php if ($filterSubmitted || $reimbid !== ''): ?><a href="reimbursementstatus.php" class="btn btn-light border">Clear</a><?php endif; ?>
          </div>
        </form>
        <script>
                  <?php if (date('m') == 1 || date('m') == 2 || date('m') == 3) { ?>
                    var currentYear = new Date().getFullYear() - 1;
                  <?php } else { ?>
                    var currentYear = new Date().getFullYear();
                  <?php } ?>
                  for (var i = 0; i < 5; i++) {
                    var next = currentYear + 1;
                    var year = currentYear + '-' + next;
                    //next.toString().slice(-2)
                    $('#get_id').append(new Option(year, year));
                    currentYear--;
                  }
        </script>
        <script>
                  // A claim number finds the claim on its own, so associate and year don't apply;
                  // "Pending only" shows every year, so the year doesn't apply either.
                  (function() {
                    const claim = document.getElementById('reimbidFilter');
                    const aid = document.getElementById('get_aid');
                    const year = document.getElementById('get_id');
                    const pending = document.getElementById('pendingOnly');
                    function sync() {
                      const byClaim = claim.value.trim() !== '';
                      if (aid) { aid.disabled = byClaim; aid.title = byClaim ? 'Not needed when searching by claim number' : ''; }
                      if (pending) pending.disabled = byClaim;
                      year.disabled = byClaim || (pending && pending.checked);
                      year.title = byClaim ? 'Not needed when searching by claim number' : (year.disabled ? 'Pending claims are shown from every year' : '');
                    }
                    claim.addEventListener('input', sync);
                    if (pending) pending.addEventListener('change', sync);
                    sync();
                  })();
        </script>
      </div>

      <!-- Claims -->
      <div class="rs-card">
        <div class="d-flex flex-wrap align-items-center gap-2">
          <div class="chips" id="chips">
            <button type="button" class="chip on" data-f="">All<b><?php echo $cnt['all']; ?></b></button>
            <button type="button" class="chip" data-f="pending">Under review<b><?php echo $cnt['pending']; ?></b></button>
            <button type="button" class="chip" data-f="approved">Approved<b><?php echo $cnt['approved']; ?></b></button>
            <button type="button" class="chip" data-f="settled">Settled<b><?php echo $cnt['settled']; ?></b></button>
            <button type="button" class="chip" data-f="rejected">Rejected<b><?php echo $cnt['rejected']; ?></b></button>
          </div>
          <div class="tools">
            <form method="POST" action="export_function.php" class="d-inline">
              <input type="hidden" value="reimb" name="export_type" />
              <input type="hidden" value="<?php echo $h($id); ?>" name="id" />
              <input type="hidden" value="<?php echo $h($status); ?>" name="status" />
              <input type="hidden" value="<?php echo $h($reimbid); ?>" name="reimbid" class="exp-reimbid" />
              <button type="submit" name="export" class="btn btn-light border btn-sm" title="Export the claims shown as CSV"><i class="bi bi-file-earmark-excel"></i> Export</button>
            </form>
            <?php if ($role == 'Admin'): ?>
            <form method="POST" action="export_function.php" class="d-inline">
              <input type="hidden" value="reimb_payment" name="export_type" />
              <input type="hidden" value="<?php echo $h($id); ?>" name="id" />
              <input type="hidden" value="<?php echo $h($status); ?>" name="status" />
              <input type="hidden" value="<?php echo $h($reimbid); ?>" name="reimbid" class="exp-reimbid" />
              <button type="submit" name="export" class="btn btn-light border btn-sm" title="Download the bank payment file"><i class="bi bi-file-earmark-arrow-down"></i> Payment file</button>
            </form>
            <?php endif; ?>
          </div>
        </div>

        <div class="selbar" id="selbar">
          <input class="form-check-input m-0" type="checkbox" id="selectAllCheckbox" title="Select all">
          <span class="selected-count" id="selectedCount">0 claims selected</span>
          <span class="text-muted">· Export and payment file will include only these.</span>
          <button type="button" class="btn btn-sm btn-light border ms-auto" id="clearSel">Clear selection</button>
        </div>

        <div class="table-responsive">
          <table class="table" id="table-id">
            <thead>
              <tr>
                <th style="width:30px"><input class="form-check-input" type="checkbox" id="headSelect" title="Select all"></th>
                <th>Claim</th>
                <?php if ($isAdminUser): ?><th>Claimant</th><?php endif; ?>
                <th>Purpose</th>
                <th class="text-end">Claimed</th>
                <th class="text-end">Approved</th>
                <th>Status</th>
                <th></th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($rows as $array):
                $billItems = !empty($array['items']) ? json_decode($array['items'], true) : [];
                $nBills = count($billItems) ?: 1;
                $g = $group($array); ?>
                <tr data-reimbid="<?php echo $h($array['reimbid']); ?>" data-group="<?php echo $g; ?>">
                  <td><input type="checkbox" class="row-checkbox form-check-input" name="selected_claims[]" value="<?php echo $h($array['reimbid']); ?>"></td>
                  <td data-order="<?php echo $h($array['timestamp']); ?>">
                    <a href="javascript:void(0)" class="claimno" onclick="showDetails('<?php echo $h($array['reimbid']); ?>')"><?php echo $h($array['reimbid']); ?></a>
                    <?php if (($array['claim_type'] ?? '') === 'Mediclaim'): ?><span class="tag medi">Mediclaim</span><?php endif; ?>
                    <div class="meta"><?php echo @date("d M Y, g:i a", strtotime($array['timestamp'])); ?></div>
                  </td>
                  <?php if ($isAdminUser): ?>
                    <td><?php echo $h(trim(($array['fullname'] ?? '') . ($array['studentname'] ?? '')) ?: '—'); ?><div class="meta"><?php echo $h($array['registrationid']); ?></div></td>
                  <?php endif; ?>
                  <td class="purpose">
                    <div><?php echo $h($array['selectclaimheadfromthelistbelow']); ?></div>
                    <?php if (count($billItems) > 1): ?>
                      <a href="javascript:void(0)" class="small" onclick="showpdf('<?php echo $h($array['reimbid']); ?>')"><i class="bi bi-receipt"></i> <?php echo count($billItems); ?> bills – view</a>
                    <?php else: ?>
                      <div class="d"><?php echo $h($array['claimheaddetails']); ?></div>
                      <?php if ($array['uploadeddocuments'] != null): ?><a href="javascript:void(0)" class="small" onclick="showpdf('<?php echo $h($array['reimbid']); ?>')"><i class="bi bi-paperclip"></i> Bill</a><?php endif; ?>
                    <?php endif; ?>
                  </td>
                  <td class="text-end amt" data-order="<?php echo (float)$array['totalbillamount']; ?>"><?php echo $inr($array['totalbillamount']); ?></td>
                  <td class="text-end amt" data-order="<?php echo (float)$array['approvedamount']; ?>"><?php echo $array['approvedamount'] !== null && $array['approvedamount'] !== '' ? $inr($array['approvedamount']) : '<span class="text-muted">—</span>'; ?></td>
                  <td>
                    <?php echo $statusPill($array['claimstatus'], $array['closedon']); ?>
                    <?php if ($array['transfereddate'] != null): ?><div class="meta">Paid <?php echo @date("d M Y", strtotime($array['transfereddate'])); ?></div><?php endif; ?>
                    <?php if ($array['claimstatus'] === 'Claim settled' && empty($array['closedon'])): ?>
                      <div class="meta text-warning-emphasis" title="Settled, closed-on date still to be added"><i class="bi bi-hourglass-split"></i> Not closed yet</div>
                    <?php endif; ?>
                  </td>
                  <td class="text-end">
                              <div class="dropdown">
                                <button class="btn btn-sm btn-light dropdown-toggle" type="button" id="actionMenu<?php echo $array['reimbid']; ?>"
                                  data-bs-toggle="dropdown" aria-expanded="false" style="padding: 4px 8px;">
                                  <i class="bi bi-three-dots-vertical" style="font-size:14px;"></i>
                                </button>
                                <ul class="dropdown-menu" aria-labelledby="actionMenu<?php echo $array['reimbid']; ?>">
                                  <li>
                                    <button type="button" class="dropdown-item" onclick="showDetails('<?php echo $array['reimbid']; ?>')">
                                      <i class="bi bi-box-arrow-up-right"></i> Details
                                    </button>
                                  </li>
                                  <?php if ($role == "Admin"): ?>
                                    <?php if (($array['phone'] != null || $array['contact'] != null) && $array['claimstatus'] != null): ?>
                                      <?php if ($array['claimstatus'] == "Claim settled"): ?>
                                        <li>
                                          <a class="dropdown-item"
                                            href="https://api.whatsapp.com/send?phone=91<?php echo $array['phone'] . $array['contact']; ?>&text=Dear <?php echo $array['fullname'] . $array['studentname']; ?>,%0A%0AYour claim number <?php echo $array['reimbid']; ?> against the policy issued by the organization has been settled at Rs.<?php echo $array['approvedamount']; ?> as against the amount claimed for Rs.<?php echo $array['totalbillamount']; ?> on <?php echo @date("d/m/Y", strtotime($array['transfereddate'])); ?>.%0A%0AThe amount has been credited to your account. It may take standard time for it to be reflected in your account.%0A%0AYou can track the status of your claim in real-time from https://login.rssi.in/rssi-member/reimbursementstatus.php. For more information, please contact your HR or immediate supervisor.%0A%0A--RSSI%0A%0A**This is an automatically generated SMS"
                                            target="_blank">
                                            <i class="bi bi-whatsapp"></i> Send SMS
                                          </a>
                                        </li>
                                      <?php elseif ($array['claimstatus'] == "Rejected"): ?>
                                        <li>
                                          <a class="dropdown-item"
                                            href="https://api.whatsapp.com/send?phone=91<?php echo $array['phone'] . $array['contact']; ?>&text=Dear <?php echo $array['fullname'] . $array['studentname']; ?>,%0A%0AThe claim submitted on <?php echo @date("d/m/Y g:i a", strtotime($array['timestamp'])); ?> (Claim No: <?php echo $array['reimbid']; ?>) has been rejected for the reasons mentioned below.%0A%0ARemarks- <?php echo $array['mediremarks']; ?>%0A%0AYou can track the status of your claim in real-time from https://login.rssi.in/rssi-member/reimbursementstatus.php. For more information, please contact your HR or immediate supervisor.%0A%0A--RSSI%0A%0A**This is an automatically generated SMS"
                                            target="_blank">
                                            <i class="bi bi-whatsapp"></i> Send SMS
                                          </a>
                                        </li>
                                      <?php endif; ?>
                                    <?php else: ?>
                                      <li>
                                        <span class="dropdown-item disabled"><i class="bi bi-whatsapp text-muted"></i> Send SMS</span>
                                      </li>
                                    <?php endif; ?>

                                    <?php if (($array['email'] != null || $array['emailaddress'] != null) && $array['claimstatus'] != null): ?>
                                      <li>
                                        <form action="#" name="email-form-<?php echo $array['reimbid']; ?>"
                                          id="email-form-<?php echo $array['reimbid']; ?>" method="POST" style="display:inline;">
                                          <input type="hidden" name="template"
                                            value="<?php echo ($array['claimstatus'] == 'Claim settled' ? 'claimapprove' : 'claimreject'); ?>">
                                          <input type="hidden" name="data[reimbid]"
                                            value="<?php echo $array['reimbid']; ?>">
                                          <input type="hidden" name="data[applicantname]"
                                            value="<?php echo $array['fullname'] . $array['studentname']; ?>">
                                          <input type="hidden" name="data[approvedamount]"
                                            value="<?php echo $array['approvedamount']; ?>">
                                          <input type="hidden" name="data[totalbillamount]"
                                            value="<?php echo $array['totalbillamount']; ?>">
                                          <input type="hidden" name="data[timestamp]"
                                            value="<?php echo @date("d/m/Y g:i a", strtotime($array['timestamp'])); ?>">
                                          <input type="hidden" name="data[mediremarks]"
                                            value="<?php echo $array['mediremarks']; ?>">
                                          <input type="hidden" name="data[transfereddate]"
                                            value="<?php echo @date("d/m/Y", strtotime($array['transfereddate'])); ?>">
                                          <input type="hidden" name="data[claimstatus]"
                                            value="<?php echo @strtoupper($array['claimstatus']); ?>">
                                          <input type="hidden" name="email"
                                            value="<?php echo @$array['email'] . @$array['emailaddress']; ?>">
                                          <button type="submit" class="dropdown-item">
                                            <i class="bi bi-envelope-at"></i> Send Email
                                          </button>
                                        </form>
                                      </li>
                                    <?php else: ?>
                                      <li>
                                        <span class="dropdown-item disabled"><i class="bi bi-envelope-at text-muted"></i> Send Email</span>
                                      </li>
                                    <?php endif; ?>
                                  <?php endif; ?>
                                </ul>
                              </div>
                  </td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
          <?php if (!$rows): ?>
            <div class="empty"><i class="bi bi-inbox"></i>
              <?php echo $status == null ? 'Please select a policy year.' : 'No claims found' . ($status && $status !== 'ALL' ? ' for ' . $h($status) : '') . '.'; ?>
              <div class="mt-2"><a href="reimbursement.php">Submit a new claim</a></div></div>
          <?php endif; ?>
        </div>
      </div>

      <!-- Claim details -->
      <div class="modal fade" id="myModal" data-bs-backdrop="static" data-bs-keyboard="false" tabindex="-1" aria-labelledby="exampleModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
          <div class="modal-content" style="border-radius:16px">
            <div class="modal-header">
              <div>
                <h5 class="modal-title mb-0" id="exampleModalLabel">Claim <span id="claimNumber"></span></h5>
                <div class="small text-muted"><span class="timestamp"></span> · <span class="year"></span></div>
              </div>
              <p id="status_details" class="badge ms-auto me-3 mb-0"></p>
              <button type="button" class="btn-close m-0" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
              <div class="timeline" id="detailTimeline"></div>

              <div class="row g-3">
                <div class="col-md-6">
                  <div class="sec-h mt-0">Claimant</div>
                  <div class="kv">
                    <span class="k">Name</span><span class="fullname studentname"></span>
                    <span class="k">ID</span><span class="registrationid"></span>
                    <span class="k">Email</span><span class="email emailaddress text-break"></span>
                    <span class="k">Phone</span><span class="phone contact"></span>
                  </div>
                </div>
                <div class="col-md-6">
                  <div class="sec-h mt-0">Amounts</div>
                  <div class="kv">
                    <span class="k">Claimed (₹)</span><b class="totalbillamount"></b>
                    <span class="k">Approved (₹)</span><b class="approvedamount"></b>
                    <span class="k">Claim no.</span><span class="reimbid"></span>
                    <span class="k">Bill date</span><span class="billdate"></span>
                  </div>
                </div>
              </div>

              <div class="sec-h">What was claimed</div>
              <div class="kv mb-2">
                <span class="k">Head</span><span class="selectclaimheadfromthelistbelow"></span>
                <span class="k">Details</span><span class="claimheaddetails"></span>
                <span class="k">Description</span><span class="remarks"></span>
              </div>
              <div id="detailBills"></div>

              <?php if ($role != "Admin") { ?>
                <div class="sec-h">Processing</div>
                <div class="kv">
                  <span class="k">Transaction ID</span><span class="transactionid"></span>
                  <span class="k">HR remarks</span><span class="mediremarks"></span>
                  <span class="k">Transfer date</span><span class="transfereddate"></span>
                  <span class="k">Closed on</span><span class="closedon"></span>
                </div>
              <?php } ?>

              <?php if ($role == "Admin") { ?>
                <div class="sec-h">Update claim</div>
                <form id="claimreviewform" name="claimreviewform" action="#" method="POST" class="rs-card mb-0" style="background:var(--soft)">
                  <input type="hidden" name="form-type" value="claimreviewform" readonly>
                  <input type="hidden" name="reviewer_id" id="reviewer_id" value="<?php echo $h($associatenumber); ?>" readonly>
                  <input type="hidden" name="reviewer_name" id="reviewer_name" value="<?php echo $h($fullname); ?>" readonly>
                  <input type="hidden" name="reimbid" id="reimbid" readonly>
                  <div class="row g-3">
                    <div class="col-md-6">
                      <label for="claimstatus" class="form-label small fw-semibold">Claim status <span class="text-danger">*</span></label>
                      <select name="claimstatus" id="claimstatus" class="form-select" required>
                        <option value="" disabled selected>Select status</option>
                        <option value="Approved">Approved</option>
                        <option value="Claim settled">Claim settled</option>
                        <option value="Under review">Under review</option>
                        <option value="Rejected">Rejected</option>
                      </select>
                    </div>
                    <div class="col-md-6">
                      <label for="approvedamount" class="form-label small fw-semibold">Approved amount (₹) <span class="text-danger">*</span></label>
                      <input type="number" name="approvedamount" id="approvedamount" class="form-control" placeholder="Amount" step="0.01" pattern="^\d+(?:\.\d{1,2})?$" required>
                    </div>
                    <div class="col-md-6">
                      <label for="transactionid" class="form-label small fw-semibold">Transaction ID <span class="text-danger">*</span></label>
                      <input type="text" name="transactionid" id="transactionid" class="form-control" placeholder="Transaction id" required>
                    </div>
                    <div class="col-md-6">
                      <label for="transfereddate" class="form-label small fw-semibold">Transfer date <span class="text-danger">*</span></label>
                      <input type="date" name="transfereddate" id="transfereddate" class="form-control" required>
                    </div>
                    <div class="col-12">
                      <label for="mediremarks" class="form-label small fw-semibold">HR remarks</label>
                      <textarea name="mediremarks" id="mediremarks" class="form-control" placeholder="Shown to the claimant" rows="2"></textarea>
                    </div>
                    <div class="col-md-6">
                      <label for="closedon" class="form-label small fw-semibold">Closed on</label>
                      <input type="date" name="closedon" id="closedon" class="form-control">
                      <div class="form-text" id="closedonHelp">Optional when settling. You can add it later; the claim closes when this date is added.</div>
                    </div>
                    <div class="col-md-6 d-flex align-items-end justify-content-end">
                      <button type="submit" id="claimupdate" class="btn btn-primary">Update Claim</button>
                    </div>
                  </div>
                </form>
              <?php } ?>

              <div class="mt-3 text-end small text-muted fst-italic">
                Updated by <span class="reviewer_name"></span> (<span class="reviewer_id"></span>) on <span class="updatedon"></span>
              </div>
            </div>
            <div class="modal-footer">
              <button type="button" class="btn btn-light border" data-bs-dismiss="modal">Close</button>
            </div>
          </div>
        </div>
      </div>

      <!-- Bills & documents -->
      <div class="modal fade" id="myModalpdf" tabindex="-1" aria-labelledby="pdfModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-xl modal-dialog-centered">
          <div class="modal-content" style="border-radius:16px">
            <div class="modal-header">
              <div>
                <h5 class="modal-title mb-0" id="pdfModalLabel">Bills &amp; documents</h5>
                <div class="small text-muted">Claim <span class="reimbid"></span></div>
              </div>
              <p id="status2" class="badge ms-auto me-3 mb-0"><span class="claimstatus"></span></p>
              <button type="button" class="btn-close m-0" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
              <div id="billsBox"></div>
              <div id="pdfContainer">
                <object id="docid" data="" type="application/pdf" width="100%" height="500px">PDF not supported.</object>
              </div>
            </div>
            <div class="modal-footer">
              <button type="button" class="btn btn-light border" data-bs-dismiss="modal">Close</button>
            </div>
          </div>
        </div>
      </div>

      <script>
                  var data = <?php echo json_encode($resultArr) ?>;

                  function showDetails(id) {
                    var mydata = data.find(item => item.reimbid == id);
                    if (!mydata) return;

                    // EXTRACT THE VALUES FROM mydata FIRST
                    var claimantName = mydata["fullname"] || mydata["studentname"] || "N/A";
                    var email = mydata["email"] || mydata["emailaddress"] || "N/A";
                    var phone = mydata["phone"] || mydata["contact"] || "N/A";

                    // Get the elements
                    var nameElements = document.querySelectorAll('.fullname, .studentname');
                    var emailElements = document.querySelectorAll('.email, .emailaddress');
                    var phoneElements = document.querySelectorAll('.phone, .contact');

                    // Set modal title with claim number
                    document.getElementById("claimNumber").textContent = mydata["reimbid"];

                    // Populate all data fields
                    Object.keys(mydata).forEach(key => {
                      // For elements with class names matching database fields
                      var elems = document.getElementsByClassName(key);
                      for (var i = 0; i < elems.length; i++) {
                        var value = mydata[key];

                        // Format date fields
                        if (key.includes('date') || key.includes('timestamp') || key.includes('transfereddate') || key.includes('closedon')) {
                          if (value) {
                            var date = new Date(value);
                            if (!isNaN(date.getTime())) {
                              value = date.toLocaleDateString('en-GB'); // Format as dd/mm/yyyy
                            }
                          }
                        }

                        // For timestamp specifically, include time
                        if (key === 'timestamp' && value) {
                          var date = new Date(mydata[key]);
                          if (!isNaN(date.getTime())) {
                            value = date.toLocaleString('en-GB', {
                              day: '2-digit',
                              month: '2-digit',
                              year: 'numeric',
                              hour: '2-digit',
                              minute: '2-digit',
                              hour12: true
                            });
                          }
                        }

                        elems[i].textContent = value || 'N/A';
                      }
                    });

                    // NOW POPULATE THE CLAIMANT INFO ELEMENTS
                    nameElements.forEach(function(element) {
                      element.textContent = claimantName; // This is now defined
                    });

                    emailElements.forEach(function(element) {
                      element.textContent = email; // This is now defined
                    });

                    phoneElements.forEach(function(element) {
                      element.textContent = phone; // This is now defined
                    });

                    // Set claim status badge
                    document.getElementById("status_details").textContent = mydata["claimstatus"] || "Pending";
                    var statusDetails = document.getElementById("status_details");
                    statusDetails.className = "badge";

                    if (mydata["claimstatus"] === "Claim settled") {
                      statusDetails.classList.add("bg-success");
                    } else if (mydata["claimstatus"] === "Rejected") {
                      statusDetails.classList.add("bg-danger");
                    } else if (mydata["claimstatus"] === "Approved") {
                      statusDetails.classList.add("bg-success");
                    } else if (mydata["claimstatus"] === "Under review") {
                      statusDetails.classList.add("bg-warning");
                    } else {
                      statusDetails.classList.add("bg-secondary");
                    }

                    // Set form values for admin
                    if (document.getElementById("reimbid")) {
                      document.getElementById("reimbid").value = mydata["reimbid"] || "";
                      document.getElementById("claimstatus").value = mydata["claimstatus"] || "";
                      document.getElementById("mediremarks").value = mydata["mediremarks"] || "";
                      document.getElementById("approvedamount").value = mydata["approvedamount"] || "";
                      document.getElementById("transactionid").value = mydata["transactionid"] || "";
                      document.getElementById("transfereddate").value = mydata["transfereddate"] || "";
                      document.getElementById("closedon").value = mydata["closedon"] || "";

                      function updateFieldStatus() {
                        const claimStatus = document.getElementById('claimstatus').value;
                        const approved = document.getElementById("approvedamount");
                        const transaction = document.getElementById("transactionid");
                        const transfered = document.getElementById("transfereddate");

                        const closed = document.getElementById("closedon");
                        if (closeLater) return; // settled earlier: only the closed-on date can be added
                        if (claimStatus === "" || claimStatus === "Rejected" || claimStatus === "Under review") {
                          approved.disabled = true;
                          transaction.disabled = true;
                          transfered.disabled = true;
                        } else if (claimStatus === "Approved") {
                          approved.disabled = false;
                          transaction.disabled = true;
                          transfered.disabled = true;
                        } else if (claimStatus === "Claim settled") {
                          approved.disabled = false;
                          transaction.disabled = false;
                          transfered.disabled = false;
                        }
                        closed.disabled = claimStatus !== "Claim settled";
                        closed.required = false;
                      }

                      // A claim settled without a closed-on date stays open until the date is added
                      const closeLater = mydata["claimstatus"] === 'Claim settled' && !mydata["closedon"];
                      ['claimstatus', 'approvedamount', 'transactionid', 'transfereddate', 'mediremarks'].forEach(id => document.getElementById(id).disabled = closeLater);
                      document.getElementById("closedon").disabled = false;
                      document.getElementById("closedon").required = closeLater;
                      document.getElementById("closedonHelp").textContent = closeLater
                        ? 'This claim was settled without a closed-on date. Add the date to close it.'
                        : 'Optional when settling. You can add it later; the claim closes when this date is added.';

                      document.getElementById('claimstatus').addEventListener('change', updateFieldStatus);
                      updateFieldStatus();

                      const updateButton = document.getElementById("claimupdate");
                      if (closeLater) {
                        updateButton.disabled = false;
                        updateButton.textContent = "Save closed-on date";
                      } else if (mydata["claimstatus"] == 'Claim settled' || mydata["claimstatus"] == 'Rejected') {
                        updateButton.disabled = true;
                        updateButton.textContent = "Claim Already Processed";
                      } else {
                        updateButton.disabled = false;
                        updateButton.textContent = "Update Claim";
                      }
                    }

                    // Show the modal
                    var modalEl = document.getElementById('myModal');
                    var modal = new bootstrap.Modal(modalEl);
                    modal.show();
                  }

                  function showpdf(id1) {
                    var mydata = data.find(item => item.reimbid == id1);
                    if (!mydata) return;

                    Object.keys(mydata).forEach(key => {
                      var elems = document.getElementsByClassName(key);
                      if (elems.length > 0) {
                        elems[0].innerHTML = mydata[key];
                      }
                    });

                    var statusElem = document.getElementById("status2");
                    statusElem.classList.remove("bg-success", "bg-danger");

                    if (mydata["claimstatus"] === "Claim settled") {
                      statusElem.classList.add("bg-success");
                    } else if (mydata["claimstatus"] === "Rejected") {
                      statusElem.classList.add("bg-danger");
                    }

                    // claims with several bills: list the bills; each document opens in the viewer below
                    var items = [];
                    try { items = typeof mydata.items === 'string' ? JSON.parse(mydata.items) : (mydata.items || []); } catch (e) { items = []; }
                    var esc = function (s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); };
                    var inr = function (n) { return '₹' + Number(n || 0).toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); };
                    var box = document.getElementById('billsBox');
                    box.innerHTML = '';
                    if (items && items.length) {
                      var meta = {};
                      try { meta = typeof mydata.claim_meta === 'string' ? JSON.parse(mydata.claim_meta) : (mydata.claim_meta || {}); } catch (e) { meta = {}; }
                      var html = '';
                      if (mydata.claim_type === 'Mediclaim' && meta) {
                        html += '<div class="alert alert-light border small mb-2"><b>Mediclaim</b> · Patient: ' + esc(meta.patient_name) + ' (' + esc(meta.relation) + ')' +
                          (meta.patient_age ? ', ' + esc(meta.patient_age) + ' yrs' : '') + ' · ' + esc(meta.hospital) + ' · ' + esc(meta.illness) +
                          ' · Treatment from ' + esc(meta.treatment_from) + (meta.treatment_to ? ' to ' + esc(meta.treatment_to) : '') +
                          (meta.doctor ? ' · Dr ' + esc(meta.doctor) + (meta.doctor_reg_no ? ' (' + esc(meta.doctor_reg_no) + ')' : '') : '') + '</div>';
                      }
                      html += '<div class="table-responsive"><table class="table table-sm align-middle mb-2"><thead class="table-light"><tr><th>#</th><th>Head</th><th>Bill</th><th>Purpose</th><th class="text-end">Amount</th><th>Documents</th></tr></thead><tbody>';
                      var total = 0;
                      items.forEach(function (it) {
                        total += Number(it.amount || 0);
                        var read = it.read || {};
                        var diff = read.amount && Math.abs(Number(read.amount) - Number(it.amount)) > 0.009
                          ? '<div class="small text-danger" title="Amount read from the bill">Bill shows ' + inr(read.amount) + '</div>' : '';
                        var docs = (it.documents || []).map(function (d, k) {
                          return '<button type="button" class="btn btn-outline-secondary btn-sm py-0 px-2 me-1 mb-1 bill-doc" data-url="' + esc(String(d.link || '').replace('/view', '/preview')) + '" title="' + esc(d.name) + '"><i class="bi bi-file-earmark"></i> ' + (k + 1) + '</button>';
                        }).join('');
                        html += '<tr><td>' + esc(it.line) + '</td><td>' + esc(it.head) + '</td><td>' + esc(it.bill_no) +
                          (it.bill_date ? '<div class="small text-muted">' + esc(it.bill_date) + '</div>' : '') + (it.vendor ? '<div class="small text-muted">' + esc(it.vendor) + '</div>' : '') +
                          '</td><td class="small">' + esc(it.details) + '</td><td class="text-end">' + inr(it.amount) + diff + '</td><td>' + docs + '</td></tr>';
                      });
                      html += '</tbody><tfoot><tr><th colspan="4" class="text-end">Total</th><th class="text-end">' + inr(total) + '</th><th></th></tr></tfoot></table></div>';
                      box.innerHTML = html;
                    }

                    var openDoc = function (url) {
                      url = url || "#";
                      url += (url.includes('?') ? '&' : '?') + 't=' + new Date().getTime();
                      var container = document.getElementById("pdfContainer");
                      container.innerHTML = '';
                      var newObj = document.createElement("object");
                      newObj.id = "docid";
                      newObj.data = url;
                      newObj.type = "application/pdf";
                      newObj.width = "100%";
                      newObj.height = "500px";
                      newObj.innerHTML = "PDF not supported.";
                      container.appendChild(newObj);
                    };
                    box.querySelectorAll('.bill-doc').forEach(function (b) {
                      b.addEventListener('click', function () {
                        box.querySelectorAll('.bill-doc').forEach(function (x) { x.classList.remove('active'); });
                        b.classList.add('active');
                        openDoc(b.dataset.url);
                      });
                    });
                    var firstDoc = box.querySelector('.bill-doc');
                    if (firstDoc) firstDoc.classList.add('active');
                    openDoc(firstDoc ? firstDoc.dataset.url : mydata["docp"]);

                    var modalEl = document.getElementById('myModalpdf');
                    var modal = new bootstrap.Modal(modalEl);
                    modal.show();
                  }
      </script>
      <script>
                  var data = <?php echo json_encode($resultArr) ?>;
                  const scriptURL = 'payment-api.php'

                  document.getElementById('claimreviewform') && document.getElementById('claimreviewform').addEventListener('submit', e => {
                    e.preventDefault();
                    const btn = document.getElementById('claimupdate');
                    btn.disabled = true;
                    fetch('claim_review.php', {
                        method: 'POST',
                        body: new FormData(e.target),
                        headers: { 'X-Requested-With': 'fetch' }
                      })
                      .then(response => response.json())
                      .then(d => {
                        alert(d.message || (d.success ? "Record has been successfully updated." : "Update failed. Please try again."));
                        if (d.success) location.reload(); else btn.disabled = false;
                      })
                      .catch(() => { alert("Update failed. Please try again."); btn.disabled = false; });
                  });

                  document.querySelectorAll('form[id^="email-form-"]').forEach(form => {
                    form.addEventListener('submit', e => {
                      e.preventDefault();
                      fetch('mailer.php', {
                          method: 'POST',
                          body: new FormData(form)
                        })
                        .then(response => alert("Email has been sent."))
                        .catch(error => console.error('Error!', error.message));
                    });
                  });
      </script>
    </section>
  </main>

  <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>
  <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/js/bootstrap.bundle.min.js" integrity="sha384-kenU1KFdBIe4zVF0s0G1M5b4hcpxyD9F7jL+jjXkk+Q2h455rYXK/7HAuoJl+0I4" crossorigin="anonymous"></script>
  <script src="../assets_new/js/main.js"></script>
  <script>
    (function () {
      'use strict';
      const esc = (s) => String(s == null ? '' : s).replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
      const inr = (n) => '₹' + Number(n || 0).toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
      const findClaim = (id) => (typeof data !== 'undefined' ? data : []).find((x) => x.reimbid == id);

      // ---- claim details: progress line and the bills
      const steps = [['Submitted', 'bi-send'], ['Under review', 'bi-search'], ['Approved', 'bi-check2'], ['Paid', 'bi-currency-rupee'], ['Closed', 'bi-flag']];
      function timeline(c) {
        const s = c.claimstatus || 'Under review';
        let at = 1, bad = false;
        if (s === 'Approved') at = 2;
        else if (s === 'Claim settled') at = c.closedon ? 5 : 3;
        else if (['Rejected', 'On hold', 'Withdrawn'].includes(s)) { at = 1; bad = true; }
        return steps.map(([label, icon], i) => {
          let cls = i < at ? 'done' : (i === at && !bad ? 'now' : '');
          let name = label;
          if (bad && i === 1) { cls = 'bad'; name = s; }
          if (at === 5 && i === 4) cls = 'done';
          return `<div class="st ${cls}"><div class="dot"><i class="bi ${cls === 'bad' ? 'bi-x-lg' : icon}"></i></div>${esc(name)}</div>`;
        }).join('');
      }
      function billsTable(c) {
        let items = [];
        try { items = typeof c.items === 'string' ? JSON.parse(c.items) : (c.items || []); } catch (e) { items = []; }
        if (!items || !items.length) return '';
        let total = 0;
        const rows = items.map((it) => {
          total += Number(it.amount || 0);
          const read = it.read || {};
          const diff = read.amount && Math.abs(Number(read.amount) - Number(it.amount)) > 0.009 ? `<div class="small text-danger">Bill shows ${inr(read.amount)}</div>` : '';
          return `<tr><td>${esc(it.line)}</td><td>${esc(it.head)}</td><td>${esc(it.bill_no)}${it.bill_date ? `<div class="small text-muted">${esc(it.bill_date)}</div>` : ''}${it.vendor ? `<div class="small text-muted">${esc(it.vendor)}</div>` : ''}</td>
            <td class="small">${esc(it.details)}</td><td class="text-end">${inr(it.amount)}${diff}</td><td class="text-center">${(it.documents || []).length}</td></tr>`;
        }).join('');
        return `<div class="table-responsive"><table class="table table-sm align-middle"><thead class="table-light"><tr><th>#</th><th>Head</th><th>Bill</th><th>Purpose</th><th class="text-end">Amount</th><th class="text-center">Files</th></tr></thead>
          <tbody>${rows}</tbody><tfoot><tr><th colspan="4" class="text-end">Total</th><th class="text-end">${inr(total)}</th><th></th></tr></tfoot></table></div>
          <button type="button" class="btn btn-sm btn-light border" data-open-docs="${esc(c.reimbid)}"><i class="bi bi-file-earmark"></i> Open the documents</button>`;
      }
      if (typeof window.showDetails === 'function') {
        const base = window.showDetails;
        window.showDetails = function (id) {
          base(id);
          const c = findClaim(id);
          if (!c) return;
          // tidy the details: amounts in rupees, rows without a value hidden
          document.querySelectorAll('#myModal .totalbillamount').forEach((x) => { x.textContent = inr(c.totalbillamount); });
          document.querySelectorAll('#myModal .approvedamount').forEach((x) => { x.textContent = c.approvedamount !== null && c.approvedamount !== '' ? inr(c.approvedamount) : '—'; });
          let hasItems = false;
          try { hasItems = (typeof c.items === 'string' ? JSON.parse(c.items) : (c.items || [])).length > 1; } catch (e) { /* none */ }
          document.querySelectorAll('#myModal .kv').forEach((kv) => {
            const kids = [...kv.children];
            for (let i = 0; i + 1 < kids.length; i += 2) {
              const v = kids[i + 1], t = v.textContent.trim();
              const hide = (t === '' || t === 'N/A') || (hasItems && v.classList.contains('claimheaddetails'));
              kids[i].hidden = hide; v.hidden = hide;
            }
          });
          document.getElementById('detailTimeline').innerHTML = timeline(c);
          const box = document.getElementById('detailBills');
          box.innerHTML = billsTable(c) || (c.uploadeddocuments ? `<button type="button" class="btn btn-sm btn-light border" data-open-docs="${esc(c.reimbid)}"><i class="bi bi-file-earmark"></i> Open the bill</button>` : '');
        };
      }
      document.addEventListener('click', (e) => {
        const b = e.target.closest('[data-open-docs]');
        if (!b) return;
        const m = bootstrap.Modal.getInstance(document.getElementById('myModal'));
        if (m) m.hide();
        showpdf(b.dataset.openDocs);
      });

      // ---- status chips (filter the table on this page)
      let groupFilter = '';
      const table = document.getElementById('table-id');
      const hasRows = table.querySelector('tbody tr[data-reimbid]');
      let dt = null;
      if (hasRows && window.jQuery && $.fn.DataTable) {
        $.fn.dataTable.ext.search.push((settings, row, idx) => {
          if (!groupFilter) return true;
          const tr = settings.aoData[idx].nTr;
          return (tr.dataset.group || '').split(' ').includes(groupFilter);
        });
        dt = $('#table-id').DataTable({
          paging: false, order: [], info: false,
          columnDefs: [{ orderable: false, targets: [0, -1] }, { targets: 1, type: 'string' }],
          language: { search: '', searchPlaceholder: 'Search the claims shown…' },
        });
      }
      document.querySelectorAll('#chips .chip').forEach((c) => c.addEventListener('click', () => {
        document.querySelectorAll('#chips .chip').forEach((x) => x.classList.toggle('on', x === c));
        groupFilter = c.dataset.f;
        if (dt) dt.draw();
        else table.querySelectorAll('tbody tr[data-reimbid]').forEach((tr) => { tr.hidden = groupFilter && !tr.dataset.group.split(' ').includes(groupFilter); });
      }));

      // ---- selection: picked claims go into the claim-number filter and the exports
      const boxes = () => [...document.querySelectorAll('.row-checkbox')];
      const selbar = document.getElementById('selbar'), all = document.getElementById('selectAllCheckbox'), head = document.getElementById('headSelect');
      const initial = document.getElementById('reimbidFilter').value;
      function updateSel() {
        const on = boxes().filter((b) => b.checked).map((b) => b.value);
        boxes().forEach((b) => b.closest('tr').classList.toggle('picked', b.checked));
        document.getElementById('selectedCount').textContent = `${on.length} claim${on.length === 1 ? '' : 's'} selected`;
        selbar.classList.toggle('on', on.length > 0);
        const v = on.length ? on.join(',') : initial;
        document.getElementById('reimbidFilter').value = v;
        document.querySelectorAll('.exp-reimbid').forEach((x) => { x.value = v; });
        const n = boxes().length;
        [all, head].forEach((c) => { c.checked = on.length && on.length === n; c.indeterminate = on.length > 0 && on.length < n; });
      }
      table.addEventListener('change', (e) => { if (e.target.classList.contains('row-checkbox')) updateSel(); });
      table.addEventListener('click', (e) => {
        const tr = e.target.closest('tbody tr[data-reimbid]');
        if (!tr || e.target.closest('a, button, input, .dropdown, form')) return;
        const cb = tr.querySelector('.row-checkbox'); cb.checked = !cb.checked; updateSel();
      });
      [all, head].forEach((c) => c.addEventListener('change', () => {
        const visible = boxes().filter((b) => !b.closest('tr').hidden && b.closest('tr').offsetParent !== null);
        visible.forEach((b) => { b.checked = c.checked; }); updateSel();
      }));
      document.getElementById('clearSel').addEventListener('click', () => { boxes().forEach((b) => { b.checked = false; }); updateSel(); });

      // a claim opened from a link (?reimbid=…) shows its details straight away
      const one = <?php echo json_encode(count($rows) === 1 && $reimbid !== '' && strpos($reimbid, ',') === false ? $rows[0]['reimbid'] : ''); ?>;
      if (one && <?php echo isset($_GET['reimbid']) ? 'true' : 'false'; ?>) setTimeout(() => window.showDetails(one), 300);
    })();
  </script>
</body>

</html>
