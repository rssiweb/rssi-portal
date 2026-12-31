<?php
require_once __DIR__ . "/../../bootstrap.php";
include("../../util/login_util.php");
require_once __DIR__ . "/../../util/ui_util.php";
require_once __DIR__ . "/../../util/item_donation.php";

if (!isLoggedIn("aid")) {
    $_SESSION["login_redirect"] = $_SERVER["PHP_SELF"];
    $_SESSION["login_redirect_params"] = $_GET;
    header("Location: index.php");
    exit;
}
validation();
date_default_timezone_set('Asia/Kolkata');

/*
 * Item donations – forms sent from rssi.in/donation-portal (Items). Admin and Offline Manager can:
 *   fix the item list themselves (logged), ask the donor for changes (email with a private link to their own form),
 *   approve (received by + date -> PDF copy emailed, donor saved in donation_userdata), decline (with reason),
 *   resend the last email, or send a ready WhatsApp message (with the PDF / status link).
 * Who can open the page is set in the Access Panel. Util: util/item_donation.php. Tables: migrations/item_donations.sql.
 */
$h = fn($v) => htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');
$canAct = in_array($role ?? '', ['Admin', 'Offline Manager'], true);
$me = (string)$associatenumber;
$isAdmin = ($role ?? '') === 'Admin';   // only Admin can record someone else as the receiver
$ready = idn_ready($con);
$dt = fn($d) => $d ? date('j M Y, g:i a', strtotime($d)) : '–';
$dd = fn($d) => $d ? date('j M Y', strtotime($d)) : '–';

/* ------------------------------------------------------------ PDF (Admin / Offline Manager, or anyone with the page) */
if ($ready && isset($_GET['pdf'])) {
    $d = idn_get($con, (int)$_GET['pdf']);
    if (!$d || $d['status'] !== 'approved') { http_response_code(404); exit('Not available.'); }
    $n = idn_names($con, [$d['received_by'], $d['approved_by']]);
    $pdf = idn_pdf($d, $n[$d['received_by']] ?? '', $n[$d['approved_by']] ?? '');
    header('Content-Type: application/pdf');
    header('Content-Disposition: inline; filename="Item donation ' . $d['ref'] . '.pdf"');
    echo $pdf;
    exit;
}

/* ------------------------------------------------------------ actions */
if ($ready && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $id = (int)($_POST['id'] ?? 0);
    $act = (string)($_POST['act'] ?? '');
    if ($act === 'wa_log') {   // WhatsApp opened: just note it
        header('Content-Type: application/json');
        if ($canAct && $id) idn_log($con, $id, $me, 'whatsapp');
        echo json_encode(['ok' => $canAct]);
        exit;
    }
    $back = function (string $msg, bool $ok) use ($id) {
        $_SESSION['idn_flash'] = [$ok, $msg];
        header('Location: item_donations.php?id=' . $id);
        exit;
    };
    if (!$canAct) $back('Only Admin and Offline Manager can do this.', false);
    $d = idn_get($con, $id);
    if (!$d) $back('Donation not found.', false);
    $note = trim(mb_substr((string)($_POST['note'] ?? ''), 0, 1000));

    if ($act === 'edit_items') {
        if (in_array($d['status'], ['approved', 'rejected'], true)) $back('This donation is closed.', false);
        $items = [];
        foreach ((array)($_POST['it_item'] ?? []) as $i => $name) {
            $name = trim(mb_substr((string)$name, 0, 120));
            if ($name === '') continue;
            $items[] = ['item' => $name, 'qty' => trim(mb_substr((string)($_POST['it_qty'][$i] ?? ''), 0, 20)) ?: '1',
                        'condition' => in_array($_POST['it_cond'][$i] ?? '', IDN_CONDITIONS, true) ? $_POST['it_cond'][$i] : 'Good'];
        }
        if (!$items) $back('Keep at least one item.', false);
        $before = idn_items_text($d['items']); $after = idn_items_text($items);
        if ($before === $after) $back('Nothing changed.', true);
        pg_query_params($con, "UPDATE item_donations SET items = $2::jsonb WHERE id = $1", [$id, json_encode($items, JSON_UNESCAPED_UNICODE)]);
        idn_log($con, $id, $me, 'edited', $note, ['from' => $before, 'to' => $after]);
        $back('Item list updated.', true);
    }
    if ($act === 'changes') {
        if ($d['status'] !== 'pending' && $d['status'] !== 'changes') $back('Only open forms can be sent back.', false);
        if (mb_strlen($note) < 5) $back('Please write what the donor should change.', false);
        pg_query_params($con, "UPDATE item_donations SET status = 'changes', review_note = $2, edit_token = $3 WHERE id = $1", [$id, $note, idn_token()]);
        idn_log($con, $id, $me, 'changes', $note);
        idn_email($con, idn_get($con, $id), 'changes');
        $back('Sent back to the donor with your note. They got an email with a link to their form.', true);
    }
    if ($act === 'approve') {
        if ($d['status'] !== 'pending') $back('Only forms waiting for review can be approved.', false);
        $rb = $isAdmin ? trim((string)($_POST['received_by'] ?? '')) : $me; $ro = (string)($_POST['received_on'] ?? '');
        if ($rb === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $ro) || $ro > date('Y-m-d')) $back('Please choose who received the items and when (not a future date).', false);
        $rbr = preg_replace('/\D/', '', (string)($_POST['received_branch'] ?? ''));
        if ($rbr === '' || !isset(idn_centres($con)[$rbr])) $back('Please choose the centre where the items were received.', false);
        pg_query($con, 'BEGIN');
        $ok = pg_query_params($con, "UPDATE item_donations SET status = 'approved', received_by = $2, received_on = $3, approved_by = $4, approved_at = now(), edit_token = NULL,
                pdf_token = COALESCE(pdf_token, $5), received_branch = $6::int WHERE id = $1 AND status = 'pending'", [$id, $rb, $ro, $me, idn_token(), $rbr]);
        // the donor is saved for next time (money and item donations share donation_userdata)
        $addr = trim($d['address'] . ', ' . implode(', ', array_filter([$d['city'], $d['state']])) . ($d['pin'] ? ' - ' . $d['pin'] : ''), ', ');
        $ex = pg_query_params($con, "SELECT 1 FROM donation_userdata WHERE right(regexp_replace(tel::text, '\\D', '', 'g'), 10) = $1 LIMIT 1", [$d['phone']]);
        if ($ok && $ex && !pg_num_rows($ex)) $ok = pg_query_params($con, "INSERT INTO donation_userdata (fullname, email, tel, postaladdress) VALUES ($1, $2, $3, $4)", [$d['name'], $d['email'], $d['phone'], $addr]);
        elseif ($ok && $d['profile_updated'] === 't') $ok = pg_query_params($con, "UPDATE donation_userdata SET fullname = $2, email = $3, postaladdress = $4 WHERE right(regexp_replace(tel::text, '\\D', '', 'g'), 10) = $1", [$d['phone'], $d['name'], $d['email'], $addr]);
        if (!$ok) { pg_query($con, 'ROLLBACK'); $back('Could not approve. Nothing was changed.', false); }
        pg_query($con, 'COMMIT');
        idn_log($con, $id, $me, 'approved', 'Received by ' . (idn_names($con, [$rb])[$rb] ?? $rb) . ' on ' . date('j M Y', strtotime($ro)) . ($note !== '' ? ' – ' . $note : ''));
        idn_email($con, idn_get($con, $id), 'approved');
        $back('Approved. The PDF copy was emailed to ' . $d['email'] . '.', true);
    }
    if ($act === 'reject') {
        if (in_array($d['status'], ['approved', 'rejected'], true)) $back('This donation is closed.', false);
        if (mb_strlen($note) < 5) $back('Please give the reason.', false);
        pg_query_params($con, "UPDATE item_donations SET status = 'rejected', reject_reason = $2, edit_token = NULL WHERE id = $1", [$id, $note]);
        idn_log($con, $id, $me, 'rejected', $note);
        idn_email($con, idn_get($con, $id), 'rejected');
        $back('Marked as not accepted. The donor was emailed the reason.', true);
    }
    if ($act === 'resend') {
        $kind = ['pending' => 'received', 'changes' => 'changes', 'approved' => 'approved', 'rejected' => 'rejected'][$d['status']];
        idn_email($con, $d, $kind);
        idn_log($con, $id, $me, 'resent', ucfirst($kind) . ' email');
        $back('Email sent again to ' . $d['email'] . '.', true);
    }
    $back('Unknown action.', false);
}
$flash = $_SESSION['idn_flash'] ?? null;
unset($_SESSION['idn_flash']);

/* ------------------------------------------------------------ data */
$tab = in_array($_GET['tab'] ?? '', ['pending', 'changes', 'approved', 'rejected', 'all'], true) ? $_GET['tab'] : 'pending';
$find = trim(mb_substr((string)($_GET['q'] ?? ''), 0, 60));
$cnt = ['pending' => 0, 'changes' => 0, 'approved' => 0, 'rejected' => 0, 'all' => 0];
$rows = []; $one = null; $people = [];
if ($ready) {
    foreach (pg_fetch_all(pg_query($con, "SELECT status, COUNT(*) AS n FROM item_donations GROUP BY status")) ?: [] as $x) { $cnt[$x['status']] = (int)$x['n']; $cnt['all'] += (int)$x['n']; }
    if (isset($_GET['id'])) $one = idn_get($con, (int)$_GET['id']);
    if (!$one) {
        $p = []; $w = 'true';
        if ($tab !== 'all') { $p[] = $tab; $w = 'status = $1'; }
        if ($find !== '') { $p[] = $find; $n = count($p); $w .= " AND (ref ILIKE '%' || \$$n || '%' OR name ILIKE '%' || \$$n || '%' OR phone LIKE '%' || \$$n || '%' OR email ILIKE '%' || \$$n || '%' OR items::text ILIKE '%' || \$$n || '%')"; }
        $r = pg_query_params($con, "SELECT id FROM item_donations WHERE $w ORDER BY CASE WHEN status IN ('pending', 'changes') THEN created_at END ASC NULLS LAST, created_at DESC LIMIT 300", $p);
        foreach (pg_fetch_all($r) ?: [] as $x) $rows[] = idn_get($con, (int)$x['id']);
    } else {
        $people = pg_fetch_all(pg_query_params($con, $isAdmin ? "SELECT associatenumber, fullname FROM rssimyaccount_members WHERE filterstatus = 'Active' OR associatenumber = $1 ORDER BY fullname"
            : "SELECT associatenumber, fullname FROM rssimyaccount_members WHERE associatenumber = $1", [$me])) ?: [];
    }
}
$names = $one ? idn_names($con, array_merge([$one['received_by'], $one['approved_by']], array_column($one['history'], 'by'))) : [];
$who = fn($id) => $id === 'donor' ? 'Donor' : ($names[$id] ?? $id);
$waLink = function (array $d): string {
    $ph = '91' . $d['phone'];
    $msg = 'Dear ' . $d['name'] . ",\n";
    if ($d['status'] === 'approved') $msg .= "Thank you for your item donation (ref. {$d['ref']}). We have received the items. Your copy of the donation form: " . idn_pdf_url($d);
    elseif ($d['status'] === 'changes') $msg .= "Thank you for your item donation form (ref. {$d['ref']}). Please update it here: " . idn_edit_url($d) . "\nWhat to change: " . $d['review_note'];
    elseif ($d['status'] === 'rejected') $msg .= "Thank you for your item donation form (ref. {$d['ref']}). We are unable to accept it at this time: " . $d['reject_reason'];
    else $msg .= "Thank you for your item donation form (ref. {$d['ref']}). We will be in touch soon. Track it here: " . idn_track_url($d);
    return 'https://wa.me/' . $ph . '?text=' . rawurlencode($msg . "\n\n– RSSI NGO");
};
$actLabel = ['submitted' => 'Form submitted', 'resubmitted' => 'Donor sent the corrected form', 'edited' => 'Item list edited', 'changes' => 'Changes requested', 'approved' => 'Approved', 'rejected' => 'Not accepted', 'resent' => 'Email resent', 'whatsapp' => 'WhatsApp message opened'];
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
        .idn-bar { display: flex; gap: 8px; padding: 12px 16px; align-items: center; flex-wrap: wrap; }
        .idn-bar input { max-width: 320px; }
        .ui-t td .meta, .meta { font-size: .76rem; color: var(--rm-sub); }
        .idn-items { font-size: .84rem; max-width: 340px; }
        .idn-grid { display: grid; grid-template-columns: minmax(0, 1.5fr) minmax(0, 1fr); gap: 16px; }
        @media (max-width: 991px) { .idn-grid { grid-template-columns: 1fr; } }
        .idn-sec { padding: 14px 18px; border-top: 1px solid #f0f2f6; } .idn-sec:first-child { border-top: 0; }
        .idn-sec h3 { font-size: .8rem; text-transform: uppercase; letter-spacing: .04em; color: var(--rm-sub); margin: 0 0 8px; font-weight: 700; }
        .idn-kv { display: grid; grid-template-columns: 150px minmax(0, 1fr); gap: 4px 12px; font-size: .88rem; }
        .idn-kv span { color: var(--rm-sub); }
        .idn-tl { list-style: none; margin: 0; padding: 0; font-size: .82rem; }
        .idn-tl li { padding: 6px 0 6px 16px; border-left: 2px solid #e3e8f0; position: relative; }
        .idn-tl li::before { content: ''; position: absolute; left: -5px; top: 11px; width: 8px; height: 8px; border-radius: 50%; background: #9ab8f0; }
        .idn-tl .meta { display: block; }
        .idn-act .btn { width: 100%; justify-content: center; display: flex; gap: 6px; align-items: center; margin-bottom: 8px; }
        .idn-note { background: #fff8e6; border-left: 3px solid #f0a92e; border-radius: 6px; padding: 8px 12px; font-size: .86rem; }
        .idn-edit td { padding: 4px 6px !important; }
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
            <?php if ($flash): ?><div class="alert alert-<?= $flash[0] ? 'success' : 'danger' ?> alert-dismissible fade show"><?= $h($flash[1]) ?><button type="button" class="btn-close" data-bs-dismiss="alert"></button></div><?php endif; ?>
            <?php if (!$ready): ?><div class="alert alert-warning">Please run <code>migrations/item_donations.sql</code> to start taking item donations.</div><?php endif; ?>

            <?php if ($one): $d = $one; $closed = in_array($d['status'], ['approved', 'rejected'], true); ?>
                <a href="item_donations.php?tab=<?= $h($d['status']) ?>" class="btn btn-sm btn-light mb-3"><i class="bi bi-arrow-left"></i> All item donations</a>
                <div class="idn-grid">
                    <div class="ui-card">
                        <div class="idn-sec d-flex align-items-center gap-2 flex-wrap">
                            <h2 class="h5 m-0"><?= $h($d['ref']) ?></h2>
                            <span class="rm-pill <?= IDN_STATUS[$d['status']][1] ?>"><?= IDN_STATUS[$d['status']][0] ?></span>
                            <span class="meta ms-auto">Received <?= $h($dt($d['created_at'])) ?> · <?= $d['donor_type'] === 'returning' ? 'Returning donor' : 'First-time donor' ?><?= $d['profile_updated'] === 't' ? ' · updated their details' : '' ?></span>
                        </div>
                        <?php if ($d['status'] === 'changes'): ?><div class="idn-sec"><div class="idn-note"><b>Waiting for the donor to correct:</b> <?= nl2br($h($d['review_note'])) ?></div></div><?php endif; ?>
                        <?php if ($d['status'] === 'rejected'): ?><div class="idn-sec"><div class="idn-note" style="background:#f6f7f9;border-color:#9aa3af"><b>Reason:</b> <?= nl2br($h($d['reject_reason'])) ?></div></div><?php endif; ?>
                        <div class="idn-sec"><h3>Donor</h3>
                            <div class="idn-kv">
                                <span>Name</span><div><b><?= $h($d['name']) ?></b><?= $d['company'] ? ' · ' . $h($d['company']) : '' ?></div>
                                <span>Phone</span><div><?= $h($d['phone']) ?></div>
                                <span>Email</span><div><?= $h($d['email']) ?></div>
                                <span>Address</span><div><?= $h($d['address']) ?><br><?= $h(implode(', ', array_filter([$d['city'], $d['state']]))) ?><?= $d['pin'] ? ' – ' . $h($d['pin']) : '' ?></div>
                            </div></div>
                        <div class="idn-sec"><h3 class="d-flex">Items <?php if ($canAct && !$closed): ?><button type="button" class="btn btn-sm btn-link p-0 ms-auto text-decoration-none" id="editItemsBtn"><i class="bi bi-pencil"></i> Edit items</button><?php endif; ?></h3>
                            <div id="itemsView"><table class="ui-t"><thead><tr><th>#</th><th>Item</th><th>Quantity</th><th>Condition</th></tr></thead><tbody>
                                <?php foreach ($d['items'] as $i => $it): ?><tr><td><?= $i + 1 ?></td><td><?= $h($it['item']) ?></td><td><?= $h($it['qty']) ?></td><td><?= $h($it['condition']) ?></td></tr><?php endforeach; ?>
                            </tbody></table></div>
                            <?php if ($canAct && !$closed): ?>
                                <form method="post" id="itemsEdit" hidden>
                                    <input type="hidden" name="id" value="<?= (int)$d['id'] ?>"><input type="hidden" name="act" value="edit_items">
                                    <table class="ui-t idn-edit"><thead><tr><th>Item</th><th style="width:110px">Quantity</th><th style="width:130px">Condition</th><th></th></tr></thead><tbody id="itRows">
                                        <?php foreach ($d['items'] as $it): ?><tr><td><input class="form-control form-control-sm" name="it_item[]" value="<?= $h($it['item']) ?>" maxlength="120"></td><td><input class="form-control form-control-sm" name="it_qty[]" value="<?= $h($it['qty']) ?>" maxlength="20"></td>
                                            <td><select class="form-select form-select-sm" name="it_cond[]"><?php foreach (IDN_CONDITIONS as $c): ?><option <?= $c === $it['condition'] ? 'selected' : '' ?>><?= $c ?></option><?php endforeach; ?></select></td><td><button type="button" class="btn btn-sm btn-light it-rm" title="Remove"><i class="bi bi-x"></i></button></td></tr><?php endforeach; ?>
                                    </tbody></table>
                                    <div class="d-flex gap-2 mt-2 flex-wrap"><button type="button" class="btn btn-sm btn-light" id="itAdd"><i class="bi bi-plus"></i> Add item</button>
                                        <input class="form-control form-control-sm" name="note" placeholder="Why (optional), e.g. 8 bags arrived, not 10" maxlength="300" style="max-width:320px">
                                        <button class="btn btn-sm btn-primary ms-auto">Save items</button><button type="button" class="btn btn-sm btn-light" id="itCancel">Cancel</button></div>
                                    <div class="meta mt-1">Your change is saved in the history, and the PDF uses the corrected list.</div>
                                </form>
                            <?php endif; ?>
                            <?php if ($d['notes']): ?><div class="mt-2 small"><span class="meta">Notes:</span> <?= nl2br($h($d['notes'])) ?></div><?php endif; ?>
                        </div>
                        <div class="idn-sec"><h3>Timeline and delivery</h3>
                            <div class="idn-kv">
                                <span>Restrictions & timeline</span><div><?= $d['restrictions'] ? nl2br($h($d['restrictions'])) : '–' ?></div>
                                <span>Centre</span><div><?= $d['branch_name'] !== '' ? $h($d['branch_name']) : '<span class="meta">Not given</span>' ?></div>
                                <span>Delivery</span><div><?= $d['delivery'] === 'pickup' ? '<b>Pick-up requested</b> on ' . $h($dd($d['pickup_date'])) . ($d['pickup_address'] ? '<br>' . $h($d['pickup_address']) : '') : 'Donor will drop the items' ?></div>
                                <span>Signature</span><div><?= $h($d['signature_name']) ?> <span class="meta">(typed, details confirmed)</span></div>
                                <?php if ($d['status'] === 'approved'): ?><span>Received</span><div><?= $h($names[$d['received_by']] ?? $d['received_by']) ?><?= $d['received_branch_name'] !== '' ? ' at ' . $h($d['received_branch_name']) : '' ?> on <?= $h($dd($d['received_on'])) ?> · approved by <?= $h($names[$d['approved_by']] ?? $d['approved_by']) ?></div><?php endif; ?>
                            </div></div>
                    </div>

                    <div>
                        <?php if ($canAct): ?>
                            <div class="ui-card mb-3 p-3 idn-act">
                                <?php if ($d['status'] === 'pending'): ?>
                                    <button class="btn btn-success" data-bs-toggle="modal" data-bs-target="#mApprove"><i class="bi bi-check2-circle"></i> Approve – items received</button>
                                    <button class="btn btn-light" data-bs-toggle="modal" data-bs-target="#mChanges"><i class="bi bi-arrow-return-left"></i> Ask the donor to change something</button>
                                <?php elseif ($d['status'] === 'changes'): ?>
                                    <button class="btn btn-light" data-bs-toggle="modal" data-bs-target="#mChanges"><i class="bi bi-pencil-square"></i> Change the note to the donor</button>
                                <?php endif; ?>
                                <?php if ($d['status'] === 'approved'): ?><a class="btn btn-primary" href="item_donations.php?pdf=<?= (int)$d['id'] ?>" target="_blank"><i class="bi bi-file-earmark-pdf"></i> View PDF copy</a><?php endif; ?>
                                <form method="post" class="m-0"><input type="hidden" name="id" value="<?= (int)$d['id'] ?>"><input type="hidden" name="act" value="resend"><button class="btn btn-light js-busy"><i class="bi bi-envelope"></i> Resend <?= ['pending' => 'acknowledgement', 'changes' => 'change request', 'approved' => 'PDF email', 'rejected' => 'decline email'][$d['status']] ?></button></form>
                                <a class="btn btn-light js-wa" href="<?= $h($waLink($d)) ?>" target="_blank" rel="noopener" data-id="<?= (int)$d['id'] ?>"><i class="bi bi-whatsapp text-success"></i> WhatsApp the donor</a>
                                <?php if (!$closed): ?><button class="btn btn-outline-danger btn-sm" data-bs-toggle="modal" data-bs-target="#mReject">Not accepting these items</button><?php endif; ?>
                                <div class="meta text-center"><?= (int)$d['emails_sent'] ?> email<?= (int)$d['emails_sent'] === 1 ? '' : 's' ?> sent<?= $d['last_emailed_at'] ? ' · last ' . $h($dt($d['last_emailed_at'])) : '' ?></div>
                            </div>
                        <?php endif; ?>
                        <div class="ui-card p-3"><h3 class="h6">History</h3>
                            <ul class="idn-tl">
                                <?php foreach (array_reverse($d['history']) as $x): ?>
                                    <li><b><?= $h($actLabel[$x['action']] ?? $x['action']) ?></b> <span class="meta"><?= $h($dt($x['at'])) ?> · <?= $h($who($x['by'])) ?></span>
                                        <?php if (!empty($x['note'])): ?><div class="small"><?= nl2br($h($x['note'])) ?></div><?php endif; ?>
                                        <?php if (!empty($x['changes'])): ?><div class="meta">From: <?= $h($x['changes']['from']) ?><br>To: <?= $h($x['changes']['to']) ?></div><?php endif; ?></li>
                                <?php endforeach; ?>
                            </ul></div>
                    </div>
                </div>

                <?php if ($canAct): ?>
                    <div class="modal fade" id="mApprove" tabindex="-1" aria-hidden="true"><div class="modal-dialog modal-dialog-centered"><form method="post" class="modal-content">
                        <div class="modal-header"><h5 class="modal-title">Approve <?= $h($d['ref']) ?></h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
                        <div class="modal-body"><input type="hidden" name="id" value="<?= (int)$d['id'] ?>"><input type="hidden" name="act" value="approve">
                            <p class="small text-secondary">The donor gets an email with the PDF copy of the form, including these details.</p>
                            <div class="row g-2"><div class="col-7"><label class="form-label">Received by *</label><?php if ($isAdmin): ?><select class="form-select" name="received_by" required><option value="">Choose…</option><?php foreach ($people as $p): ?><option value="<?= $h($p['associatenumber']) ?>" <?= $p['associatenumber'] === $me ? 'selected' : '' ?>><?= $h($p['fullname']) ?></option><?php endforeach; ?></select><?php else: ?><input type="text" class="form-control" value="<?= $h($people[0]['fullname'] ?? $me) ?>" readonly><input type="hidden" name="received_by" value="<?= $h($me) ?>"><?php endif; ?></div>
                                <div class="col-5"><label class="form-label">Received on *</label><input type="date" class="form-control" name="received_on" value="<?= date('Y-m-d') ?>" max="<?= date('Y-m-d') ?>" required></div>
                                <div class="col-12"><label class="form-label">Received at (centre) *</label><select class="form-select" name="received_branch" required><option value="">Choose…</option><?php foreach (idn_centres($con) as $cid => $cn): ?><option value="<?= $h($cid) ?>" <?= (string)$d['branch'] === (string)$cid ? 'selected' : '' ?>><?= $h($cn) ?><?= (string)$d['branch'] === (string)$cid ? ' (chosen by the donor)' : '' ?></option><?php endforeach; ?></select></div>
                                <div class="col-12"><label class="form-label">Remarks <span class="ui-sub">(optional, kept in history)</span></label><input class="form-control" name="note" maxlength="300"></div></div>
                            <?php if (count($d['items'])): ?><p class="small mt-2 mb-0">Items: <?= $h(idn_items_text($d['items'])) ?>. If something is different, close this and use <b>Edit items</b> first.</p><?php endif; ?></div>
                        <div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button class="btn btn-success js-busy">Approve and email PDF</button></div>
                    </form></div></div>
                    <div class="modal fade" id="mChanges" tabindex="-1" aria-hidden="true"><div class="modal-dialog modal-dialog-centered"><form method="post" class="modal-content">
                        <div class="modal-header"><h5 class="modal-title">Ask the donor to change something</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
                        <div class="modal-body"><input type="hidden" name="id" value="<?= (int)$d['id'] ?>"><input type="hidden" name="act" value="changes">
                            <p class="small text-secondary">They get an email with your note and a private link that opens their own form, already filled in. They change only what is needed.</p>
                            <label class="form-label">What should they change? *</label><textarea class="form-control" name="note" rows="3" maxlength="1000" required placeholder="e.g. Please add the sizes of the school shoes."><?= $d['status'] === 'changes' ? $h($d['review_note']) : '' ?></textarea></div>
                        <div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button class="btn btn-primary js-busy">Send to donor</button></div>
                    </form></div></div>
                    <div class="modal fade" id="mReject" tabindex="-1" aria-hidden="true"><div class="modal-dialog modal-dialog-centered"><form method="post" class="modal-content">
                        <div class="modal-header"><h5 class="modal-title">Not accepting these items</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
                        <div class="modal-body"><input type="hidden" name="id" value="<?= (int)$d['id'] ?>"><input type="hidden" name="act" value="reject">
                            <label class="form-label">Reason (emailed to the donor) *</label><textarea class="form-control" name="note" rows="3" maxlength="1000" required placeholder="e.g. We are not able to use used electronics at the moment."></textarea></div>
                        <div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button class="btn btn-danger js-busy">Send and close</button></div>
                    </form></div></div>
                <?php endif; ?>

            <?php elseif ($ready): ?>
                <div class="ui-card mb-3">
                    <div class="ui-tabs">
                        <?php foreach (['pending' => 'Waiting for review', 'changes' => 'Changes requested', 'approved' => 'Approved', 'rejected' => 'Not accepted', 'all' => 'All'] as $k => $l): ?>
                            <a href="?tab=<?= $k ?>" class="<?= $tab === $k ? 'on' : '' ?>"><?= $l ?> <span class="ui-sub"><?= $cnt[$k] ?></span></a>
                        <?php endforeach; ?>
                        <?php require_once __DIR__ . '/config/menu_config.php'; if (MenuConfig::canAccessPage('item_donation_settings.php')): ?><a href="item_donation_settings.php" class="ms-auto" title="What the public form offers"><i class="bi bi-gear"></i> Settings</a><?php endif; ?>
                    </div>
                    <form method="get" class="idn-bar"><input type="hidden" name="tab" value="<?= $h($tab) ?>">
                        <input type="search" class="form-control" name="q" value="<?= $h($find) ?>" placeholder="Ref, donor, phone, email or item">
                        <button class="btn btn-light"><i class="bi bi-search"></i></button>
                        <span class="ui-sub ms-auto">Donors fill the form at <a href="https://www.rssi.in/donation-portal" target="_blank">rssi.in/donation-portal</a> → Items</span>
                    </form>
                    <?php if (!$rows): ?><div class="rm-empty py-5"><i class="bi bi-box-seam d-block mb-2" style="font-size:2rem"></i>No item donations here.</div>
                    <?php else: ?>
                        <div class="table-responsive"><table class="ui-t">
                            <thead><tr><th>Ref</th><th>Received</th><th>Donor</th><th>Items</th><th>Centre</th><th>Delivery</th><th>Status</th><th></th></tr></thead>
                            <tbody>
                                <?php foreach ($rows as $d): ?>
                                    <tr><td><a href="?id=<?= (int)$d['id'] ?>"><b><?= $h($d['ref']) ?></b></a></td>
                                        <td><?= $h($dd($d['created_at'])) ?></td>
                                        <td><?= $h($d['name']) ?><div class="meta"><?= $h($d['phone']) ?> · <?= $h($d['city'] ?: '') ?></div></td>
                                        <td class="idn-items"><?= $h(mb_strimwidth(idn_items_text($d['items']), 0, 90, '…')) ?></td>
                                        <td><?= $h(($d['received_branch_name'] ?: $d['branch_name']) ?: '–') ?></td>
                                        <td><?= $d['delivery'] === 'pickup' ? 'Pick-up · ' . $h($dd($d['pickup_date'])) : 'Drop-off' ?></td>
                                        <td><span class="rm-pill <?= IDN_STATUS[$d['status']][1] ?>"><?= IDN_STATUS[$d['status']][0] ?></span></td>
                                        <td><a class="btn btn-sm btn-light" href="?id=<?= (int)$d['id'] ?>">Open</a></td></tr>
                                <?php endforeach; ?>
                            </tbody></table></div>
                    <?php endif; ?>
                </div>
            <?php endif; ?>
        </section>
    </main>

    <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script src="../assets_new/js/main.js"></script>
    <script>
        (function() {
            const $ = id => document.getElementById(id);
            document.querySelectorAll('form').forEach(f => f.addEventListener('submit', () => { const b = f.querySelector('.js-busy'); if (b) { b.disabled = true; b.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Working…'; } }));
            document.querySelectorAll('.js-wa').forEach(a => a.addEventListener('click', () => {
                const f = new FormData(); f.append('act', 'wa_log'); f.append('id', a.dataset.id);
                fetch('item_donations.php', { method: 'POST', body: f, credentials: 'same-origin' });
            }));
            if ($('editItemsBtn')) {
                const tog = on => { $('itemsView').hidden = on; $('itemsEdit').hidden = !on; $('editItemsBtn').hidden = on; };
                $('editItemsBtn').addEventListener('click', () => tog(true));
                $('itCancel').addEventListener('click', () => location.reload());
                $('itAdd').addEventListener('click', () => {
                    const tr = $('itRows').querySelector('tr').cloneNode(true);
                    tr.querySelectorAll('input').forEach(i => i.value = ''); tr.querySelector('select').value = 'Good';
                    $('itRows').appendChild(tr); tr.querySelector('input').focus();
                });
                $('itRows').addEventListener('click', e => { const b = e.target.closest('.it-rm'); if (b && $('itRows').rows.length > 1) b.closest('tr').remove(); });
            }
        })();
    </script>
</body>

</html>
