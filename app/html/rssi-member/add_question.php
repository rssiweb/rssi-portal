<?php
require_once __DIR__ . "/../../bootstrap.php";
include("../../util/login_util.php");
require_once __DIR__ . "/../../util/iexplore_media.php";

// Ensure the user is logged in
if (!isLoggedIn("aid")) {
    $_SESSION["login_redirect"] = $_SERVER["PHP_SELF"];
    $_SESSION["login_redirect_params"] = $_GET;
    header("Location: index.php");
    exit;
}
validation();
?>
<?php
// Fetch categories from the database
$query = "SELECT id, name FROM test_categories WHERE is_active=true ORDER BY name";
$result = pg_query($con, $query);

// Check for errors
if (!$result) {
    die("Error fetching categories: " . pg_last_error($con));
}

$categories = [];
$categoryNames = [];
while ($row = pg_fetch_assoc($result)) {
    $categories[] = $row;
    $categoryNames[$row['id']] = $row['name'];
}
?>
<?php
/* =====================================================================
 * Duplicate detection helpers
 * A question is a DUPLICATE only when ALL of these are identical:
 *   - category
 *   - question text   (ignoring case and extra spaces)
 *   - set of options  (ignoring case, extra spaces and option order)
 * Same text with different options, or a different category, is allowed.
 * ===================================================================== */

function h($s)
{
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

function normText($s)
{
    $s = (string)$s;
    $t = preg_replace('/[\s\x{00A0}]+/u', ' ', $s);
    if ($t === null) {
        $t = $s;
    }
    return mb_strtolower(trim($t), 'UTF-8');
}

function optionSetKey(array $texts)
{
    $n = array_map('normText', $texts);
    sort($n, SORT_STRING);
    return json_encode($n, JSON_UNESCAPED_UNICODE);
}

/**
 * Look for an identical question (same category + text + options) already in the DB.
 * Inactive questions are included, so a deactivated question cannot be re-added.
 * To ignore inactive ones, add "AND is_active = true" to the query below.
 */
function findExistingDuplicate($con, $categoryId, $text, array $optTexts)
{
    $nText  = normText($text);
    $optKey = optionSetKey($optTexts);

    $res = pg_query_params(
        $con,
        "SELECT id, question_text, correct_option, is_active
         FROM test_questions
         WHERE category_id = $1
           AND lower(btrim(regexp_replace(question_text, '[\\s\\u00a0]+', ' ', 'g'))) = $2"
           . (qb_has_col($con, 'test_questions', 'question_image') ? " AND COALESCE(question_image, '') = ''" : ''),
        [$categoryId, $nText]
    );
    if (!$res) {
        return null;
    }

    while ($row = pg_fetch_assoc($res)) {
        if (normText($row['question_text']) !== $nText) {
            continue;
        }
        $optRes = pg_query_params(
            $con,
            "SELECT option_key, option_text FROM test_options WHERE question_id = $1 ORDER BY option_key",
            [$row['id']]
        );
        $existing = $optRes ? pg_fetch_all($optRes) : [];
        if (!$existing) {
            $existing = [];
        }
        if (optionSetKey(array_column($existing, 'option_text')) === $optKey) {
            return [
                'id'             => (int)$row['id'],
                'is_active'      => ($row['is_active'] === 't'),
                'correct_option' => $row['correct_option'],
                'question_text'  => $row['question_text'],
                'options'        => $existing,
            ];
        }
    }
    return null;
}

/**
 * Flatten the submitted form into a list of questions (in the order the user entered them)
 * and mark each one as duplicate / not duplicate.
 */
/** The picture uploaded for set $s, question $q (questionImage[s][q]), or null. */
function pickImage($s, $q)
{
    $f = $_FILES['questionImage'] ?? null;
    if (!$f || !isset($f['name'][$s][$q])) return null;
    $one = [];
    foreach (['name', 'type', 'tmp_name', 'error', 'size'] as $k) $one[$k] = $f[$k][$s][$q] ?? null;
    return ($one['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE ? null : $one;
}

function analyzeUpload($con, $questionSets, array $categoryNames)
{
    $items = [];
    $seen  = [];   // duplicates inside the same upload
    $si = 0;

    foreach ((array)$questionSets as $setKey => $set) {
        $category = $set['category'] ?? '';
        $language = $set['language'] ?? '';
        $qi = 0;

        foreach ((array)($set['questions'] ?? []) as $qKey => $question) {
            $text = (string)($question['text'] ?? '');

            // Options in entered order; remember which form number maps to which position
            $options = [];
            $posByKey = [];
            $pos = 0;
            foreach ((array)($question['options'] ?? []) as $k => $o) {
                $options[] = (string)($o['text'] ?? '');
                $posByKey[(string)$k] = $pos++;
            }
            $correctRaw = isset($question['correct']) ? (string)$question['correct'] : null;
            $correctPos = ($correctRaw !== null && isset($posByKey[$correctRaw])) ? $posByKey[$correctRaw] : null;

            $item = [
                'set'           => $si + 1,
                'q'             => $qi + 1,
                'category'      => $category,
                'category_name' => $categoryNames[$category] ?? $category,
                'language'      => $language,
                'text'          => $text,
                'options'       => $options,
                'correct_pos'   => $correctPos,
                'dup'           => null,
                'image'         => pickImage($setKey, $qKey),
                'has_image'     => !empty($question['has_image']),
            ];
            if ($item['image']) $item['has_image'] = true;

            // A question with a picture is never treated as a duplicate (the picture makes it different)
            $batchKey = md5($category . '|' . normText($text) . '|' . optionSetKey($options));
            if ($item['has_image']) {
                // no duplicate check
            } elseif (isset($seen[$batchKey])) {
                $item['dup'] = [
                    'type'    => 'batch',
                    'ref_set' => $seen[$batchKey]['set'],
                    'ref_q'   => $seen[$batchKey]['q'],
                ];
            } else {
                $seen[$batchKey] = ['set' => $si + 1, 'q' => $qi + 1];
                $existing = findExistingDuplicate($con, $category, $text, $options);
                if ($existing) {
                    $item['dup'] = ['type' => 'existing'] + $existing;
                }
            }

            $items[] = $item;
            $qi++;
        }
        $si++;
    }
    return $items;
}

/* ---------------------------------------------------------------------
 * 1) AJAX endpoint used by the preview: only CHECKS, saves nothing
 * --------------------------------------------------------------------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'check_duplicates') {
    header('Content-Type: application/json; charset=utf-8');
    $items = analyzeUpload($con, $_POST['questionSets'] ?? [], $categoryNames);
    $out = [];
    foreach ($items as $item) {
        if ($item['dup']) {
            $out[($item['set'] - 1) . '-' . ($item['q'] - 1)] = $item['dup'];
        }
    }
    echo json_encode(['duplicates' => $out], JSON_UNESCAPED_UNICODE);
    exit;
}

/* ---------------------------------------------------------------------
 * 2) Real submit: save new questions, skip duplicates, remember a report
 * --------------------------------------------------------------------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // Too large a post (many big pictures): PHP drops the whole form
    if (empty($_POST) && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
        $_SESSION['qb_report'] = ['error' => 'The upload was too large for the server. Add fewer pictures at a time, or use smaller pictures.'];
        header("Location: " . $_SERVER['REQUEST_URI']);
        exit;
    }
    $hasImageCol = qb_has_col($con, 'test_questions', 'question_image');
    pg_query($con, "BEGIN");

    try {
        // Serialise bulk uploads so two people cannot insert the same question at the same time
        pg_query($con, "SELECT pg_advisory_xact_lock(727001)");

        $items   = analyzeUpload($con, $_POST['questionSets'] ?? [], $categoryNames);
        $saved   = 0;
        $pictures = 0;
        $skipped = [];

        foreach ($items as $item) {
            if ($item['dup']) {
                unset($item['image']);
                $skipped[] = $item;   // not inserted
                continue;
            }
            if (count($item['options']) < 1 || $item['correct_pos'] === null) {
                throw new Exception("Set {$item['set']}, Question {$item['q']}: please select the correct option.");
            }

            $correctOptionKey = chr(65 + $item['correct_pos']); // 0 -> A, 1 -> B ...

            // Picture: check it, then save it to Google Drive
            $imageLink = null;
            if ($item['image']) {
                if (!$hasImageCol) {
                    throw new Exception("Pictures cannot be saved yet: run migrations/iexplore_question_images_feedback.sql first.");
                }
                [$okImg, $imgErr, $mime] = qb_check_image($item['image']);
                if (!$okImg) {
                    throw new Exception("Set {$item['set']}, Question {$item['q']}: $imgErr");
                }
                $imageLink = qb_upload_image($item['image'], $mime, 'question_' . date('Ymd_His') . '_' . bin2hex(random_bytes(3)));
            }

            $result = $hasImageCol
                ? pg_query_params(
                    $con,
                    "INSERT INTO test_questions (question_text, category_id, correct_option, created_by, q_language, question_image)
                     VALUES ($1, $2, $3, $4, $5, $6) RETURNING id",
                    [$item['text'], $item['category'], $correctOptionKey, $associatenumber, $item['language'], $imageLink]
                )
                : pg_query_params(
                    $con,
                    "INSERT INTO test_questions (question_text, category_id, correct_option, created_by, q_language)
                     VALUES ($1, $2, $3, $4, $5) RETURNING id",
                    [$item['text'], $item['category'], $correctOptionKey, $associatenumber, $item['language']]
                );
            if (!$result) {
                throw new Exception("Error inserting question: " . pg_last_error($con));
            }
            $questionId = pg_fetch_result($result, 0, 'id');

            foreach ($item['options'] as $pos => $optionText) {
                $ok = pg_query_params(
                    $con,
                    "INSERT INTO test_options (question_id, option_key, option_text) VALUES ($1, $2, $3)",
                    [$questionId, chr(65 + $pos), $optionText]
                );
                if (!$ok) {
                    throw new Exception("Error inserting option: " . pg_last_error($con));
                }
            }
            $saved++;
            if ($imageLink) $pictures++;
        }

        pg_query($con, "COMMIT");
        $_SESSION['qb_report'] = ['saved' => $saved, 'pictures' => $pictures, 'total' => count($items), 'skipped' => $skipped];
    } catch (Exception $e) {
        pg_query($con, "ROLLBACK");
        $_SESSION['qb_report'] = ['error' => $e->getMessage()];
    }

    // Post/Redirect/Get: prevents re-submission on refresh and lets us show the report
    header("Location: " . $_SERVER['REQUEST_URI']);
    exit;
}

// Read (and clear) the report from the previous submit
$report = $_SESSION['qb_report'] ?? null;
unset($_SESSION['qb_report']);

/* ---------------------------------------------------------------------
 * Small render helpers for the report
 * --------------------------------------------------------------------- */
function renderYourOptions(array $item)
{
    $html = '<ul class="list-unstyled mb-0">';
    foreach ($item['options'] as $pos => $text) {
        $isCorrect = ($item['correct_pos'] === $pos);
        $html .= '<li>' . chr(65 + $pos) . ': ' . h($text)
            . ($isCorrect ? ' <span class="text-success">(Correct)</span>' : '') . '</li>';
    }
    return $html . '</ul>';
}

function renderExistingOptions(array $dup)
{
    $html = '<ul class="list-unstyled mb-0">';
    foreach ($dup['options'] as $o) {
        $isCorrect = ($o['option_key'] === $dup['correct_option']);
        $html .= '<li>' . h($o['option_key']) . ': ' . h($o['option_text'])
            . ($isCorrect ? ' <span class="text-success">(Correct)</span>' : '') . '</li>';
    }
    return $html . '</ul>';
}
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <?php include 'includes/meta.php' ?>
    <link href="../img/favicon.ico" rel="icon">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-rbsA2VBKQhggwzxH7pPCaAqO46MgnOM80zW1RWuH61DGLwZJEdK2Kadq2F9CUG65" crossorigin="anonymous">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <link href="../assets_new/css/style.css?v=1.1.0" rel="stylesheet">
    <link href="../assets_new/css/rssi-modern.css" rel="stylesheet">
    <style>
        .aq-set { border: 1px solid var(--rm-line); border-radius: var(--rm-radius); background: #fff; margin-bottom: 16px; }
        .aq-set-head { display: flex; flex-wrap: wrap; gap: 10px; align-items: flex-end; padding: 14px 16px; border-bottom: 1px solid var(--rm-line); background: #f7f9fc; border-radius: var(--rm-radius) var(--rm-radius) 0 0; }
        .aq-set-head .t { font-weight: 700; margin-right: auto; align-self: center; }
        .aq-set-head .form-select { min-width: 200px; }
        .aq-set-head label { font-size: .76rem; color: var(--rm-sub); margin-bottom: 2px; display: block; }
        .aq-q { padding: 14px 16px; border-top: 1px solid var(--rm-line); }
        .aq-q:first-child { border-top: 0; }
        .aq-q-head { display: flex; justify-content: space-between; align-items: center; margin-bottom: 6px; }
        .aq-q-head b { font-size: .9rem; }
        .aq-opt { display: flex; align-items: center; gap: 8px; margin-bottom: 6px; }
        .aq-opt .k { width: 26px; height: 26px; border-radius: 50%; background: #eef1f6; color: var(--rm-sub); display: inline-flex; align-items: center; justify-content: center; font-size: .8rem; font-weight: 700; flex: none; }
        .aq-opt.ok .k { background: var(--rm-ok-soft); color: var(--rm-ok); }
        .aq-opt .form-control { flex: 1; }
        .aq-opt .cr { display: flex; align-items: center; gap: 4px; font-size: .8rem; color: var(--rm-sub); cursor: pointer; margin: 0; white-space: nowrap; }
        .aq-opt.ok .cr { color: var(--rm-ok); font-weight: 600; }
        .aq-foot { padding: 10px 16px 14px; }
        .aq-bar { position: sticky; bottom: 0; z-index: 5; background: #fff; border: 1px solid var(--rm-line); border-radius: var(--rm-radius); box-shadow: 0 -4px 16px rgba(20, 40, 80, .08); padding: 10px 14px; display: flex; flex-wrap: wrap; gap: 8px; align-items: center; }
        .aq-cmp { border: 1px solid var(--rm-line); border-radius: var(--rm-radius); margin-bottom: 12px; }
        .aq-cmp-h { padding: 8px 12px; background: var(--rm-warn-soft); border-radius: var(--rm-radius) var(--rm-radius) 0 0; font-size: .88rem; }
        .aq-cmp .row > div { padding: 10px 14px; }
        .aq-ok { color: var(--rm-ok); font-weight: 600; }
        .pv-q { border: 1px solid var(--rm-line); border-radius: var(--rm-radius); padding: 10px 14px; margin-bottom: 10px; }
        .pv-q.dup { border-color: #f1b5b5; background: #fff8f8; }
        .aq-img { display: flex; align-items: flex-start; gap: 10px; margin-bottom: 8px; }
        .aq-img img { max-width: 220px; max-height: 160px; border: 1px solid var(--rm-line); border-radius: 8px; background: #fafafa; }
        .aq-img small { color: var(--rm-sub); display: block; }
        .pv-img { max-width: 260px; max-height: 180px; border: 1px solid var(--rm-line); border-radius: 8px; display: block; margin: 4px 0 6px; }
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
            <?php if ($report) : ?>
                <?php if (isset($report['error'])) : ?>
                    <div class="alert alert-danger"><b>Nothing was saved.</b> <?php echo h($report['error']); ?></div>
                <?php else : ?>
                    <div class="alert alert-success alert-dismissible"><b><?php echo (int) $report['saved']; ?> of <?php echo (int) $report['total']; ?> question(s) saved<?php echo !empty($report['pictures']) ? ', ' . (int) $report['pictures'] . ' with a picture' : ''; ?>.</b> <a href="question_dashboard.php">See them in the Question Dashboard</a><button type="button" class="btn-close" data-bs-dismiss="alert"></button></div>
                    <?php if (!empty($report['skipped'])) : ?>
                        <div class="card">
                            <div class="card-body">
                                <h5 class="card-title"><?php echo count($report['skipped']); ?> not saved <span>· they are duplicates</span></h5>
                                <p class="small text-muted">If one is not really a duplicate, change its text or options and add it again.</p>
                                <?php foreach ($report['skipped'] as $item) : ?>
                                    <div class="aq-cmp">
                                        <div class="aq-cmp-h">Set <?php echo (int) $item['set']; ?>, question <?php echo (int) $item['q']; ?> · <?php echo h($item['category_name']); ?> · <?php echo h($item['language']); ?></div>
                                        <div class="row g-0">
                                            <div class="col-md-6">
                                                <div class="small text-muted mb-1">You entered (not saved)</div>
                                                <p class="mb-1"><?php echo nl2br(h($item['text'])); ?></p>
                                                <?php echo renderYourOptions($item); ?>
                                            </div>
                                            <div class="col-md-6 border-start">
                                                <?php if ($item['dup']['type'] === 'existing') : ?>
                                                    <div class="small text-muted mb-1">Already in the question bank · ID <?php echo (int) $item['dup']['id']; ?> <span class="rm-pill <?php echo $item['dup']['is_active'] ? 'ok' : 'muted'; ?>"><?php echo $item['dup']['is_active'] ? 'Active' : 'Inactive'; ?></span></div>
                                                    <p class="mb-1"><?php echo nl2br(h($item['dup']['question_text'])); ?></p>
                                                    <?php echo renderExistingOptions($item['dup']); ?>
                                                <?php else : ?>
                                                    <div class="small text-muted mb-1">Repeated in the same upload</div>
                                                    <p class="mb-0">Same as <b>set <?php echo (int) $item['dup']['ref_set']; ?>, question <?php echo (int) $item['dup']['ref_q']; ?></b>, which was saved.</p>
                                                <?php endif; ?>
                                            </div>
                                        </div>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        </div>
                    <?php endif; ?>
                <?php endif; ?>
            <?php endif; ?>

            <?php if (!$categories): ?>
                <div class="alert alert-warning">There are no active question categories yet. <a href="manage_question_category.php">Add a category</a> first.</div>
            <?php endif; ?>

            <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
                <p class="small text-muted mb-0">Put questions of the same category and language in one set. Tick the right answer for each question, and add a picture if the question needs one. Duplicates are found before anything is saved.</p>
                <a href="question_dashboard.php" class="btn btn-sm btn-light"><i class="bi bi-list-check"></i> Question Dashboard</a>
            </div>

            <form id="questionsForm" method="POST" autocomplete="off" enctype="multipart/form-data">
                <div id="sets"></div>
                <button type="button" class="btn btn-light mb-3" id="addSetBtn"><i class="bi bi-plus-lg"></i> Add another set</button>
                <div class="aq-bar">
                    <span id="tally" class="small"></span>
                    <button type="submit" class="btn btn-primary ms-auto" id="saveQuestionsBtn"><i class="bi bi-eye"></i> Check and preview</button>
                </div>
            </form>
        </section>
    </main>

    <!-- Preview -->
    <div class="modal fade" id="previewModal" data-bs-backdrop="static" tabindex="-1">
        <div class="modal-dialog modal-dialog-scrollable modal-xl">
            <div class="modal-content">
                <div class="modal-header"><h5 class="modal-title">Check before saving</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
                <div class="modal-body" id="previewBody"></div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-light" id="backBtn" data-bs-dismiss="modal">Back and edit</button>
                    <button type="button" class="btn btn-primary" id="confirmSubmitBtn">Save</button>
                </div>
            </div>
        </div>
    </div>

    <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/js/bootstrap.bundle.min.js" integrity="sha384-kenU1KFdBIe4zVF0s0G1M5b4hcpxyD9F7jL+jjXkk+Q2h455rYXK/7HAuoJl+0I4" crossorigin="anonymous"></script>
    <script src="../assets_new/js/main.js"></script>
    <script>
        (function() {
            const CATS = <?php echo json_encode($categories, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE); ?>;
            const LANGS = ['Hindi', 'English'];
            const $ = id => document.getElementById(id);
            const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
            const nl2br = s => esc(s).replace(/\n/g, '<br>');
            const L = i => String.fromCharCode(65 + i);
            // Counters only go up, so field names never collide after removals
            let setN = 0, qN = 0, oN = 0;

            function optHtml(s, q) {
                const o = ++oN;
                return `<div class="aq-opt" data-o="${o}"><span class="k"></span>
                    <input type="text" class="form-control form-control-sm" name="questionSets[${s}][questions][${q}][options][${o}][text]" required>
                    <label class="cr" title="Mark as the right answer"><input type="radio" class="form-check-input m-0" name="questionSets[${s}][questions][${q}][correct]" value="${o}" required> Right</label>
                    <button type="button" class="btn btn-sm btn-light" data-rmopt title="Remove option"><i class="bi bi-x"></i></button></div>`;
            }
            function qHtml(s) {
                const q = ++qN;
                return `<div class="aq-q" data-q="${q}">
                    <div class="aq-q-head"><b></b><button type="button" class="btn btn-sm btn-light" data-rmq title="Remove question"><i class="bi bi-trash"></i></button></div>
                    <textarea class="form-control mb-2" name="questionSets[${s}][questions][${q}][text]" rows="2" placeholder="Type the question" required></textarea>
                    <input type="file" accept="image/jpeg,image/png,image/webp,image/gif" name="questionImage[${s}][${q}]" data-img hidden>
                    <input type="hidden" name="questionSets[${s}][questions][${q}][has_image]" value="" data-hasimg>
                    <div class="aq-img" data-imgbox hidden><img alt="Question picture"><div><small data-imginfo></small><button type="button" class="btn btn-sm btn-link px-0 text-danger" data-rmimg>Remove picture</button></div></div>
                    <div data-opts>${optHtml(s, q) + optHtml(s, q) + optHtml(s, q) + optHtml(s, q)}</div>
                    <button type="button" class="btn btn-sm btn-link px-0" data-addopt><i class="bi bi-plus"></i> Option</button>
                    <button type="button" class="btn btn-sm btn-link px-0 ms-3" data-addimg><i class="bi bi-image"></i> <span>Add picture</span></button></div>`;
            }
            function addSet() {
                const s = ++setN;
                const prev = [...document.querySelectorAll('.aq-set')].pop();
                const pc = prev ? prev.querySelector('[data-cat]').value : '', pl = prev ? prev.querySelector('[data-lang]').value : '';
                const el = document.createElement('div');
                el.className = 'aq-set';
                el.dataset.s = s;
                el.innerHTML = `<div class="aq-set-head"><span class="t"></span>
                        <div><label>Category</label><select class="form-select form-select-sm" data-cat name="questionSets[${s}][category]" required><option value="">Choose</option>${CATS.map(c => `<option value="${c.id}">${esc(c.name)}</option>`).join('')}</select></div>
                        <div><label>Language</label><select class="form-select form-select-sm" data-lang name="questionSets[${s}][language]" required><option value="">Choose</option>${LANGS.map(l => `<option>${l}</option>`).join('')}</select></div>
                        <button type="button" class="btn btn-sm btn-light" data-rmset title="Remove set"><i class="bi bi-x-lg"></i></button></div>
                    <div data-qs>${qHtml(s)}</div>
                    <div class="aq-foot"><button type="button" class="btn btn-sm btn-outline-primary" data-addq><i class="bi bi-plus-lg"></i> Question</button></div>`;
                $('sets').appendChild(el);
                el.querySelector('[data-cat]').value = pc;
                el.querySelector('[data-lang]').value = pl;
                renumber();
                el.querySelector(pc && pl ? 'textarea' : '[data-cat]').focus();
            }
            function renumber() {
                const sets = [...document.querySelectorAll('.aq-set')];
                let total = 0;
                sets.forEach((set, si) => {
                    set.querySelector('.t').textContent = 'Set ' + (si + 1);
                    set.querySelector('[data-rmset]').hidden = sets.length === 1;
                    const qs = [...set.querySelectorAll('.aq-q')];
                    total += qs.length;
                    qs.forEach((q, qi) => {
                        q.querySelector('.aq-q-head b').textContent = 'Question ' + (qi + 1);
                        q.querySelector('[data-rmq]').hidden = qs.length === 1;
                        const opts = [...q.querySelectorAll('.aq-opt')];
                        opts.forEach((o, oi) => {
                            o.querySelector('.k').textContent = L(oi);
                            o.querySelector('input[type=text]').placeholder = 'Option ' + L(oi);
                            o.querySelector('[data-rmopt]').hidden = opts.length <= 1;
                            o.classList.toggle('ok', o.querySelector('input[type=radio]').checked);
                        });
                    });
                });
                $('tally').textContent = `${total} question${total === 1 ? '' : 's'} in ${sets.length} set${sets.length === 1 ? '' : 's'}`;
            }

            $('sets').addEventListener('click', e => {
                const b = e.target.closest('button');
                if (!b) return;
                const set = b.closest('.aq-set'), q = b.closest('.aq-q');
                if (b.hasAttribute('data-addq')) { set.querySelector('[data-qs]').insertAdjacentHTML('beforeend', qHtml(set.dataset.s)); renumber(); set.querySelector('.aq-q:last-child textarea').focus(); }
                if (b.hasAttribute('data-addopt')) { q.querySelector('[data-opts]').insertAdjacentHTML('beforeend', optHtml(set.dataset.s, q.dataset.q)); renumber(); q.querySelector('.aq-opt:last-child input[type=text]').focus(); }
                if (b.hasAttribute('data-rmopt')) { b.closest('.aq-opt').remove(); renumber(); }
                if (b.hasAttribute('data-addimg')) q.querySelector('[data-img]').click();
                if (b.hasAttribute('data-rmimg')) setImage(q, null);
                if (b.hasAttribute('data-rmq')) { q.remove(); renumber(); }
                if (b.hasAttribute('data-rmset') && confirm('Remove this set and its questions?')) { set.remove(); renumber(); }
            });
            $('sets').addEventListener('change', e => {
                if (e.target.type === 'radio') renumber();
                if (e.target.matches('[data-img]')) pickImage(e.target);
            });

            /* ---------- Pictures: shrink big photos in the browser before upload ---------- */
            const MAX_SIDE = 1600, MAX_BYTES = 5 * 1024 * 1024;
            function setImage(q, file) {
                const input = q.querySelector('[data-img]'), box = q.querySelector('[data-imgbox]');
                if (q._url) URL.revokeObjectURL(q._url);
                q._url = null;
                if (!file) {
                    input.value = '';
                    box.hidden = true;
                    q.querySelector('[data-hasimg]').value = '';
                    q.querySelector('[data-addimg] span').textContent = 'Add picture';
                    return;
                }
                const dt = new DataTransfer();
                dt.items.add(file);
                input.files = dt.files;
                q._url = URL.createObjectURL(file);
                box.querySelector('img').src = q._url;
                box.querySelector('[data-imginfo]').textContent = file.name + ' · ' + Math.max(1, Math.round(file.size / 1024)) + ' KB';
                box.hidden = false;
                q.querySelector('[data-hasimg]').value = '1';
                q.querySelector('[data-addimg] span').textContent = 'Change picture';
            }
            async function pickImage(input) {
                const q = input.closest('.aq-q'), f = input.files[0];
                if (!f) return;
                if (!/^image\/(jpeg|png|webp|gif)$/.test(f.type)) { alert('Choose a JPG, PNG, WEBP or GIF picture.'); setImage(q, null); return; }
                let out = f;
                if (f.type !== 'image/gif') {
                    try {
                        const img = await new Promise((ok, no) => { const i = new Image(); i.onload = () => ok(i); i.onerror = no; i.src = URL.createObjectURL(f); });
                        const scale = Math.min(1, MAX_SIDE / Math.max(img.naturalWidth, img.naturalHeight));
                        if (scale < 1 || f.size > 700 * 1024) {
                            const c = document.createElement('canvas');
                            c.width = Math.round(img.naturalWidth * scale);
                            c.height = Math.round(img.naturalHeight * scale);
                            const ctx = c.getContext('2d');
                            ctx.fillStyle = '#fff';
                            ctx.fillRect(0, 0, c.width, c.height);
                            ctx.drawImage(img, 0, 0, c.width, c.height);
                            const blob = await new Promise(ok => c.toBlob(ok, 'image/jpeg', 0.88));
                            if (blob && blob.size < f.size) out = new File([blob], f.name.replace(/\.\w+$/, '') + '.jpg', { type: 'image/jpeg' });
                        }
                        URL.revokeObjectURL(img.src);
                    } catch (e) { /* keep the original */ }
                }
                if (out.size > MAX_BYTES) { alert('The picture is larger than 5 MB. Choose a smaller one.'); setImage(q, null); return; }
                setImage(q, out);
            }
            // Enter in the last option adds a new one
            $('sets').addEventListener('keydown', e => {
                if (e.key !== 'Enter' || !e.target.matches('.aq-opt input[type=text]')) return;
                e.preventDefault();
                const opt = e.target.closest('.aq-opt');
                if (opt.nextElementSibling) opt.nextElementSibling.querySelector('input[type=text]').focus();
                else opt.closest('.aq-q').querySelector('[data-addopt]').click();
            });
            $('addSetBtn').addEventListener('click', addSet);

            /* ---------- Preview with duplicate check ---------- */
            function collect() {
                return [...document.querySelectorAll('.aq-set')].map(set => ({
                    el: set,
                    category: set.querySelector('[data-cat]').value,
                    language: set.querySelector('[data-lang]').value,
                    questions: [...set.querySelectorAll('.aq-q')].map(q => ({
                        el: q,
                        img: q._url || null,
                        text: q.querySelector('textarea').value,
                        options: [...q.querySelectorAll('.aq-opt')].map(o => ({ text: o.querySelector('input[type=text]').value, ok: o.querySelector('input[type=radio]').checked }))
                    }))
                }));
            }
            let refs = [];
            async function preview() {
                const btn = $('saveQuestionsBtn');
                btn.disabled = true;
                btn.innerHTML = '<span class="spinner-border spinner-border-sm"></span> Looking for duplicates…';
                let dups = {}, failed = false;
                try {
                    const fd = new FormData($('questionsForm'));
                    [...fd.keys()].filter(k => k.startsWith('questionImage')).forEach(k => fd.delete(k));
                    fd.append('action', 'check_duplicates');
                    const r = await fetch(location.href, { method: 'POST', body: fd, credentials: 'same-origin' });
                    if (!r.ok) throw new Error();
                    dups = (await r.json()).duplicates || {};
                } catch (e) { failed = true; }
                btn.disabled = false;
                btn.innerHTML = '<i class="bi bi-eye"></i> Check and preview';
                const sets = collect();
                refs = sets.map(s => s.questions.map(q => q.el));
                let total = 0, nd = 0, html = '';
                sets.forEach((s, si) => {
                    const cat = CATS.find(c => String(c.id) === s.category);
                    html += `<h6 class="mt-2">Set ${si + 1} <span class="text-muted fw-normal">· ${esc(cat ? cat.name : '')} · ${esc(s.language)}</span></h6>`;
                    s.questions.forEach((q, qi) => {
                        total++;
                        const d = dups[si + '-' + qi];
                        if (d) nd++;
                        const mine = q.options.map((o, i) => `<div class="${o.ok ? 'aq-ok' : ''}">${L(i)}. ${esc(o.text)}${o.ok ? ' ✓' : ''}</div>`).join('');
                        html += `<div class="pv-q ${d ? 'dup' : ''}"><div class="mb-1"><b>${qi + 1}.</b> ${nl2br(q.text)} ${d ? '<span class="rm-pill bad ms-1">Duplicate: will not be saved</span>' : ''}</div>${q.img ? `<img class="pv-img" src="${q.img}" alt="Question picture">` : ''}`;
                        if (!d) html += `<div class="small">${mine}</div>`;
                        else {
                            html += `<div class="row small mt-2"><div class="col-md-6"><div class="text-muted mb-1">Yours</div>${mine}</div><div class="col-md-6 border-start">`;
                            html += d.type === 'existing' ?
                                `<div class="text-muted mb-1">Already in the bank · ID ${d.id} <span class="rm-pill ${d.is_active ? 'ok' : 'muted'}">${d.is_active ? 'Active' : 'Inactive'}</span></div><div class="mb-1">${nl2br(d.question_text)}</div>` +
                                d.options.map(o => `<div class="${o.option_key === d.correct_option ? 'aq-ok' : ''}">${esc(o.option_key)}. ${esc(o.option_text)}${o.option_key === d.correct_option ? ' ✓' : ''}</div>`).join('') :
                                `<div class="text-muted mb-1">Repeated in this upload</div>Same as <b>set ${d.ref_set}, question ${d.ref_q}</b>.`;
                            html += `</div></div><button type="button" class="btn btn-sm btn-outline-danger mt-2" data-drop="${si}-${qi}">Remove it from the upload</button>`;
                        }
                        html += '</div>';
                    });
                });
                const n = total - nd;
                const top = failed ? '<div class="alert alert-secondary">Could not check for duplicates just now. Any duplicates are still skipped when you save.</div>' :
                    nd ? `<div class="alert alert-warning"><b>${nd} of ${total} are duplicates and will not be saved.</b> ${n ? `The other ${n} will be saved.` : 'Nothing new to save.'}</div>` :
                    `<div class="alert alert-success">No duplicates. ${total} question${total === 1 ? '' : 's'} will be saved.</div>`;
                $('previewBody').innerHTML = top + html;
                $('confirmSubmitBtn').disabled = !failed && n === 0;
                $('confirmSubmitBtn').textContent = failed ? 'Save' : `Save ${n} question${n === 1 ? '' : 's'}`;
                bootstrap.Modal.getOrCreateInstance($('previewModal')).show();
            }
            $('previewBody').addEventListener('click', e => {
                const b = e.target.closest('[data-drop]');
                if (!b) return;
                const [si, qi] = b.dataset.drop.split('-').map(Number);
                const q = refs[si] && refs[si][qi];
                if (!q) return;
                const set = q.closest('.aq-set');
                if (set.querySelectorAll('.aq-q').length <= 1) {
                    if (document.querySelectorAll('.aq-set').length <= 1) { q.querySelector('textarea').value = ''; bootstrap.Modal.getOrCreateInstance($('previewModal')).hide(); renumber(); return; }
                    set.remove();
                } else q.remove();
                renumber();
                preview();
            });
            $('questionsForm').addEventListener('submit', e => {
                e.preventDefault();
                if (!document.querySelectorAll('.aq-q').length) return;
                preview();
            });
            $('confirmSubmitBtn').addEventListener('click', () => {
                $('backBtn').disabled = true;
                $('confirmSubmitBtn').disabled = true;
                $('confirmSubmitBtn').innerHTML = '<span class="spinner-border spinner-border-sm"></span> Saving…';
                $('questionsForm').submit();
            });
            window.addEventListener('beforeunload', e => {
                if ($('confirmSubmitBtn').disabled && $('backBtn').disabled) return;
                if ([...document.querySelectorAll('.aq-q textarea')].some(t => t.value.trim())) { e.preventDefault(); e.returnValue = ''; }
            });

            addSet();
        })();
    </script>
</body>

</html>
