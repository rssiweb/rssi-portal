<?php
require_once __DIR__ . "/../../bootstrap.php";
include("../../util/login_util.php");
require_once __DIR__ . "/doc_archive_util.php";

if (!isLoggedIn("aid")) {
    $_SESSION["login_redirect"] = $_SERVER["PHP_SELF"];
    $_SESSION["login_redirect_params"] = $_GET;
    header("Location: index.php");
    exit;
}

validation();
date_default_timezone_set('Asia/Kolkata');

/*
 * Document approval. Decisions are saved by archive_review_api.php; the rules are in doc_archive_util.php.
 * One-time documents lock by themselves when approved (no "field status" to set). Repeat documents stay open.
 *   no parameters   -> everything waiting for review
 *   ?user_id=       -> all documents of one person, with their history
 *   ?doc_id=        -> that person's documents, with this one highlighted (links from the notification bell)
 */
$h = fn($v) => htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');
$isAdmin = (($role ?? '') === 'Admin');
$q = function (string $sql, array $p = []) use ($con) {
    $r = pg_query_params($con, $sql, $p);
    if (!$r) { error_log('[archive_approval] ' . pg_last_error($con)); return []; }
    return pg_fetch_all($r) ?: [];
};
$fmt = fn($d) => $d ? date('j M Y, g:i a', strtotime($d)) : '';

$view = 'queue';
$person = null;
$focusDoc = (int)($_GET['doc_id'] ?? 0);
$userId = strtoupper(trim((string)($_GET['user_id'] ?? '')));
if ($isAdmin && $focusDoc > 0) {
    $d = $q("SELECT uploaded_for FROM archive WHERE doc_id = $1", [$focusDoc]);
    if ($d) $userId = strtoupper($d[0]['uploaded_for']);
}
if ($isAdmin && $userId !== '') {
    $p = $q("SELECT associatenumber, applicationnumber, fullname, eduq, engagement, filterstatus FROM rssimyaccount_members
             WHERE UPPER(associatenumber) = $1 OR UPPER(applicationnumber) = $1 LIMIT 1", [$userId]);
    if ($p) { $person = $p[0]; $view = 'person'; }
}

$waitSql = da_waiting_sql('a');
$waitingCount = $isAdmin ? (int)($q("SELECT COUNT(*) n FROM archive a WHERE $waitSql")[0]['n'] ?? 0) : 0;

if ($isAdmin && $view === 'queue') {
    $rows = $q("SELECT a.*, rm.fullname, rm.associatenumber, rm.applicationnumber
        FROM archive a
        LEFT JOIN LATERAL (SELECT fullname, associatenumber, applicationnumber FROM rssimyaccount_members m
                           WHERE a.uploaded_for = m.associatenumber OR a.uploaded_for = m.applicationnumber LIMIT 1) rm ON true
        WHERE $waitSql ORDER BY a.doc_id ASC LIMIT 500");
}
if ($isAdmin && $view === 'person') {
    $allRows = da_rows($con, $person['associatenumber'], $person['applicationnumber']);
    $groups = da_group($allRows);
    $flags = da_review_flags($allRows, (string)$person['associatenumber']);
    $required = da_required($person['eduq'] ?? '', $person['engagement'] ?? '');
}
$who = function (array $r, ?array $p) use ($h) {   // who uploaded it
    $by = trim((string)($r['uploaded_by'] ?? ''));
    if ($by === '' || ($p && ($by === $p['associatenumber'] || $by === $p['applicationnumber'])) || $by === ($r['uploaded_for'] ?? '')) return 'by them';
    return 'by ' . $h($by);
};
$chip = function (string $state) {
    $map = ['approved' => ['ok', 'bi-check-circle-fill', 'Approved'], 'locked' => ['ok', 'bi-lock-fill', 'Approved · locked'],
        'reopen' => ['wait', 'bi-unlock', 'Re-upload allowed'], 'pending' => ['wait', 'bi-hourglass-split', 'Waiting'],
        'rejected' => ['bad', 'bi-x-circle-fill', 'Rejected'], 'missing' => ['none', 'bi-circle', 'Not uploaded'], 'old' => ['none', 'bi-clock-history', 'Older copy'],
        'replaced' => ['none', 'bi-clock-history', 'Replaced by a newer copy'], 'elsewhere' => ['none', 'bi-person-badge', 'Sent with application']];
    [$c, $i, $t] = $map[$state];
    return "<span class=\"aa-chip $c\"><i class=\"bi $i\"></i> $t</span>";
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
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/css/select2.min.css" />
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/select2-bootstrap-5-theme@1.3.0/dist/select2-bootstrap-5-theme.min.css" />
    <style>
        .aa { --line: #eceff4; --sub: #6b7280; --soft: #f6f8fb; --blue: #1a73e8; }
        .aa-card { background: #fff; border-radius: 16px; box-shadow: 0 1px 2px rgba(15, 23, 42, .04), 0 6px 18px rgba(15, 23, 42, .05); padding: 18px 20px; margin-bottom: 18px; }
        .aa-top { display: flex; flex-wrap: wrap; align-items: center; gap: 10px 16px; }
        .aa-tab { display: inline-flex; align-items: center; gap: 8px; border-radius: 10px; padding: 8px 14px; font-weight: 600; font-size: 14px; color: #374151; background: var(--soft); text-decoration: none; }
        .aa-tab.on { background: #e8f0fe; color: #1967d2; }
        .aa-tab .n { background: #fde7c4; color: #8a5a00; border-radius: 10px; font-size: 12px; padding: 0 8px; }
        .aa-find { margin-left: auto; display: flex; gap: 8px; align-items: center; min-width: min(100%, 360px); }
        .aa-find .select2-container { flex: 1; }
        .aa-chip { display: inline-flex; align-items: center; gap: 5px; font-size: 12px; font-weight: 600; border-radius: 20px; padding: 2px 10px; white-space: nowrap; }
        .aa-chip.ok { background: #e6f4ea; color: #137333; } .aa-chip.wait { background: #fff4d6; color: #8a5a00; }
        .aa-chip.bad { background: #fdecea; color: #b3261e; } .aa-chip.none { background: #f1f3f4; color: #5f6368; }
        .aa-btn { border: 0; border-radius: 9px; padding: 5px 12px; font-size: 13px; font-weight: 600; display: inline-flex; align-items: center; gap: 5px; white-space: nowrap; }
        .aa-btn.ok { background: #e6f4ea; color: #137333; } .aa-btn.ok:hover { background: #d3ecdb; }
        .aa-btn.no { background: #fdecea; color: #b3261e; } .aa-btn.no:hover { background: #fadad6; }
        .aa-btn.soft { background: var(--soft); color: #374151; } .aa-btn.soft:hover { background: #eef2f8; }
        .aa-btn:disabled { opacity: .5; }
        .aa-table { width: 100%; border-collapse: collapse; font-size: 14px; }
        .aa-table th { font-size: 12px; text-transform: uppercase; letter-spacing: .04em; color: var(--sub); font-weight: 600; padding: 8px 10px; border-bottom: 1px solid var(--line); text-align: left; }
        .aa-table td { padding: 10px; border-bottom: 1px solid var(--line); vertical-align: middle; }
        .aa-table tr:last-child td { border-bottom: 0; }
        .aa-table tr.sel td { background: #f3f7ff; }
        .aa-table .who a { font-weight: 600; }
        .aa-table .sub { font-size: 12.5px; color: var(--sub); }
        .aa-acts { display: flex; gap: 6px; justify-content: flex-end; flex-wrap: wrap; }
        .aa-bulk { position: sticky; bottom: 0; z-index: 20; display: none; align-items: center; gap: 10px; background: #1f2937; color: #fff; border-radius: 14px; padding: 10px 16px; box-shadow: 0 8px 24px rgba(0, 0, 0, .2); margin-top: 12px; }
        .aa-bulk.on { display: flex; }
        .aa-bulk .sp { margin-right: auto; font-size: 14px; }
        .aa-empty { text-align: center; color: var(--sub); padding: 40px 10px; }
        .aa-empty i { font-size: 34px; color: #b7d7c2; display: block; margin-bottom: 6px; }
        /* one person */
        .aa-person { display: flex; flex-wrap: wrap; align-items: center; gap: 10px 20px; }
        .aa-person h2 { font-size: 19px; font-weight: 600; margin: 0; }
        .aa-person .sub { color: var(--sub); font-size: 14px; }
        .aa-sec h3 { font-size: 12.5px; text-transform: uppercase; letter-spacing: .04em; font-weight: 600; color: #374151; margin: 0 0 6px; }
        .aa-doc { padding: 12px 0; border-top: 1px solid var(--line); }
        .aa-doc:first-of-type { border-top: 0; }
        .aa-line { display: grid; grid-template-columns: minmax(0, 1fr) auto; gap: 6px 14px; align-items: center; }
        .aa-line .nm { font-weight: 600; color: #1f2937; display: flex; flex-wrap: wrap; gap: 6px; align-items: center; }
        .aa-line .req { font-size: 11px; font-weight: 600; color: #b45309; background: #fef3e0; border-radius: 10px; padding: 1px 8px; }
        .aa-line .meta { font-size: 13px; color: var(--sub); display: flex; flex-wrap: wrap; gap: 4px 12px; align-items: center; margin-top: 2px; }
        .aa-why { font-size: 13px; color: #8c1d18; background: #fdecea; border-radius: 9px; padding: 4px 10px; margin-top: 5px; display: inline-block; }
        .aa-old { margin: 8px 0 0 14px; padding-left: 12px; border-left: 2px solid var(--line); }
        .aa-old summary { font-size: 13px; color: var(--sub); cursor: pointer; }
        .aa-old .aa-line { padding: 6px 0; opacity: .85; }
        .aa-item { padding: 8px 10px; background: var(--soft); border-radius: 10px; margin-top: 6px; }
        .aa-focus { animation: aaflash 2.4s ease 1; border-radius: 10px; }
        @keyframes aaflash { 0%, 60% { box-shadow: 0 0 0 3px #f9ab00; } 100% { box-shadow: 0 0 0 0 transparent; } }
        .aa-toast { position: fixed; left: 50%; bottom: 24px; transform: translateX(-50%); background: #1f2937; color: #fff; border-radius: 12px; padding: 10px 18px; font-size: 14px; z-index: 2000; box-shadow: 0 8px 24px rgba(0, 0, 0, .2); }
        @media (max-width: 720px) {
            .aa-table thead { display: none; }
            .aa-table tr { display: grid; grid-template-columns: auto minmax(0, 1fr); border-bottom: 1px solid var(--line); padding: 6px 0; }
            .aa-table td { border: 0; padding: 4px 8px; }
            .aa-table td.cb { grid-row: span 4; }
            .aa-acts { justify-content: flex-start; }
            .aa-find { margin-left: 0; min-width: 0; width: 100%; }
            .aa-find .select2-container { min-width: 0; }
            .aa-line { grid-template-columns: minmax(0, 1fr); }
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

        <section class="section aa">
            <?php if (!$isAdmin): ?>
                <div class="aa-card aa-empty"><i class="bi bi-shield-lock" style="color:#c3cfe2"></i>Only admins can review documents.</div>
            <?php else: ?>
                <div class="aa-card aa-top">
                    <a class="aa-tab <?php echo $view === 'queue' ? 'on' : ''; ?>" href="archive_approval.php"><i class="bi bi-inbox"></i> Waiting for review <span class="n"><?php echo $waitingCount; ?></span></a>
                    <form class="aa-find" method="get" action="archive_approval.php">
                        <select id="aaWho" name="user_id" style="width:100%">
                            <?php if ($person): ?><option value="<?php echo $h($person['associatenumber']); ?>" selected><?php echo $h($person['fullname'] . ' - ' . $person['associatenumber']); ?></option><?php endif; ?>
                        </select>
                        <button class="aa-btn soft" type="submit"><i class="bi bi-person-lines-fill"></i> Open</button>
                    </form>
                </div>

                <?php if ($view === 'queue'): ?>
                    <div class="aa-card">
                        <?php if (!$rows): ?>
                            <div class="aa-empty"><i class="bi bi-check2-all"></i>Nothing is waiting. Every uploaded document has been reviewed.</div>
                        <?php else: ?>
                            <table class="aa-table" id="aaQueue">
                                <thead><tr><th style="width:36px"><input type="checkbox" class="form-check-input" id="aaAll" aria-label="Select all"></th><th>Person</th><th>Document</th><th>Uploaded</th><th></th></tr></thead>
                                <tbody>
                                    <?php foreach ($rows as $r): ?>
                                        <tr data-id="<?php echo (int)$r['doc_id']; ?>">
                                            <td class="cb"><input type="checkbox" class="form-check-input aa-cb" value="<?php echo (int)$r['doc_id']; ?>" aria-label="Select"></td>
                                            <td class="who"><a href="archive_approval.php?user_id=<?php echo urlencode($r['associatenumber'] ?: $r['uploaded_for']); ?>"><?php echo $h($r['fullname'] ?: $r['uploaded_for']); ?></a>
                                                <div class="sub"><?php echo $h($r['associatenumber'] ?: $r['uploaded_for']); ?></div></td>
                                            <td><?php echo $h(da_title($r)); ?>
                                                <div class="sub"><?php echo in_array($r['file_name'], DA_MANY, true) ? 'Can have many' : 'One-time · locks when approved'; ?></div></td>
                                            <td><?php echo $h($fmt($r['uploaded_on'])); ?><div class="sub"><?php echo $who($r, $r); ?></div></td>
                                            <td><div class="aa-acts">
                                                <a class="aa-btn soft" href="<?php echo $h($r['file_path']); ?>" target="_blank" rel="noopener"><i class="bi bi-eye"></i> Open</a>
                                                <button type="button" class="aa-btn ok" data-approve="<?php echo (int)$r['doc_id']; ?>"><i class="bi bi-check-lg"></i> Approve</button>
                                                <button type="button" class="aa-btn no" data-reject="<?php echo (int)$r['doc_id']; ?>"><i class="bi bi-x-lg"></i> Reject</button>
                                            </div></td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                            <div class="aa-bulk" id="aaBulk"><span class="sp"><b id="aaSel">0</b> selected</span>
                                <button type="button" class="aa-btn ok" id="aaBulkOk"><i class="bi bi-check-lg"></i> Approve</button>
                                <button type="button" class="aa-btn no" id="aaBulkNo"><i class="bi bi-x-lg"></i> Reject</button>
                                <button type="button" class="aa-btn soft" id="aaBulkClear">Clear</button></div>
                        <?php endif; ?>
                    </div>

                <?php elseif ($view === 'person'):
                    $reqDone = 0;
                    foreach ($required as $k) if ($groups[$k]['latest'] && da_row_state($groups[$k]['latest']) === 'approved') $reqDone++;
                ?>
                    <div class="aa-card aa-person">
                        <div>
                            <h2><?php echo $h($person['fullname']); ?></h2>
                            <div class="sub"><?php echo $h($person['associatenumber']); ?><?php echo $person['applicationnumber'] ? ' · application ' . $h($person['applicationnumber']) : ''; ?> · <?php echo $h($person['eduq'] ?: 'Qualification not set'); ?></div>
                        </div>
                        <span class="aa-chip <?php echo $reqDone === count($required) ? 'ok' : 'wait'; ?>" style="margin-left:auto"><?php echo $reqDone; ?> of <?php echo count($required); ?> required approved</span>
                    </div>
                    <?php foreach (DA_SECTIONS as $sec => $secLabel): ?>
                        <div class="aa-card aa-sec">
                            <h3><?php echo $h($secLabel); ?></h3>
                            <?php foreach (DA_TYPES as $key => [$label, $kind, $s]): if ($s !== $sec) continue;
                                $g = $groups[$key];
                                $isReq = in_array($key, $required, true);
                            ?>
                                <div class="aa-doc">
                                    <?php if ($kind === 'once'):
                                        $l = $g['latest'];
                                        $st = !$l ? 'missing' : (da_locked($l) ? 'locked' : (da_row_state($l) === 'approved' ? 'reopen' : da_row_state($l)));
                                        if ($st === 'pending' && ($flags[$l['doc_id']] ?? 'review') !== 'review') $st = $flags[$l['doc_id']];
                                    ?>
                                        <div class="aa-line <?php echo $l && (int)$l['doc_id'] === $focusDoc ? 'aa-focus' : ''; ?>" <?php echo $l ? 'id="doc' . (int)$l['doc_id'] . '"' : ''; ?>>
                                            <div>
                                                <div class="nm"><?php echo $h($label); ?><?php if ($isReq): ?><span class="req">Required</span><?php endif; ?> <?php echo $chip($st); ?></div>
                                                <?php if ($l): ?>
                                                    <div class="meta"><span>Uploaded <?php echo $h($fmt($l['uploaded_on'])); ?> <?php echo $who($l, $person); ?></span>
                                                        <?php if ($l['reviewed_on']): ?><span><?php echo $st === 'rejected' ? 'Rejected' : 'Reviewed'; ?> by <?php echo $h($l['reviewed_by']); ?>, <?php echo $h($fmt($l['reviewed_on'])); ?></span><?php endif; ?></div>
                                                    <?php if ($st === 'rejected' && $l['remarks']): ?><div class="aa-why">Why: <?php echo $h($l['remarks']); ?></div><?php endif; ?>
                                                <?php endif; ?>
                                            </div>
                                            <div class="aa-acts">
                                                <?php if ($l): ?><a class="aa-btn soft" href="<?php echo $h($l['file_path']); ?>" target="_blank" rel="noopener"><i class="bi bi-eye"></i> Open</a><?php endif; ?>
                                                <?php if ($st === 'pending'): ?>
                                                    <button type="button" class="aa-btn ok" data-approve="<?php echo (int)$l['doc_id']; ?>"><i class="bi bi-check-lg"></i> Approve</button>
                                                    <button type="button" class="aa-btn no" data-reject="<?php echo (int)$l['doc_id']; ?>"><i class="bi bi-x-lg"></i> Reject</button>
                                                <?php elseif ($st === 'locked'): ?>
                                                    <button type="button" class="aa-btn soft" data-unlock="<?php echo (int)$l['doc_id']; ?>" title="For example after a name change"><i class="bi bi-unlock"></i> Allow re-upload</button>
                                                <?php elseif ($st === 'reopen'): ?>
                                                    <button type="button" class="aa-btn soft" data-relock="<?php echo (int)$l['doc_id']; ?>"><i class="bi bi-lock"></i> Lock again</button>
                                                <?php endif; ?>
                                            </div>
                                        </div>
                                        <?php if (count($g['all']) > 1): ?>
                                            <details class="aa-old"><summary>Earlier copies (<?php echo count($g['all']) - 1; ?>)</summary>
                                                <?php foreach (array_slice($g['all'], 1) as $o): $os = da_row_state($o); ?>
                                                    <div class="aa-line"><div><div class="meta"><?php echo $chip($os === 'pending' ? 'old' : $os); ?><span><?php echo $h($fmt($o['uploaded_on'])); ?></span>
                                                        <?php if ($o['remarks']): ?><span>“<?php echo $h($o['remarks']); ?>”</span><?php endif; ?></div></div>
                                                        <div class="aa-acts"><a class="aa-btn soft" href="<?php echo $h($o['file_path']); ?>" target="_blank" rel="noopener">Open</a></div></div>
                                                <?php endforeach; ?>
                                            </details>
                                        <?php endif; ?>
                                    <?php else: ?>
                                        <div class="nm" style="font-weight:600"><?php echo $h($label); ?> <span class="text-muted fw-normal" style="font-size:13px">· <?php echo count($g['all']); ?> uploaded · can have many</span></div>
                                        <?php foreach ($g['all'] as $r): $st = da_row_state($r);
                                            if ($st === 'pending' && ($flags[$r['doc_id']] ?? 'review') !== 'review') $st = $flags[$r['doc_id']]; ?>
                                            <div class="aa-item aa-line <?php echo (int)$r['doc_id'] === $focusDoc ? 'aa-focus' : ''; ?>" id="doc<?php echo (int)$r['doc_id']; ?>">
                                                <div>
                                                    <div class="nm" style="font-weight:500"><?php echo $h(trim(substr(da_title($r), strlen($label) + 1)) ?: 'Unnamed'); ?> <?php echo $chip($st); ?></div>
                                                    <div class="meta"><span><?php echo $h($fmt($r['uploaded_on'])); ?> <?php echo $who($r, $person); ?></span><?php if ($st === 'rejected' && $r['remarks']): ?><span class="aa-why" style="margin:0">Why: <?php echo $h($r['remarks']); ?></span><?php endif; ?></div>
                                                </div>
                                                <div class="aa-acts">
                                                    <a class="aa-btn soft" href="<?php echo $h($r['file_path']); ?>" target="_blank" rel="noopener"><i class="bi bi-eye"></i> Open</a>
                                                    <?php if ($st === 'pending'): ?>
                                                        <button type="button" class="aa-btn ok" data-approve="<?php echo (int)$r['doc_id']; ?>"><i class="bi bi-check-lg"></i> Approve</button>
                                                        <button type="button" class="aa-btn no" data-reject="<?php echo (int)$r['doc_id']; ?>"><i class="bi bi-x-lg"></i> Reject</button>
                                                    <?php endif; ?>
                                                </div>
                                            </div>
                                        <?php endforeach; ?>
                                        <?php if (!$g['all']): ?><div class="meta text-muted" style="font-size:13px">None uploaded.</div><?php endif; ?>
                                    <?php endif; ?>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            <?php endif; ?>
        </section>
    </main>

    <!-- Reject: the reason is shown to the person -->
    <div class="modal fade" id="aaReject" tabindex="-1" aria-labelledby="aaRejectTitle" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content" style="border-radius:16px">
                <div class="modal-header"><h5 class="modal-title" id="aaRejectTitle">Reject document</h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
                <div class="modal-body">
                    <label class="form-label" for="aaWhy">Why? <span class="text-muted">The person sees this and uploads a new copy.</span></label>
                    <textarea class="form-control" id="aaWhy" rows="3" maxlength="1000" placeholder="e.g. The photo is blurred, the name does not match, the back side is missing"></textarea>
                    <div class="d-flex flex-wrap gap-2 mt-2">
                        <?php foreach (['The file is blurred or cut off', 'Wrong document', 'Name does not match', 'Back side missing'] as $quick): ?>
                            <button type="button" class="aa-btn soft" data-why="<?php echo $h($quick); ?>"><?php echo $h($quick); ?></button>
                        <?php endforeach; ?>
                    </div>
                </div>
                <div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button type="button" class="btn btn-danger" id="aaRejectGo">Reject</button></div>
            </div>
        </div>
    </div>

    <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/js/bootstrap.bundle.min.js" integrity="sha384-kenU1KFdBIe4zVF0s0G1M5b4hcpxyD9F7jL+jjXkk+Q2h455rYXK/7HAuoJl+0I4" crossorigin="anonymous"></script>
    <script src="https://code.jquery.com/jquery-3.7.1.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/select2@4.0.13/dist/js/select2.min.js"></script>
    <script src="../assets_new/js/main.js"></script>
    <script>
        (function() {
            const $ = (s, el = document) => el.querySelector(s);
            const $$ = (s, el = document) => [...el.querySelectorAll(s)];
            // after a change the page reloads; this message shows once
            try { const m = sessionStorage.getItem('aaToast'); if (m) { sessionStorage.removeItem('aaToast'); const t = document.createElement('div'); t.className = 'aa-toast'; t.textContent = m; document.body.appendChild(t); setTimeout(() => t.remove(), 3200); } } catch (e) { }
            const focus = document.querySelector('.aa-focus'); if (focus) focus.scrollIntoView({ block: 'center' });

            async function send(data) {
                const fd = new FormData();
                Object.entries(data).forEach(([k, v]) => Array.isArray(v) ? v.forEach(x => fd.append(k + '[]', x)) : fd.append(k, v));
                const r = await fetch('archive_review_api.php', { method: 'POST', body: fd, headers: { 'X-Requested-With': 'fetch' } });
                let d = {}; try { d = await r.json(); } catch (e) { }
                if (!d.success) throw new Error(d.message || 'Could not save. Please try again.');
                try { sessionStorage.setItem('aaToast', d.message); } catch (e) { }
                location.reload();
            }
            const fail = (e) => alert(e.message);
            const approve = (ids) => send({ action: 'decide', decision: 'approve', ids }).catch(fail);
            let rejectIds = [];
            const modal = document.getElementById('aaReject') && new bootstrap.Modal('#aaReject');
            function reject(ids) {
                rejectIds = ids; $('#aaWhy').value = '';
                $('#aaRejectTitle').textContent = ids.length > 1 ? `Reject ${ids.length} documents` : 'Reject document';
                modal.show(); setTimeout(() => $('#aaWhy').focus(), 300);
            }
            $$('[data-why]').forEach(b => b.addEventListener('click', () => { $('#aaWhy').value = b.dataset.why + '. '; $('#aaWhy').focus(); }));
            $('#aaRejectGo')?.addEventListener('click', () => {
                const why = $('#aaWhy').value.trim();
                if (!why) { $('#aaWhy').focus(); return; }
                $('#aaRejectGo').disabled = true;
                send({ action: 'decide', decision: 'reject', ids: rejectIds, remarks: why }).catch((e) => { $('#aaRejectGo').disabled = false; fail(e); });
            });
            document.addEventListener('click', (e) => {
                const a = e.target.closest('[data-approve]'); if (a) { a.disabled = true; approve([a.dataset.approve]); return; }
                const r = e.target.closest('[data-reject]'); if (r) { reject([r.dataset.reject]); return; }
                const u = e.target.closest('[data-unlock]'); if (u && confirm('Allow a new copy to be uploaded? The approved one stays in the history.')) { send({ action: 'unlock', id: u.dataset.unlock }).catch(fail); return; }
                const l = e.target.closest('[data-relock]'); if (l) send({ action: 'relock', id: l.dataset.relock }).catch(fail);
            });
            // selecting several in the queue
            const boxes = $$('.aa-cb');
            const sel = () => boxes.filter(b => b.checked).map(b => b.value);
            function paint() {
                const n = sel().length;
                $('#aaBulk')?.classList.toggle('on', n > 0); if ($('#aaSel')) $('#aaSel').textContent = n;
                boxes.forEach(b => b.closest('tr').classList.toggle('sel', b.checked));
                if ($('#aaAll')) $('#aaAll').checked = n > 0 && n === boxes.length;
            }
            boxes.forEach(b => b.addEventListener('change', paint));
            $('#aaAll')?.addEventListener('change', (e) => { boxes.forEach(b => b.checked = e.target.checked); paint(); });
            $('#aaBulkOk')?.addEventListener('click', () => { if (confirm(`Approve ${sel().length} document(s)?`)) approve(sel()); });
            $('#aaBulkNo')?.addEventListener('click', () => reject(sel()));
            $('#aaBulkClear')?.addEventListener('click', () => { boxes.forEach(b => b.checked = false); paint(); });

            // find a person
            if (window.jQuery && jQuery.fn.select2 && document.getElementById('aaWho')) {
                jQuery('#aaWho').select2({
                    theme: 'bootstrap-5', placeholder: 'Find a person by name or number', allowClear: true, width: '100%', minimumInputLength: 2,
                    ajax: { url: 'fetch_associates.php', dataType: 'json', delay: 250, data: (p) => ({ q: p.term }), processResults: (d) => ({ results: d.results || d }) }
                }).on('select2:select', function() { this.form.submit(); });
            }
        })();
    </script>
</body>

</html>
