<?php
/**
 * Goal sheet PDF copy requests: approve (the PDF is created, saved and emailed to the appraisee) or reject.
 * Access is controlled in the Access Panel (Admin by default, see migrations/goalsheet_copy_requests.sql).
 * Opened from the Pending tasks bell (?id=request id) and from IPF Management.
 */
require_once __DIR__ . "/../../bootstrap.php";
include("../../util/login_util.php");
include("../../util/email.php");

if (!isLoggedIn("aid")) {
    $_SESSION["login_redirect"] = $_SERVER["PHP_SELF"];
    $_SESSION["login_redirect_params"] = $_GET;
    header("Location: index.php");
    exit;
}
validation();   // page access (Access Panel)
require_once __DIR__ . '/goalsheet_copy_util.php';
require_once __DIR__ . '/config/menu_config.php';

$h = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');

/* ---------------- Approve / reject ---------------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $rid = (int)($_POST['id'] ?? 0);
    $act = $_POST['action'] ?? '';
    $remarks = trim((string)($_POST['remarks'] ?? ''));
    $back = 'goalsheet_copy_approval.php' . (!empty($_POST['back']) && preg_match('/^\?[\w=&%.\-+]*$/', $_POST['back']) ? $_POST['back'] : '');
    $flash = ['danger', 'Something went wrong. Please try again.'];

    $rr = pg_query_params($con, "SELECT r.*, m.fullname, m.email FROM goalsheet_copy_requests r
        LEFT JOIN rssimyaccount_members m ON m.associatenumber = r.requested_by WHERE r.id = $1", [$rid]);
    $req = $rr ? pg_fetch_assoc($rr) : null;
    $sheet = $req ? ipf_load_sheet($con, $req['goalsheetid']) : null;

    if ($filterstatus !== 'Active') {
        $flash = ['danger', 'Only active members can approve or reject requests.'];
    } elseif (!$req || !$sheet) {
        $flash = ['danger', 'Request not found.'];
    } elseif ($req['status'] !== 'Pending') {
        $flash = ['warning', 'This request was already ' . strtolower($req['status']) . '.'];
    } elseif (mb_strlen($remarks) > 500) {
        $flash = ['danger', 'Please keep the remarks under 500 characters.'];
    } elseif ($act === 'reject') {
        if ($remarks === '') {
            $flash = ['danger', 'Please give a reason for rejecting the request. It is shared with the appraisee.'];
        } else {
            $u = pg_query_params($con, "UPDATE goalsheet_copy_requests SET status = 'Rejected', decided_by = $1, decided_on = NOW(), remarks = $2
                WHERE id = $3 AND status = 'Pending'", [$associatenumber, $remarks, $rid]);
            if ($u && pg_affected_rows($u) === 1) {
                if (filter_var($req['email'], FILTER_VALIDATE_EMAIL)) {
                    sendEmail('goalsheet_copy_rejected', [
                        'goalsheetid'   => $h($sheet['goalsheetid']),
                        'appraisee_name' => $h($req['fullname']),
                        'appraisal'     => $h($sheet['appraisaltype'] . ' ' . str_replace('-', '–', $sheet['appraisalyear'])),
                        'remarks'       => nl2br($h($remarks)),
                    ], $req['email'], false);
                }
                $flash = ['success', 'Request #' . $rid . ' rejected. ' . $req['fullname'] . ' has been informed by email.'];
            }
        }
    } elseif ($act === 'approve') {
        try {
            $pdf = gc_build_pdf($con, $sheet, $req, (string)$fullname);
        } catch (Throwable $e) {
            error_log('[goalsheet_copy] ' . $e->getMessage());
            $pdf = '';
        }
        if ($pdf === '') {
            $flash = ['danger', 'The PDF could not be created. Please try again or contact the portal team.'];
        } else {
            $name = gc_pdf_name($sheet);
            $email = filter_var($req['email'], FILTER_VALIDATE_EMAIL) ? $req['email'] : '';
            $u = pg_query_params($con, "UPDATE goalsheet_copy_requests SET status = 'Approved', decided_by = $1, decided_on = NOW(), remarks = $2,
                    pdf = $3, pdf_name = $4, emailed_to = $5, emailed_on = CASE WHEN $5 <> '' THEN NOW() END
                WHERE id = $6 AND status = 'Pending'",
                [$associatenumber, $remarks === '' ? null : $remarks, pg_escape_bytea($con, $pdf), $name, $email, $rid]);
            if ($u && pg_affected_rows($u) === 1) {
                if ($email !== '') {
                    sendEmail('goalsheet_copy_approved', [
                        'goalsheetid'   => $h($sheet['goalsheetid']),
                        'appraisee_name' => $h($req['fullname']),
                        'appraisal'     => $h($sheet['appraisaltype'] . ' ' . str_replace('-', '–', $sheet['appraisalyear'])),
                    ], $email, false, '', [$name => $pdf]);
                    $flash = ['success', 'Request #' . $rid . ' approved. The PDF copy has been emailed to ' . $req['fullname'] . ' (' . $email . ').'];
                } else {
                    $flash = ['warning', 'Request #' . $rid . ' approved, but ' . $req['fullname'] . ' has no valid email address. Download the copy and share it with them.'];
                }
            }
        }
    }
    $_SESSION['gc_flash'] = $flash;
    header('Location: ' . $back);
    exit;
}

/* ---------------- List ---------------- */
$single = (int)($_GET['id'] ?? 0);
$status = $_GET['status'] ?? 'Pending';
if (!in_array($status, ['Pending', 'Approved', 'Rejected', 'All'], true)) $status = 'Pending';
$q = trim((string)($_GET['q'] ?? ''));

$where = [];
$params = [];
if ($single) {
    $params[] = $single;
    $where[] = 'r.id = $' . count($params);
} else {
    if ($status !== 'All') { $params[] = $status; $where[] = 'r.status = $' . count($params); }
    if ($q !== '') {
        $params[] = '%' . $q . '%';
        $n = count($params);
        $where[] = "(r.goalsheetid ILIKE \$$n OR r.requested_by ILIKE \$$n OR m.fullname ILIKE \$$n)";
    }
}
$rows = [];
$res = @pg_query_params($con, "SELECT r.id, r.goalsheetid, r.requested_by, r.purpose, r.requested_on, r.status, r.decided_by, r.decided_on, r.remarks,
        r.emailed_to, r.emailed_on, (r.pdf IS NOT NULL) AS has_pdf, m.fullname, g.appraisaltype, g.appraisalyear, g.ipf, g.ipf_response,
        d.fullname AS decided_name
    FROM goalsheet_copy_requests r
    LEFT JOIN rssimyaccount_members m ON m.associatenumber = r.requested_by
    LEFT JOIN rssimyaccount_members d ON d.associatenumber = r.decided_by
    LEFT JOIN appraisee_response g ON g.goalsheetid = r.goalsheetid
    " . ($where ? 'WHERE ' . implode(' AND ', $where) : '') . "
    ORDER BY (r.status = 'Pending') DESC, r.requested_on DESC LIMIT 300", $params);
$tableMissing = $res === false;
if ($res) $rows = pg_fetch_all($res) ?: [];

$flash = $_SESSION['gc_flash'] ?? null;
unset($_SESSION['gc_flash']);
$backQuery = $single ? '?id=' . $single : '?' . http_build_query(array_filter(['status' => $status, 'q' => $q]));
$badge = ['Pending' => 'warning text-dark', 'Approved' => 'success', 'Rejected' => 'danger'];
?>
<!doctype html>
<html lang="en">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <?php include 'includes/meta.php' ?>
    <link href="../img/favicon.ico" rel="icon">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-rbsA2VBKQhggwzxH7pPCaAqO46MgnOM80zW1RWuH61DGLwZJEdK2Kadq2F9CUG65" crossorigin="anonymous">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <link href="../assets_new/css/style.css?v=1.1.0" rel="stylesheet">
    <style>
        .gc-table td { vertical-align: middle; font-size: .9rem; }
        .gc-sub { font-size: .78rem; color: #6c757d; }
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

        <section class="section">
            <div class="card">
                <div class="card-body pt-3">
                    <?php if ($flash): ?>
                        <div class="alert alert-<?= $h($flash[0]) ?> alert-dismissible fade show"><?= $h($flash[1]) ?><button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button></div>
                    <?php endif; ?>
                    <?php if ($tableMissing): ?>
                        <div class="alert alert-danger">The requests table is missing. Please run <code>migrations/goalsheet_copy_requests.sql</code>.</div>
                    <?php endif; ?>

                    <div class="d-flex flex-wrap gap-3 align-items-start mb-3">
                        <p class="text-muted small mb-0 flex-grow-1" style="max-width:640px">Appraisees can ask for a PDF copy of their goal sheet once the IPF is released; HR is told at info@rssi.in. Approving creates the PDF, emails it to the appraisee and keeps it for download (also from IPF Management). Use <strong>Preview</strong> to check the copy before approving.</p>
                        <form method="get" action="goalsheet_copy_download.php" class="border rounded p-2 bg-light" style="min-width:300px">
                            <label for="gcSheet" class="form-label small fw-semibold mb-1"><i class="bi bi-file-earmark-pdf"></i> Download any goal sheet as PDF</label>
                            <div class="input-group input-group-sm">
                                <input type="text" class="form-control" name="sheet" id="gcSheet" placeholder="Goal sheet ID" required pattern="[A-Za-z0-9_-]+">
                                <button class="btn btn-outline-primary">Download</button>
                            </div>
                            <div class="form-text small mb-0">No approval needed. Nothing is emailed or saved.</div>
                        </form>
                    </div>

                    <?php if ($single): ?>
                        <div class="mb-3"><a href="goalsheet_copy_approval.php" class="btn btn-sm btn-outline-secondary"><i class="bi bi-list-ul"></i> Show all requests</a></div>
                    <?php else: ?>
                        <form method="get" class="row g-2 align-items-end mb-3">
                            <div class="col-sm-3 col-lg-2">
                                <label class="form-label small mb-1" for="status">Status</label>
                                <select class="form-select form-select-sm" name="status" id="status">
                                    <?php foreach (['Pending', 'Approved', 'Rejected', 'All'] as $s): ?><option <?= $s === $status ? 'selected' : '' ?>><?= $s ?></option><?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-sm-5 col-lg-4">
                                <label class="form-label small mb-1" for="q">Goal sheet ID or associate</label>
                                <input type="search" class="form-control form-control-sm" name="q" id="q" value="<?= $h($q) ?>" placeholder="ID, associate number or name">
                            </div>
                            <div class="col-auto"><button class="btn btn-sm btn-primary"><i class="bi bi-search"></i> Search</button></div>
                        </form>
                    <?php endif; ?>

                    <div class="table-responsive">
                        <table class="table gc-table">
                            <thead class="table-light">
                                <tr>
                                    <th>#</th>
                                    <th>Goal sheet</th>
                                    <th>Appraisee</th>
                                    <th>Purpose</th>
                                    <th>Requested on</th>
                                    <th>Status</th>
                                    <th class="text-end">Action</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($rows as $r): ?>
                                    <tr>
                                        <td><?= (int)$r['id'] ?></td>
                                        <td>
                                            <div><?= $h($r['goalsheetid']) ?></div>
                                            <div class="gc-sub"><?= $h(trim($r['appraisaltype'] . ' ' . $r['appraisalyear'])) ?><?= $r['ipf'] !== null && $r['ipf'] !== '' ? ' · IPF ' . $h($r['ipf']) : '' ?></div>
                                        </td>
                                        <td><?= $h($r['fullname'] ?: $r['requested_by']) ?><div class="gc-sub"><?= $h($r['requested_by']) ?></div></td>
                                        <td><?= $r['purpose'] ? $h($r['purpose']) : '<span class="text-muted">-</span>' ?></td>
                                        <td><?= $h(date('d/m/Y, g:i A', strtotime($r['requested_on']))) ?></td>
                                        <td>
                                            <span class="badge bg-<?= $badge[$r['status']] ?? 'secondary' ?>"><?= $h($r['status']) ?></span>
                                            <?php if ($r['status'] !== 'Pending'): ?>
                                                <div class="gc-sub"><?= $h(($r['decided_name'] ?: $r['decided_by']) . ', ' . date('d/m/Y', strtotime($r['decided_on']))) ?></div>
                                                <?php if ($r['remarks']): ?><div class="gc-sub" title="Remarks"><i class="bi bi-chat-left-text"></i> <?= $h($r['remarks']) ?></div><?php endif; ?>
                                                <?php if ($r['status'] === 'Approved'): ?><div class="gc-sub"><?= $r['emailed_to'] ? '<i class="bi bi-envelope-check"></i> Emailed to ' . $h($r['emailed_to']) : '<span class="text-danger">Not emailed (no email address)</span>' ?></div><?php endif; ?>
                                            <?php endif; ?>
                                        </td>
                                        <td class="text-end text-nowrap">
                                            <?php if ($r['status'] === 'Pending'): ?>
                                                <a class="btn btn-sm btn-outline-secondary" target="_blank" rel="noopener" href="goalsheet_copy_download.php?preview=<?= (int)$r['id'] ?>"><i class="bi bi-eye"></i> Preview</a>
                                                <button type="button" class="btn btn-sm btn-success gc-act" data-act="approve" data-id="<?= (int)$r['id'] ?>" data-who="<?= $h($r['fullname'] ?: $r['requested_by']) ?>"><i class="bi bi-check2"></i> Approve</button>
                                                <button type="button" class="btn btn-sm btn-outline-danger gc-act" data-act="reject" data-id="<?= (int)$r['id'] ?>" data-who="<?= $h($r['fullname'] ?: $r['requested_by']) ?>"><i class="bi bi-x-lg"></i> Reject</button>
                                            <?php elseif ($r['status'] === 'Approved' && $r['has_pdf'] === 't'): ?>
                                                <a class="btn btn-sm btn-outline-primary" href="goalsheet_copy_download.php?id=<?= (int)$r['id'] ?>"><i class="bi bi-file-earmark-pdf"></i> Download</a>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                                <?php if (!$rows && !$tableMissing): ?>
                                    <tr><td colspan="7" class="text-center text-muted py-4"><?= $single ? 'Request not found.' : 'No ' . ($status === 'All' ? '' : strtolower($status) . ' ') . 'requests.' ?></td></tr>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </section>
    </main>

    <!-- Approve / reject -->
    <div class="modal fade" id="gcModal" tabindex="-1" aria-labelledby="gcTitle" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <form method="post" class="modal-content" id="gcForm">
                <div class="modal-header">
                    <h5 class="modal-title" id="gcTitle">Approve request</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <input type="hidden" name="id" id="gcId">
                    <input type="hidden" name="action" id="gcAct">
                    <input type="hidden" name="back" value="<?= $h($backQuery) ?>">
                    <p class="mb-2" id="gcText"></p>
                    <label for="gcRemarks" class="form-label small fw-semibold" id="gcLabel">Remarks</label>
                    <textarea class="form-control" name="remarks" id="gcRemarks" rows="3" maxlength="500"></textarea>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-success" id="gcSubmit">Approve and email</button>
                </div>
            </form>
        </div>
    </div>

    <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/js/bootstrap.bundle.min.js" integrity="sha384-kenU1KFdBIe4zVF0s0G1M5b4hcpxyD9F7jL+jjXkk+Q2h455rYXK/7HAuoJl+0I4" crossorigin="anonymous"></script>
    <script src="../assets_new/js/main.js"></script>
    <script>
        (function() {
            const m = document.getElementById('gcModal');
            if (!m) return;
            const $ = id => document.getElementById(id);
            document.addEventListener('click', e => {
                const b = e.target.closest('.gc-act');
                if (!b) return;
                const approve = b.dataset.act === 'approve';
                $('gcId').value = b.dataset.id;
                $('gcAct').value = b.dataset.act;
                $('gcRemarks').value = '';
                $('gcRemarks').required = !approve;
                $('gcTitle').textContent = (approve ? 'Approve' : 'Reject') + ' request #' + b.dataset.id;
                $('gcText').textContent = approve
                    ? 'A PDF copy of the goal sheet will be created and emailed to ' + b.dataset.who + '.'
                    : b.dataset.who + ' will be told by email that the request was not approved, with your reason.';
                $('gcLabel').textContent = approve ? 'Remarks (optional, internal)' : 'Reason (shared with the appraisee)';
                $('gcSubmit').className = 'btn ' + (approve ? 'btn-success' : 'btn-danger');
                $('gcSubmit').textContent = approve ? 'Approve and email' : 'Reject';
                $('gcSubmit').disabled = false;
                bootstrap.Modal.getOrCreateInstance(m).show();
            });
            $('gcForm').addEventListener('submit', e => {
                if ($('gcRemarks').required && !$('gcRemarks').value.trim()) { e.preventDefault(); $('gcRemarks').focus(); return; }
                $('gcSubmit').disabled = true;
                $('gcSubmit').innerHTML = '<span class="spinner-border spinner-border-sm"></span> Please wait...';
            });
        })();
    </script>
</body>

</html>
