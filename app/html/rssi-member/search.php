<?php
require_once __DIR__ . "/../../bootstrap.php";
include("../../util/login_util.php");
require_once __DIR__ . "/../../util/portal_search.php";

if (!isLoggedIn("aid")) {
    $_SESSION["login_redirect"] = $_SERVER["PHP_SELF"];
    $_SESSION["login_redirect_params"] = $_GET;
    header("Location: index.php");
    exit;
}
validation();

/*
 * Portal search results (util/portal_search.php): pages that match, like a web search – title, where it is in the
 * menu, a short description with the words highlighted and what matched – and a Records tab with students,
 * associates and applicants for people who can see them. Only pages the person can open are shown.
 */
$h = fn($v) => htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');
$q = trim(mb_substr((string)($_GET['q'] ?? ''), 0, 100));
$tab = in_array($_GET['tab'] ?? '', ['records', 'docs'], true) ? $_GET['tab'] : 'pages';
$t0 = microtime(true);
$pages = $q !== '' ? ps_search($q, 40) : [];
$records = $q !== '' ? ps_records($con, $q, 10) : [];
$nRec = array_sum(array_map(fn($g) => count($g['rows']), $records));
$docs = $q !== '' ? ps_documents($con, $q, 20) : [];   // Resource Hub documents
$nDoc = count($docs);
// open the tab that has something: a document that matches the whole phrase comes before pages that match only part
$phraseDoc = $docs && (mb_stripos($docs[0]['name'], $q) !== false || mb_stripos($docs[0]['desc'], $q) !== false);
if (!isset($_GET['tab']) && $phraseDoc && !($pages && mb_stripos($pages[0]['title'], $q) !== false)) $tab = 'docs';
$have = ['pages' => (bool)$pages, 'records' => (bool)$nRec, 'docs' => (bool)$nDoc];
if (!$have[$tab]) foreach (['pages', 'docs', 'records'] as $t) if ($have[$t]) { $tab = $t; break; }
$ms = (int)round((microtime(true) - $t0) * 1000);
$suggest = ($q !== '' && !$pages && !$nRec && !$nDoc) ? ps_suggest($q) : [];
$popular = ['home.php', 'leave.php', 'document.php', 'reimbursement.php', 'attendx.php', 'my_appraisal.php', 'create_ticket.php', 'fee_collection.php'];
$popular = array_values(array_filter($popular, fn($p) => isset(ps_index()[$p]) && MenuConfig::canAccessPage($p)));
$tabUrl = fn($t) => 'search.php?' . http_build_query(['q' => $q, 'tab' => $t]);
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
    <style>
        .sr-box { display: flex; gap: 8px; max-width: 720px; }
        .sr-box .form-control { border-radius: 999px; padding: .6rem 1.1rem; font-size: 1rem; }
        .sr-box .btn { border-radius: 999px; padding: .55rem 1.2rem; }
        .sr-meta { font-size: .8rem; color: var(--rm-sub); margin: 8px 4px 0; }
        .sr-tabs { display: flex; gap: 4px; border-bottom: 1px solid var(--rm-line); margin: 14px 0 6px; }
        .sr-tabs a { padding: 9px 14px; color: var(--rm-sub); text-decoration: none; font-weight: 600; font-size: .9rem; border-bottom: 2px solid transparent; }
        .sr-tabs a.on { color: var(--rm-brand); border-color: var(--rm-brand); }
        .sr-tabs .n { font-size: .72rem; background: #eef1f5; border-radius: 999px; padding: 1px 7px; margin-left: 4px; }
        .sr-card { background: #fff; border: 1px solid var(--rm-line); border-radius: var(--rm-radius); padding: 4px 22px 10px; margin-top: 14px; max-width: 860px; }
        .sr-card .sr-tabs { margin-top: 0; }
        .sr-list { max-width: 780px; }
        .sr-item { padding: 14px 4px 16px; border-bottom: 1px solid var(--rm-line); }
        .sr-item:last-child { border-bottom: 0; }
        .sr-crumb { font-size: .78rem; color: var(--rm-sub); display: flex; gap: 6px; align-items: center; flex-wrap: wrap; }
        .sr-crumb .u { color: #188038; }
        .sr-title { font-size: 1.12rem; font-weight: 600; color: #1a0dab; text-decoration: none; display: inline-block; margin: 2px 0 3px; }
        .sr-title:hover { text-decoration: underline; }
        .sr-snip { font-size: .88rem; color: #4d5156; line-height: 1.5; }
        .sr-snip mark, .sr-title mark, .sr-tag mark { background: #fff3b0; color: inherit; padding: 0 1px; border-radius: 2px; }
        .sr-title mark { background: transparent; text-decoration: underline; text-decoration-color: #fbbc04; text-decoration-thickness: 2px; }
        .sr-tags { margin-top: 6px; display: flex; gap: 6px; flex-wrap: wrap; }
        .sr-tag { font-size: .74rem; background: #f1f3f4; color: #3c4043; border-radius: 999px; padding: 2px 9px; }
        .sr-tag b { font-weight: 600; color: #5f6368; }
        .sr-from { font-size: .8rem; margin-top: 4px; }
        .sr-rec { display: flex; align-items: center; gap: 12px; padding: 10px 4px; border-bottom: 1px solid var(--rm-line); }
        .sr-rec .av { width: 36px; height: 36px; border-radius: 50%; background: var(--rm-brand-soft); color: var(--rm-brand); display: flex; align-items: center; justify-content: center; font-weight: 700; flex: none; }
        .sr-rec .nm { font-weight: 600; }
        .sr-rec .nm a { color: #1a0dab; text-decoration: none; }
        .sr-rec .nm a:hover { text-decoration: underline; }
        .sr-grp { font-size: .74rem; text-transform: uppercase; letter-spacing: .05em; color: var(--rm-sub); font-weight: 700; margin: 18px 4px 4px; }
        .sr-empty { padding: 30px 4px; color: var(--rm-sub); }
        .sr-pop a { display: inline-block; margin: 4px 6px 0 0; padding: 4px 12px; border: 1px solid var(--rm-line); border-radius: 999px; font-size: .84rem; text-decoration: none; }
        [data-theme="dark"] .sr-card { background: var(--dk-surface); border-color: var(--dk-line); }
        [data-theme="dark"] .sr-title, [data-theme="dark"] .sr-rec .nm a { color: #8ab4f8; }
        [data-theme="dark"] .sr-crumb .u { color: #81c995; }
        [data-theme="dark"] .sr-snip { color: #bdc1c6; }
        [data-theme="dark"] .sr-tag { background: #303134; color: #e8eaed; }
        [data-theme="dark"] .sr-snip mark, [data-theme="dark"] .sr-tag mark { background: #5c4b00; }
    </style>
</head>

<body class="rm">
    <?php include 'includes/header.php'; ?>
    <?php include 'inactive_session_expire_check.php'; ?>

    <main id="main" class="main">
        <section class="section">
            <form method="get" action="search.php" class="sr-box" role="search">
                <input type="search" name="q" class="form-control" value="<?= $h($q) ?>" placeholder="Search pages, how-tos, students, associates…" autofocus aria-label="Search">

                <button class="btn btn-primary"><i class="bi bi-search"></i></button>
            </form>

            <?php if ($q === ''): ?>
                <div class="sr-card sr-empty">Type what you are looking for – a page ("leave approval"), a task ("apply reimbursement"), a field ("IFSC") or a person's name or ID.
                    <?php if ($popular): ?><div class="sr-pop mt-3"><div class="small fw-semibold mb-1">Popular pages</div><?php foreach ($popular as $p): ?><a href="<?= $h($p) ?>"><?= $h(ps_index()[$p]['title']) ?></a><?php endforeach; ?></div><?php endif; ?>
                </div>
            <?php else: ?>
                <div class="sr-meta"><?= count($pages) ?> page<?= count($pages) === 1 ? '' : 's' ?><?= $nDoc ? ' · ' . $nDoc . ' document' . ($nDoc === 1 ? '' : 's') : '' ?><?= $records ? ' · ' . $nRec . ' record' . ($nRec === 1 ? '' : 's') : '' ?> for “<?= $h($q) ?>” (<?= $ms ?> ms)</div>
                <div class="sr-card">
                <?php if ($pages || $nRec || $nDoc): ?>
                    <nav class="sr-tabs">
                        <a href="<?= $h($tabUrl('pages')) ?>" class="<?= $tab === 'pages' ? 'on' : '' ?>"><i class="bi bi-file-earmark-text"></i> Pages<span class="n"><?= count($pages) ?></span></a>
                        <?php if ($nDoc): ?><a href="<?= $h($tabUrl('docs')) ?>" class="<?= $tab === 'docs' ? 'on' : '' ?>"><i class="bi bi-folder2-open"></i> Documents<span class="n"><?= $nDoc ?></span></a><?php endif; ?>
                        <?php if ($nRec): ?><a href="<?= $h($tabUrl('records')) ?>" class="<?= $tab === 'records' ? 'on' : '' ?>"><i class="bi bi-people"></i> Records<span class="n"><?= $nRec ?></span></a><?php endif; ?>
                    </nav>
                <?php endif; ?>

                <?php if ($tab === 'pages' && $pages): ?>
                    <div class="sr-list">
                        <?php foreach ($pages as $r): ?>
                            <div class="sr-item">
                                <div class="sr-crumb"><i class="bi bi-window"></i><span><?= $h($r['section'] ?: 'Phoenix Portal') ?></span><span>›</span><span class="u"><?= $h($r['page']) ?></span></div>
                                <a class="sr-title" href="<?= $h($r['url']) ?>"><?= $r['title_html'] ?></a>
                                <?php if ($r['snippet'] !== ''): ?><div class="sr-snip"><?= $r['snippet'] ?></div><?php endif; ?>
                                <?php if ($r['tags']): ?><div class="sr-tags"><?php foreach ($r['tags'] as [$lab, $txt]): ?><span class="sr-tag"><b><?= $h($lab) ?>:</b> <?= $txt ?></span><?php endforeach; ?></div><?php endif; ?>
                                <?php if (!$r['direct']): ?><div class="sr-from ui-sub text-muted"><i class="bi bi-box-arrow-in-right"></i> Opened from <a href="<?= $h($r['url']) ?>"><?= $h($r['home_title']) ?></a> (it needs a record chosen there)</div><?php endif; ?>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php elseif ($tab === 'docs' && $nDoc): ?>
                    <div class="sr-list">
                        <div class="sr-grp"><i class="bi bi-folder2-open"></i> Resource Hub · <a href="resourcehub.php" class="text-decoration-none">open Resource Hub</a></div>
                        <?php foreach ($docs as $d): ?>
                            <div class="sr-item">
                                <div class="sr-crumb"><i class="bi bi-folder2-open"></i><span>Resource Hub</span><span>›</span><span><?= $h($d['cat'] ?: 'Document') ?></span><?= $d['date'] ? '<span>·</span><span>' . $h($d['date']) . '</span>' : '' ?></div>
                                <a class="sr-title" href="<?= $h($d['hub']) ?>"><?= ps_mark($d['name'], ps_tokens($q)) ?></a>
                                <?php if ($d['desc'] !== ''): ?><div class="sr-snip"><?= ps_mark(mb_strimwidth($d['desc'], 0, 220, '…'), ps_tokens($q)) ?></div><?php endif; ?>
                                <div class="sr-tags"><a class="sr-tag text-decoration-none" href="<?= $h($d['hub']) ?>"><i class="bi bi-search"></i> Show in Resource Hub</a><?php if ($d['file'] !== ''): ?> <a class="sr-tag text-decoration-none" href="<?= $h($d['file']) ?>" target="_blank" rel="noopener"><i class="bi bi-box-arrow-up-right"></i> Open the file</a><?php endif; ?></div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php elseif ($tab === 'records' && $nRec): ?>
                    <div class="sr-list">
                        <?php foreach ($records as $g): ?>
                            <div class="sr-grp"><i class="bi <?= $h($g['icon']) ?>"></i> <?= $h($g['label']) ?> · <a href="<?= $h($g['list']) ?>" class="text-decoration-none">open list</a></div>
                            <?php foreach ($g['rows'] as [$id, $name, $sub, $st, $url]): ?>
                                <div class="sr-rec">
                                    <div class="av"><?= $h(mb_strtoupper(mb_substr((string)$name, 0, 1)) ?: '?') ?></div>
                                    <div class="flex-grow-1">
                                        <div class="nm"><?= $url ? '<a href="' . $h($url) . '">' . ps_mark((string)$name, ps_tokens($q)) . '</a>' : ps_mark((string)$name, ps_tokens($q)) ?> <span class="text-muted small"><?= ps_mark((string)$id, ps_tokens($q)) ?></span></div>
                                        <div class="small text-muted"><?= $h($sub) ?></div>
                                    </div>
                                    <span class="rm-pill <?= in_array(strtolower((string)$st), ['active', 'approved', 'recommended', 'offer extended'], true) ? 'ok' : 'muted' ?>"><?= $h($st ?: '–') ?></span>
                                </div>
                            <?php endforeach; ?>
                        <?php endforeach; ?>
                    </div>
                <?php else: ?>
                    <div class="sr-empty">
                        <div class="fw-semibold mb-1">No results for “<?= $h($q) ?>”.</div>
                        Try fewer or different words, e.g. “leave” instead of “leave application status”.
                        <?php if ($suggest): ?><div class="mt-3">Did you mean: <?php foreach ($suggest as $i => $s): ?><?= $i ? ', ' : '' ?><a href="<?= $h($s['page']) ?>"><?= $h($s['title']) ?></a><?php endforeach; ?>?</div><?php endif; ?>
                        <?php if ($popular): ?><div class="sr-pop mt-3"><div class="small fw-semibold mb-1">Popular pages</div><?php foreach ($popular as $p): ?><a href="<?= $h($p) ?>"><?= $h(ps_index()[$p]['title']) ?></a><?php endforeach; ?></div><?php endif; ?>
                    </div>
                <?php endif; ?>
                </div>
            <?php endif; ?>
        </section>
    </main>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script src="../assets_new/js/main.js"></script>
</body>

</html>
