<?php
require_once __DIR__ . "/../../bootstrap.php";
include("../../util/login_util.php");
include("../../util/drive.php");

if (!isLoggedIn("aid")) {
    $_SESSION["login_redirect"] = $_SERVER["PHP_SELF"];
    $_SESSION["login_redirect_params"] = $_GET;
    header("Location: index.php");
    exit;
}

validation();
date_default_timezone_set('Asia/Kolkata');

/*
 * Resource hub: policies and documents everyone can look up.
 * Admins add, edit, replace the file of, and archive documents here (POST with X-Requested-With: fetch).
 * Everyone else can search, filter, preview and open them.
 */
$h = fn($v) => htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');
$isAdmin = (($role ?? '') === 'Admin');
const RH_CATEGORIES = [
    'HR Policy'    => ['HR policies', 'bi-people', '#1a73e8', '#e8f0fe'],
    'Internal'     => ['Internal', 'bi-building', '#0b8043', '#e6f4ea'],
    'Public'       => ['Public', 'bi-globe2', '#b06000', '#fef3e0'],
    'Confidential' => ['Confidential', 'bi-shield-lock', '#b3261e', '#fdecea'],
];
const RH_DRIVE_FOLDER = '1KlYwKIuAHkWdYJkT3SdhW1nx_T6tZqXA';
const RH_MAX_MB = 20;

/* ------------------------------------------------------------------ admin actions */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'fetch') {
    header('Content-Type: application/json');
    $out = function (array $d, int $code = 200) { http_response_code($code); echo json_encode($d); exit; };
    if (!$isAdmin) $out(['success' => false, 'message' => 'Only admins can change documents.'], 403);

    $action = (string)($_POST['action'] ?? '');
    $name = trim((string)($_POST['policyname'] ?? ''));
    $type = (string)($_POST['policytype'] ?? '');
    $about = trim((string)($_POST['remarks'] ?? ''));
    $file = (!empty($_FILES['policydoc']['name']) && ($_FILES['policydoc']['error'] ?? 1) === UPLOAD_ERR_OK) ? $_FILES['policydoc'] : null;

    $upload = function (string $id) use ($file, $name, $out) {
        if ($file['size'] > RH_MAX_MB * 1024 * 1024) $out(['success' => false, 'message' => 'The file is larger than ' . RH_MAX_MB . ' MB.']);
        $safe = preg_replace('/[^A-Za-z0-9 _-]+/', '', $name) ?: 'document';
        $link = uploadeToDrive($file, RH_DRIVE_FOLDER, $id . '_' . $safe . '_' . time());
        if (!$link) $out(['success' => false, 'message' => 'Could not upload the file to Drive. Please try again.']);
        return $link;
    };

    if ($action === 'add' || $action === 'edit') {
        if ($name === '') $out(['success' => false, 'message' => 'Please give the document a name.']);
        if (!isset(RH_CATEGORIES[$type])) $out(['success' => false, 'message' => 'Please choose a category.']);
        if (!empty($_FILES['policydoc']['name']) && !$file) $out(['success' => false, 'message' => 'The file could not be read. Please choose it again.']);
    }
    if ($action === 'add') {
        if (!$file) $out(['success' => false, 'message' => 'Please choose the file to upload.']);
        $id = uniqid();
        $link = $upload($id);
        $r = pg_query_params($con, "INSERT INTO policy (policyid, policytype, policyname, remarks, policydoc, issuedby, issuedon)
                                    VALUES ($1, $2, $3, NULLIF($4, ''), $5, $6, $7)",
            [$id, $type, mb_substr($name, 0, 200), mb_substr($about, 0, 4000), $link, (string)$associatenumber, date('Y-m-d H:i:s')]);
        if (!$r) { error_log('[resourcehub] ' . pg_last_error($con)); $out(['success' => false, 'message' => 'Could not save. Please try again.'], 500); }
        $out(['success' => true, 'message' => '“' . $name . '” has been added.', 'id' => $id]);
    }
    if ($action === 'edit') {
        $id = (string)($_POST['policyid'] ?? '');
        $link = $file ? $upload($id) : null;
        $r = pg_query_params($con, "UPDATE policy SET policyname = $2, policytype = $3, remarks = NULLIF($4, ''), policydoc = COALESCE($5, policydoc)
                                    WHERE policyid = $1",
            [$id, mb_substr($name, 0, 200), $type, mb_substr($about, 0, 4000), $link]);
        if (!$r || pg_affected_rows($r) !== 1) $out(['success' => false, 'message' => 'Could not save. Refresh the page and try again.'], 500);
        $out(['success' => true, 'message' => 'Changes saved' . ($link ? ', with the new file.' : '.'), 'id' => $id]);
    }
    if ($action === 'archive' || $action === 'restore') {
        $id = (string)($_POST['policyid'] ?? '');
        $r = pg_query_params($con, "UPDATE policy SET is_inactive = $2 WHERE policyid = $1", [$id, $action === 'archive' ? 't' : 'f']);
        if (!$r || pg_affected_rows($r) !== 1) $out(['success' => false, 'message' => 'Could not save. Refresh the page and try again.'], 500);
        $out(['success' => true, 'message' => $action === 'archive' ? 'Moved to archive. It is hidden from the main list.' : 'Restored to the main list.', 'id' => $id]);
    }
    $out(['success' => false, 'message' => 'Unknown action.'], 400);
}

/* ------------------------------------------------------------------ the documents */
$res = pg_query($con, "SELECT p.*, m.fullname AS issuer FROM policy p
                       LEFT JOIN rssimyaccount_members m ON m.associatenumber = p.issuedby
                       ORDER BY p.issuedon DESC NULLS LAST");
$docs = $res ? (pg_fetch_all($res) ?: []) : [];
$isOff = fn($d) => in_array($d['is_inactive'] ?? null, ['t', true, 'true', 1, '1'], true);
$counts = ['all' => 0, 'archived' => 0];
foreach (RH_CATEGORIES as $k => $_) $counts[$k] = 0;
foreach ($docs as $d) {
    if ($isOff($d)) { $counts['archived']++; continue; }
    $counts['all']++;
    if (isset($counts[$d['policytype']])) $counts[$d['policytype']]++;
}

// Links from the old page: ?tab=hr-policy|other-policy, ?filter=inactive|all, ?search=
$startCat = (string)($_GET['cat'] ?? '');
if ($startCat === '' && ($_GET['tab'] ?? '') === 'hr-policy') $startCat = 'HR Policy';
if (!isset(RH_CATEGORIES[$startCat])) $startCat = 'all';
$startView = in_array($_GET['filter'] ?? '', ['inactive', 'archived'], true) ? 'archived' : 'active';
$startQ = (string)($_GET['q'] ?? $_GET['search'] ?? '');
$focus = (string)($_GET['id'] ?? '');
$preview = function (?string $url) {   // a Drive link that shows inside the page
    if (!$url) return '';
    if (preg_match('~drive\.google\.com/(?:file/d/|open\?id=|uc\?(?:export=\w+&)?id=)([\w-]{20,})~', $url, $m)) return 'https://drive.google.com/file/d/' . $m[1] . '/preview';
    return '';
};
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
    <style>
        .rh { --line: #eceff4; --sub: #6b7280; --soft: #f6f8fb; --ink: #1f2937; }
        .rh-card { background: #fff; border-radius: 16px; box-shadow: 0 1px 2px rgba(15, 23, 42, .04), 0 6px 18px rgba(15, 23, 42, .05); }
        /* top bar */
        .rh-top { padding: 18px 20px; display: flex; flex-wrap: wrap; gap: 14px 18px; align-items: center; margin-bottom: 14px; }
        .rh-top .lead-in { margin-right: auto; }
        .rh-top .lead-in h2 { font-size: 19px; font-weight: 600; margin: 0; color: var(--ink); }
        .rh-top .lead-in p { margin: 2px 0 0; color: var(--sub); font-size: 14px; }
        .rh-search { position: relative; flex: 1 1 320px; max-width: 460px; }
        .rh-search i { position: absolute; left: 14px; top: 50%; transform: translateY(-50%); color: #9aa3af; }
        .rh-search input { width: 100%; border: 1px solid #dde3ea; border-radius: 12px; padding: 10px 38px 10px 40px; font-size: 15px; background: var(--soft); }
        .rh-search input:focus { outline: none; border-color: #8ab4f8; background: #fff; box-shadow: 0 0 0 3px #e8f0fe; }
        .rh-search .clear { position: absolute; right: 8px; top: 50%; transform: translateY(-50%); border: 0; background: none; color: #9aa3af; font-size: 18px; display: none; }
        .rh-search.has .clear { display: block; }
        .rh-add { border-radius: 12px; padding: 9px 16px; font-weight: 600; display: inline-flex; gap: 8px; align-items: center; }
        /* filters */
        .rh-bar { display: flex; flex-wrap: wrap; align-items: center; gap: 10px; margin-bottom: 16px; }
        .rh-chips { display: flex; flex-wrap: wrap; gap: 8px; margin-right: auto; }
        .rh-chip { border: 1px solid #dde3ea; background: #fff; border-radius: 20px; padding: 6px 14px; font-size: 14px; font-weight: 500; color: #374151; display: inline-flex; align-items: center; gap: 7px; }
        .rh-chip .n { font-size: 12px; color: var(--sub); background: var(--soft); border-radius: 10px; padding: 0 7px; }
        .rh-chip:hover { border-color: #b9c3d0; }
        .rh-chip.on { background: #1f2937; border-color: #1f2937; color: #fff; }
        .rh-chip.on .n { background: rgba(255, 255, 255, .18); color: #fff; }
        .rh-seg { display: inline-flex; background: #eef1f5; border-radius: 10px; padding: 3px; }
        .rh-seg button { border: 0; background: none; border-radius: 8px; padding: 5px 12px; font-size: 13px; font-weight: 600; color: #4b5563; }
        .rh-seg button.on { background: #fff; color: var(--ink); box-shadow: 0 1px 2px rgba(0, 0, 0, .08); }
        .rh-sort { border: 1px solid #dde3ea; border-radius: 10px; padding: 6px 10px; font-size: 13px; background: #fff; color: #374151; }
        /* grid */
        .rh-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(290px, 1fr)); gap: 16px; }
        .rh-doc { padding: 16px 16px 12px; display: flex; flex-direction: column; gap: 10px; transition: box-shadow .15s, transform .15s; position: relative; }
        .rh-doc:hover { box-shadow: 0 2px 4px rgba(15, 23, 42, .05), 0 12px 28px rgba(15, 23, 42, .09); transform: translateY(-1px); }
        .rh-doc:has(.dropdown-menu.show) { z-index: 20; transform: none; }
        .rh-doc.off { background: #fafbfc; }
        .rh-doc.off .rh-ico { filter: grayscale(1); opacity: .7; }
        .rh-doc.focus { box-shadow: 0 0 0 3px #f9ab00, 0 12px 28px rgba(15, 23, 42, .09); }
        .rh-head { display: flex; gap: 12px; align-items: flex-start; }
        .rh-ico { width: 44px; height: 44px; border-radius: 12px; display: grid; place-items: center; font-size: 20px; flex: none; }
        .rh-title { font-weight: 600; color: var(--ink); line-height: 1.3; font-size: 15.5px; word-break: break-word; }
        .rh-meta { font-size: 12.5px; color: var(--sub); margin-top: 3px; display: flex; flex-wrap: wrap; gap: 4px 10px; align-items: center; }
        .rh-pill { font-size: 11.5px; font-weight: 600; border-radius: 20px; padding: 1px 9px; }
        .rh-new { font-size: 11px; font-weight: 700; color: #137333; background: #e6f4ea; border-radius: 20px; padding: 1px 8px; }
        .rh-arch { font-size: 11px; font-weight: 700; color: #5f6368; background: #eceff1; border-radius: 20px; padding: 1px 8px; }
        .rh-about { font-size: 14px; color: #4b5563; line-height: 1.5; white-space: pre-line; display: -webkit-box; -webkit-line-clamp: 3; -webkit-box-orient: vertical; overflow: hidden; word-break: break-word; }
        .rh-about.open { -webkit-line-clamp: unset; }
        .rh-more { border: 0; background: none; padding: 0; font-size: 13px; color: #1a73e8; font-weight: 500; align-self: flex-start; margin-top: -6px; }
        .rh-foot { margin-top: auto; display: flex; gap: 6px; align-items: center; border-top: 1px solid var(--line); padding-top: 10px; }
        .rh-btn { border: 0; border-radius: 9px; padding: 6px 12px; font-size: 13.5px; font-weight: 600; display: inline-flex; gap: 6px; align-items: center; text-decoration: none; background: var(--soft); color: #374151; }
        .rh-btn:hover { background: #eef2f8; color: #111827; }
        .rh-btn.main { background: #e8f0fe; color: #1967d2; }
        .rh-btn.main:hover { background: #d7e5fd; }
        .rh-btn.icon { padding: 6px 9px; }
        .rh-foot .end { margin-left: auto; display: flex; gap: 4px; }
        mark { background: #fff1b8; padding: 0 1px; border-radius: 3px; }
        .rh-empty { text-align: center; padding: 48px 16px; color: var(--sub); }
        .rh-empty i { font-size: 38px; color: #c3cfe2; display: block; margin-bottom: 8px; }
        .rh-foundin { font-size: 13.5px; color: var(--sub); margin: -6px 0 12px; display: none; }
        .rh-foundin button { border: 0; background: none; padding: 0; color: #1a73e8; font-weight: 500; }
        /* add / edit */
        .rh-drop { border: 2px dashed #cfd8e3; border-radius: 14px; padding: 18px; text-align: center; color: var(--sub); cursor: pointer; transition: background .15s, border-color .15s; }
        .rh-drop:hover, .rh-drop.over { background: #f3f7ff; border-color: #8ab4f8; }
        .rh-drop i { font-size: 26px; color: #8ab4f8; display: block; }
        .rh-drop .f { color: var(--ink); font-weight: 600; word-break: break-all; }
        .rh-cats { display: grid; grid-template-columns: repeat(2, 1fr); gap: 8px; }
        .rh-cats label { border: 1px solid #dde3ea; border-radius: 12px; padding: 9px 11px; display: flex; gap: 9px; align-items: center; cursor: pointer; font-size: 14px; font-weight: 500; }
        .rh-cats input { display: none; }
        .rh-cats label:has(input:checked) { border-color: #1a73e8; background: #f3f7ff; box-shadow: 0 0 0 1px #1a73e8 inset; }
        .rh-cats small { display: block; color: var(--sub); font-weight: 400; font-size: 12px; }
        .rh-prog { height: 4px; border-radius: 3px; background: #e8eaed; overflow: hidden; display: none; margin-top: 12px; }
        .rh-prog i { display: block; height: 100%; width: 0; background: #1a73e8; transition: width .2s; }
        .rh-viewer .modal-body { padding: 0; height: 78vh; background: #f1f3f4; }
        .rh-viewer iframe { width: 100%; height: 100%; border: 0; }
        .rh-viewer .spin { position: absolute; inset: 0; display: grid; place-items: center; color: var(--sub); pointer-events: none; }
        .rh-viewer .spin[hidden] { display: none; }
        .rh-toast { position: fixed; left: 50%; bottom: 24px; transform: translateX(-50%); background: #1f2937; color: #fff; border-radius: 12px; padding: 10px 18px; font-size: 14px; z-index: 2000; box-shadow: 0 8px 24px rgba(0, 0, 0, .2); max-width: calc(100% - 32px); }
        @media (max-width: 576px) {
            .rh-top { padding: 14px; }
            .rh-search { max-width: none; flex-basis: 100%; }
            .rh-add { width: 100%; justify-content: center; }
            .rh-chips { flex-wrap: nowrap; overflow-x: auto; margin-right: 0; width: 100%; padding-bottom: 2px; scrollbar-width: none; }
            .rh-chip { white-space: nowrap; }
            .rh-grid { grid-template-columns: 1fr; }
            .rh-cats { grid-template-columns: 1fr; }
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

        <section class="section rh">
            <div class="rh-card rh-top">
                <div class="lead-in">
                    <h2>Policies and documents</h2>
                    <p><?php echo (int)$counts['all']; ?> documents. Find one by name, or pick a category.</p>
                </div>
                <div class="rh-search" id="rhSearchBox">
                    <i class="bi bi-search"></i>
                    <input type="search" id="rhQ" placeholder="Search, e.g. leave, travel, code of conduct" value="<?php echo $h($startQ); ?>" aria-label="Search documents" autocomplete="off">
                    <button type="button" class="clear" id="rhClear" aria-label="Clear search"><i class="bi bi-x-circle-fill" style="position:static;transform:none"></i></button>
                </div>
                <?php if ($isAdmin): ?>
                    <button type="button" class="btn btn-primary rh-add" id="rhAddBtn"><i class="bi bi-plus-lg"></i> Add document</button>
                <?php endif; ?>
            </div>

            <div class="rh-bar">
                <div class="rh-chips" id="rhCats">
                    <button type="button" class="rh-chip" data-cat="all">All <span class="n" data-count="all"><?php echo $counts['all']; ?></span></button>
                    <?php foreach (RH_CATEGORIES as $k => [$label, $icon]): ?>
                        <button type="button" class="rh-chip" data-cat="<?php echo $h($k); ?>"><i class="bi <?php echo $icon; ?>"></i> <?php echo $h($label); ?> <span class="n" data-count="<?php echo $h($k); ?>"><?php echo $counts[$k]; ?></span></button>
                    <?php endforeach; ?>
                </div>
                <?php if ($counts['archived'] || $isAdmin): ?>
                    <div class="rh-seg" id="rhView" role="group" aria-label="Show">
                        <button type="button" data-view="active">Current</button>
                        <button type="button" data-view="archived">Archived (<?php echo $counts['archived']; ?>)</button>
                    </div>
                <?php endif; ?>
                <select class="rh-sort" id="rhSort" aria-label="Sort">
                    <option value="new">Newest first</option>
                    <option value="old">Oldest first</option>
                    <option value="az">Name A–Z</option>
                </select>
            </div>
            <div class="rh-foundin" id="rhFoundIn"></div>

            <div class="rh-grid" id="rhGrid">
                <?php foreach ($docs as $d):
                    $cat = RH_CATEGORIES[$d['policytype']] ?? [$d['policytype'] ?: 'Other', 'bi-file-earmark-text', '#5f6368', '#f1f3f4'];
                    $off = $isOff($d);
                    $ts = $d['issuedon'] ? strtotime($d['issuedon']) : 0;
                    $isNew = !$off && $ts && $ts > strtotime('-30 days');
                    $pv = $preview($d['policydoc']);
                ?>
                    <article class="rh-card rh-doc<?php echo $off ? ' off' : ''; ?>" id="doc-<?php echo $h($d['policyid']); ?>"
                        data-id="<?php echo $h($d['policyid']); ?>" data-cat="<?php echo $h($d['policytype']); ?>" data-off="<?php echo $off ? 1 : 0; ?>"
                        data-ts="<?php echo (int)$ts; ?>" data-name="<?php echo $h($d['policyname']); ?>" data-about="<?php echo $h($d['remarks']); ?>"
                        data-link="<?php echo $h($d['policydoc']); ?>" data-preview="<?php echo $h($pv); ?>">
                        <div class="rh-head">
                            <div class="rh-ico" style="color:<?php echo $cat[2]; ?>;background:<?php echo $cat[3]; ?>"><i class="bi <?php echo $cat[1]; ?>"></i></div>
                            <div style="min-width:0">
                                <div class="rh-title" data-hl="name"><?php echo $h($d['policyname']); ?></div>
                                <div class="rh-meta">
                                    <span class="rh-pill" style="color:<?php echo $cat[2]; ?>;background:<?php echo $cat[3]; ?>"><?php echo $h($cat[0] === 'HR policies' ? 'HR policy' : $cat[0]); ?></span>
                                    <?php if ($ts): ?><span title="<?php echo $h(date('j M Y, g:i a', $ts) . ($d['issuer'] ? ' by ' . $d['issuer'] : '')); ?>"><?php echo date('j M Y', $ts); ?></span><?php endif; ?>
                                    <?php if ($isNew): ?><span class="rh-new">New</span><?php endif; ?>
                                    <?php if ($off): ?><span class="rh-arch">Archived</span><?php endif; ?>
                                </div>
                            </div>
                        </div>
                        <?php if (trim((string)$d['remarks']) !== ''): ?>
                            <div class="rh-about" data-hl="about"><?php echo $h(trim($d['remarks'])); ?></div>
                            <button type="button" class="rh-more" hidden>Read more</button>
                        <?php endif; ?>
                        <div class="rh-foot">
                            <?php if ($d['policydoc']): ?>
                                <?php if ($pv): ?><button type="button" class="rh-btn main" data-view-doc><i class="bi bi-eye"></i> View</button><?php endif; ?>
                                <a class="rh-btn<?php echo $pv ? '' : ' main'; ?>" href="<?php echo $h($d['policydoc']); ?>" target="_blank" rel="noopener"><i class="bi bi-box-arrow-up-right"></i> Open</a>
                            <?php else: ?>
                                <span class="rh-meta" style="margin:0">No file attached</span>
                            <?php endif; ?>
                            <div class="end">
                                <button type="button" class="rh-btn icon" data-copy title="Copy link to this document" aria-label="Copy link"><i class="bi bi-link-45deg"></i></button>
                                <?php if ($isAdmin): ?>
                                    <div class="dropdown">
                                        <button type="button" class="rh-btn icon" data-bs-toggle="dropdown" aria-expanded="false" aria-label="More actions"><i class="bi bi-three-dots"></i></button>
                                        <ul class="dropdown-menu dropdown-menu-end">
                                            <li><button class="dropdown-item" type="button" data-edit><i class="bi bi-pencil me-2"></i>Edit or replace file</button></li>
                                            <?php if ($off): ?>
                                                <li><button class="dropdown-item" type="button" data-act="restore"><i class="bi bi-arrow-counterclockwise me-2"></i>Restore</button></li>
                                            <?php else: ?>
                                                <li><button class="dropdown-item" type="button" data-act="archive"><i class="bi bi-archive me-2"></i>Archive</button></li>
                                            <?php endif; ?>
                                        </ul>
                                    </div>
                                <?php endif; ?>
                            </div>
                        </div>
                    </article>
                <?php endforeach; ?>
            </div>
            <div class="rh-card rh-empty" id="rhEmpty" hidden><i class="bi bi-search"></i><span id="rhEmptyText">No documents found.</span></div>
        </section>
    </main>

    <!-- view a document -->
    <div class="modal fade rh-viewer" id="rhViewer" tabindex="-1" aria-labelledby="rhViewerTitle" aria-hidden="true">
        <div class="modal-dialog modal-xl modal-dialog-centered modal-fullscreen-md-down">
            <div class="modal-content" style="border-radius:16px;overflow:hidden">
                <div class="modal-header">
                    <h5 class="modal-title text-truncate" id="rhViewerTitle">Document</h5>
                    <a class="rh-btn ms-auto me-2" id="rhViewerOpen" href="#" target="_blank" rel="noopener"><i class="bi bi-box-arrow-up-right"></i> Open in new tab</a>
                    <button type="button" class="btn-close m-0" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body position-relative">
                    <div class="spin" id="rhSpin" hidden><div><div class="spinner-border spinner-border-sm me-2"></div>Loading…</div></div>
                    <iframe id="rhFrame" title="Document" allow="autoplay"></iframe>
                </div>
            </div>
        </div>
    </div>

    <?php if ($isAdmin): ?>
        <!-- add / edit -->
        <div class="modal fade" id="rhForm" tabindex="-1" aria-labelledby="rhFormTitle" aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered modal-lg">
                <form class="modal-content" id="rhFormEl" style="border-radius:16px" novalidate>
                    <div class="modal-header"><h5 class="modal-title" id="rhFormTitle">Add document</h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
                    <div class="modal-body">
                        <input type="hidden" name="action" value="add">
                        <input type="hidden" name="policyid" value="">
                        <div class="mb-3">
                            <label class="form-label fw-semibold" for="rhName">Name</label>
                            <input class="form-control" id="rhName" name="policyname" maxlength="200" required placeholder="e.g. Leave policy 2026">
                        </div>
                        <div class="mb-3">
                            <div class="form-label fw-semibold">Category</div>
                            <div class="rh-cats">
                                <?php foreach (RH_CATEGORIES as $k => [$label, $icon, $c, $bg]):
                                    $tip = ['HR Policy' => 'Rules for associates: leave, conduct, pay', 'Internal' => 'For the team, not for outside', 'Public' => 'Can be shared outside RSSI', 'Confidential' => 'Sensitive, share with care'][$k]; ?>
                                    <label><input type="radio" name="policytype" value="<?php echo $h($k); ?>"><span class="rh-ico" style="width:34px;height:34px;font-size:16px;color:<?php echo $c; ?>;background:<?php echo $bg; ?>"><i class="bi <?php echo $icon; ?>"></i></span>
                                        <span><?php echo $h($k); ?><small><?php echo $h($tip); ?></small></span></label>
                                <?php endforeach; ?>
                            </div>
                        </div>
                        <div class="mb-3">
                            <label class="form-label fw-semibold" for="rhAbout">What is it about? <span class="text-muted fw-normal">(optional)</span></label>
                            <textarea class="form-control" id="rhAbout" name="remarks" rows="3" maxlength="4000" placeholder="A line or two so people know if this is the one they need. Words here also help search."></textarea>
                        </div>
                        <div>
                            <div class="form-label fw-semibold" id="rhFileLabel">File</div>
                            <label class="rh-drop" id="rhDrop">
                                <input type="file" name="policydoc" id="rhFile" hidden accept=".pdf,.doc,.docx,.xls,.xlsx,.ppt,.pptx,.jpg,.jpeg,.png">
                                <i class="bi bi-cloud-arrow-up"></i>
                                <span class="t">Drop the file here or <u>choose a file</u></span>
                                <div class="small mt-1">PDF, Word, Excel, PowerPoint or a photo, up to <?php echo RH_MAX_MB; ?> MB</div>
                            </label>
                        </div>
                        <div class="rh-prog" id="rhProg"><i></i></div>
                        <div class="alert alert-danger py-2 mt-3 mb-0" id="rhErr" hidden></div>
                    </div>
                    <div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button type="submit" class="btn btn-primary" id="rhSave">Add document</button></div>
                </form>
            </div>
        </div>
    <?php endif; ?>

    <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/js/bootstrap.bundle.min.js" integrity="sha384-kenU1KFdBIe4zVF0s0G1M5b4hcpxyD9F7jL+jjXkk+Q2h455rYXK/7HAuoJl+0I4" crossorigin="anonymous"></script>
    <script src="../assets_new/js/main.js"></script>
    <script>
        (function() {
            const $ = (s, el = document) => el.querySelector(s);
            const $$ = (s, el = document) => [...el.querySelectorAll(s)];
            const grid = $('#rhGrid'), cards = $$('.rh-doc', grid);
            const labels = <?php echo json_encode(array_map(fn($c) => $c[0], RH_CATEGORIES)); ?>;
            const state = { cat: <?php echo json_encode($startCat); ?>, view: <?php echo json_encode($startView); ?>, q: $('#rhQ').value.trim(), sort: 'new' };
            const toast = (m) => { const t = document.createElement('div'); t.className = 'rh-toast'; t.textContent = m; document.body.appendChild(t); setTimeout(() => t.remove(), 3200); };
            try { const m = sessionStorage.getItem('rhToast'); if (m) { sessionStorage.removeItem('rhToast'); toast(m); } } catch (e) { }

            // ---- search, categories, archived, sort
            const norm = (s) => (s || '').toLowerCase().normalize('NFKD').replace(/[\u0300-\u036f]/g, '');
            const esc = (s) => s.replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
            function mark(el, text, words) {
                if (!el) return;
                if (!words.length) { el.textContent = text; return; }
                const re = new RegExp('(' + words.map(w => w.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')).join('|') + ')', 'gi');
                el.innerHTML = text.split(re).map((p, i) => i % 2 ? '<mark>' + esc(p) + '</mark>' : esc(p)).join('');
            }
            function apply(push) {
                const words = norm(state.q).split(/\s+/).filter(Boolean);
                const off = state.view === 'archived' ? '1' : '0';
                let shown = 0; const elsewhere = {};
                cards.forEach(c => {
                    const hay = norm(c.dataset.name + ' ' + c.dataset.about + ' ' + (labels[c.dataset.cat] || c.dataset.cat));
                    const hit = words.every(w => hay.includes(w));
                    const ok = hit && c.dataset.off === off && (state.cat === 'all' || c.dataset.cat === state.cat);
                    if (hit && c.dataset.off === off && !ok) elsewhere[c.dataset.cat] = (elsewhere[c.dataset.cat] || 0) + 1;
                    c.hidden = !ok; if (ok) shown++;
                    mark($('[data-hl=name]', c), c.dataset.name, words);
                    mark($('[data-hl=about]', c), (c.dataset.about || '').trim(), words);
                });
                // counts follow the search
                $$('[data-count]').forEach(n => {
                    const k = n.dataset.count;
                    n.textContent = cards.filter(c => c.dataset.off === off && (k === 'all' || c.dataset.cat === k) && words.every(w => norm(c.dataset.name + ' ' + c.dataset.about + ' ' + (labels[c.dataset.cat] || '')).includes(w))).length;
                });
                $$('#rhCats .rh-chip').forEach(b => b.classList.toggle('on', b.dataset.cat === state.cat));
                $$('#rhView button').forEach(b => b.classList.toggle('on', b.dataset.view === state.view));
                // order
                const sorted = [...cards].sort((a, b) => state.sort === 'az' ? a.dataset.name.localeCompare(b.dataset.name) : (state.sort === 'old' ? a.dataset.ts - b.dataset.ts : b.dataset.ts - a.dataset.ts));
                sorted.forEach(c => grid.appendChild(c));
                // nothing here, but in another category
                const fi = $('#rhFoundIn'), other = Object.keys(elsewhere);
                if (state.cat !== 'all' && words.length && other.length) {
                    fi.style.display = 'block';
                    fi.innerHTML = (shown ? 'Also found in ' : 'Not in this category, but found in ') + other.map(k => `<button type="button" data-goto="${esc(k)}">${esc(labels[k] || k)} (${elsewhere[k]})</button>`).join(', ') + '.';
                } else fi.style.display = 'none';
                $('#rhEmpty').hidden = shown > 0;
                $('#rhEmptyText').textContent = words.length ? `Nothing matches “${state.q}”.` + (state.view === 'active' ? ' Try fewer words, or look in Archived.' : '') : (state.view === 'archived' ? 'No archived documents here.' : 'No documents in this category yet.');
                $('#rhSearchBox').classList.toggle('has', !!state.q);
                requestAnimationFrame(moreButtons);
                if (push) {
                    const u = new URLSearchParams();
                    if (state.cat !== 'all') u.set('cat', state.cat);
                    if (state.view === 'archived') u.set('filter', 'archived');
                    if (state.q) u.set('q', state.q);
                    history.replaceState(null, '', location.pathname + (u.toString() ? '?' + u : ''));
                }
            }
            function moreButtons() {
                $$('.rh-doc:not([hidden]) .rh-about:not(.open)').forEach(a => { const b = a.nextElementSibling; if (b) b.hidden = a.scrollHeight <= a.clientHeight + 2; });
            }
            let t; $('#rhQ').addEventListener('input', (e) => { clearTimeout(t); t = setTimeout(() => { state.q = e.target.value.trim(); apply(true); }, 120); });
            $('#rhQ').addEventListener('keydown', (e) => { if (e.key === 'Escape') { e.target.value = ''; state.q = ''; apply(true); } });
            $('#rhClear').addEventListener('click', () => { $('#rhQ').value = ''; state.q = ''; apply(true); $('#rhQ').focus(); });
            $('#rhCats').addEventListener('click', (e) => { const b = e.target.closest('[data-cat]'); if (b) { state.cat = b.dataset.cat; apply(true); } });
            $('#rhFoundIn').addEventListener('click', (e) => { const b = e.target.closest('[data-goto]'); if (b) { state.cat = b.dataset.goto; apply(true); } });
            $('#rhView')?.addEventListener('click', (e) => { const b = e.target.closest('[data-view]'); if (b) { state.view = b.dataset.view; apply(true); } });
            $('#rhSort').addEventListener('change', (e) => { state.sort = e.target.value; apply(false); });
            window.addEventListener('resize', () => requestAnimationFrame(moreButtons));
            document.addEventListener('keydown', (e) => { if (e.key === '/' && !/INPUT|TEXTAREA|SELECT/.test(document.activeElement.tagName)) { e.preventDefault(); $('#rhQ').focus(); } });

            // ---- each card
            const viewer = new bootstrap.Modal('#rhViewer');
            $('#rhViewer').addEventListener('hidden.bs.modal', () => { $('#rhFrame').src = 'about:blank'; $('#rhSpin').hidden = true; });
            // "Loading…" only until the document has loaded (or after 20 seconds, so it never stays on)
            let spinT = null;
            $('#rhFrame').addEventListener('load', () => { if ($('#rhFrame').src !== 'about:blank') { $('#rhSpin').hidden = true; clearTimeout(spinT); } });
            grid.addEventListener('click', async (e) => {
                const c = e.target.closest('.rh-doc'); if (!c) return;
                if (e.target.closest('.rh-more')) { const a = $('.rh-about', c), b = e.target.closest('.rh-more'); a.classList.toggle('open'); b.textContent = a.classList.contains('open') ? 'Show less' : 'Read more'; return; }
                if (e.target.closest('[data-view-doc]')) {
                    $('#rhViewerTitle').textContent = c.dataset.name; $('#rhViewerOpen').href = c.dataset.link;
                    $('#rhSpin').hidden = false; clearTimeout(spinT); spinT = setTimeout(() => { $('#rhSpin').hidden = true; }, 20000);
                    $('#rhFrame').src = c.dataset.preview; viewer.show(); return;
                }
                if (e.target.closest('[data-copy]')) {
                    const url = location.origin + location.pathname + '?id=' + encodeURIComponent(c.dataset.id);
                    try { await navigator.clipboard.writeText(url); toast('Link copied. It opens this document here.'); } catch (err) { prompt('Copy this link:', url); }
                    return;
                }
                if (e.target.closest('[data-edit]')) { openForm(c); return; }
                const act = e.target.closest('[data-act]');
                if (act) {
                    const a = act.dataset.act;
                    if (a === 'archive' && !confirm(`Archive “${c.dataset.name}”?\n\nIt will be hidden from the main list. You can restore it from Archived.`)) return;
                    send({ action: a, policyid: c.dataset.id }).catch(err => alert(err.message));
                }
            });

            // a shared link: ?id=
            const focus = <?php echo json_encode($focus); ?>;
            if (focus) {
                const c = document.getElementById('doc-' + focus);
                if (c) { state.view = c.dataset.off === '1' ? 'archived' : 'active'; state.cat = 'all'; state.q = ''; $('#rhQ').value = ''; }
                apply(false);
                if (c) { c.classList.add('focus'); c.scrollIntoView({ block: 'center' }); setTimeout(() => c.classList.remove('focus'), 2600); }
            } else apply(false);

            // ---- add and edit (admins)
            async function send(data, onProgress) {
                const fd = data instanceof FormData ? data : Object.entries(data).reduce((f, [k, v]) => (f.append(k, v), f), new FormData());
                const d = await new Promise((res, rej) => {
                    const x = new XMLHttpRequest(); x.open('POST', 'resourcehub.php'); x.setRequestHeader('X-Requested-With', 'fetch');
                    if (onProgress) x.upload.onprogress = (ev) => ev.lengthComputable && onProgress(ev.loaded / ev.total);
                    x.onload = () => { try { res(JSON.parse(x.responseText)); } catch (e) { rej(new Error('Could not save. Please try again.')); } };
                    x.onerror = () => rej(new Error('No connection. Please try again.'));
                    x.send(fd);
                });
                if (!d.success) throw new Error(d.message || 'Could not save.');
                try { sessionStorage.setItem('rhToast', d.message); } catch (e) { }
                const u = new URLSearchParams(location.search); u.delete('id'); if (d.id && data.get?.('action') !== undefined) u.set('id', d.id);
                location.href = location.pathname + (u.toString() ? '?' + u : '');
            }
            const formEl = $('#rhFormEl'); if (!formEl) return;
            const form = new bootstrap.Modal('#rhForm');
            const fileIn = $('#rhFile'), drop = $('#rhDrop');
            const showFile = () => {
                const f = fileIn.files[0];
                $('.t', drop).innerHTML = f ? `<span class="f">${esc(f.name)}</span> · ${(f.size / 1048576).toFixed(1)} MB · <u>change</u>` : (formEl.action.value === 'edit' ? 'Keep the current file, or drop a new one to <u>replace it</u>' : 'Drop the file here or <u>choose a file</u>');
            };
            fileIn.addEventListener('change', showFile);
            formEl.addEventListener('input', () => { $('#rhErr').hidden = true; });
            ['dragover', 'dragenter'].forEach(ev => drop.addEventListener(ev, (e) => { e.preventDefault(); drop.classList.add('over'); }));
            ['dragleave', 'drop'].forEach(ev => drop.addEventListener(ev, () => drop.classList.remove('over')));
            drop.addEventListener('drop', (e) => { e.preventDefault(); if (e.dataTransfer.files.length) { fileIn.files = e.dataTransfer.files; showFile(); } });
            function openForm(card) {
                formEl.reset(); $('#rhErr').hidden = true; $('#rhProg').style.display = 'none';
                const edit = !!card;
                formEl.action.value = edit ? 'edit' : 'add';
                formEl.policyid.value = edit ? card.dataset.id : '';
                $('#rhFormTitle').textContent = edit ? 'Edit document' : 'Add document';
                $('#rhSave').textContent = edit ? 'Save changes' : 'Add document';
                $('#rhFileLabel').innerHTML = edit ? 'File <span class="text-muted fw-normal">(optional, replaces the current one)</span>' : 'File';
                if (edit) {
                    formEl.policyname.value = card.dataset.name; formEl.remarks.value = card.dataset.about || '';
                    const r = formEl.querySelector(`input[name=policytype][value="${CSS.escape(card.dataset.cat)}"]`); if (r) r.checked = true;
                } else if (state.cat !== 'all') {
                    const r = formEl.querySelector(`input[name=policytype][value="${CSS.escape(state.cat)}"]`); if (r) r.checked = true;
                }
                showFile(); form.show(); setTimeout(() => $('#rhName').focus(), 300);
            }
            $('#rhAddBtn').addEventListener('click', () => openForm(null));
            formEl.addEventListener('submit', (e) => {
                e.preventDefault();
                const err = (m) => { $('#rhErr').textContent = m; $('#rhErr').hidden = false; };
                const f = fileIn.files[0];
                if (!formEl.policyname.value.trim()) { err('Please give the document a name.'); $('#rhName').focus(); return; }
                if (!formEl.querySelector('input[name=policytype]:checked')) { err('Please choose a category.'); return; }
                if (formEl.action.value === 'add' && !f) { err('Please choose the file to upload.'); return; }
                if (f && f.size > <?php echo RH_MAX_MB; ?> * 1048576) { err('The file is larger than <?php echo RH_MAX_MB; ?> MB.'); return; }
                $('#rhErr').hidden = true; $('#rhSave').disabled = true; $('#rhSave').innerHTML = '<span class="spinner-border spinner-border-sm me-2"></span>' + (f ? 'Uploading…' : 'Saving…');
                if (f) { $('#rhProg').style.display = 'block'; }
                send(new FormData(formEl), (p) => { $('#rhProg i').style.width = Math.round(p * 100) + '%'; })
                    .catch((ex) => { err(ex.message); $('#rhSave').disabled = false; $('#rhSave').textContent = formEl.action.value === 'edit' ? 'Save changes' : 'Add document'; $('#rhProg').style.display = 'none'; });
            });
        })();
    </script>
</body>

</html>
