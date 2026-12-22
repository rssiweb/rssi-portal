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
require_once __DIR__ . '/holistic_util.php';
require_once __DIR__ . '/config/menu_config.php';
if (!function_exists('processImageUrl') && is_file(__DIR__ . '/../image_functions.php')) include_once __DIR__ . '/../image_functions.php';

$id = (int)($_GET['id'] ?? 0);
$card = $id ? hc_load($con, $id) : null;
$isAdmin = ($role === 'Admin' && $filterstatus === 'Active');
$isTeacher = $card && (string)$card['teacher_id'] === (string)$associatenumber;
$canView = $card && hc_can_view($card);   // the class teacher, or Admin / Offline Manager (view only)
$canList = MenuConfig::canAccessPage('holistic_cards.php');
$canEdit = $canView && $isTeacher && $card['status'] !== 'Submitted' && $filterstatus === 'Active';
$template = hc_template();
$levels = hc_levels();
$longNotes = hc_long_notes();

/** Previous / next student for the same teacher, exam and class (the order of the worklist) */
function hc_neighbours($con, array $card): array
{
    $r = pg_query_params($con, "SELECT hc.id FROM holistic_cards hc LEFT JOIN rssimyprofile_student s ON s.student_id = hc.student_id
        WHERE hc.teacher_id = $1 AND hc.exam_type = $2 AND hc.academic_year = $3 AND hc.class IS NOT DISTINCT FROM $4
        ORDER BY s.studentname, hc.id", [$card['teacher_id'], $card['exam_type'], $card['academic_year'], $card['class']]);
    $ids = $r ? array_map('intval', array_column(pg_fetch_all($r) ?: [], 'id')) : [];
    $i = array_search((int)$card['id'], $ids, true);
    return [
        'prev' => ($i !== false && $i > 0) ? $ids[$i - 1] : null,
        'next' => ($i !== false && $i < count($ids) - 1) ? $ids[$i + 1] : null,
        'pos' => $i === false ? 0 : $i + 1,
        'count' => count($ids),
    ];
}

/* ---------------- Save draft / Submit ---------------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $card) {
    $action = $_POST['action'] ?? '';
    $errors = [];
    if (!$canEdit) $errors[] = $card['status'] === 'Submitted' ? 'This card is already submitted. Ask an Admin to unlock it for corrections.' : 'Only the assigned class teacher can edit this card.';
    if (!in_array($action, ['save', 'save_next', 'submit'], true)) $errors[] = 'Unknown action.';

    $ratings = [];
    $notes = [];
    foreach ($template as $sk => $sec) {
        foreach ($sec['items'] as $ik => $_) {
            $v = (int)($_POST['rating'][$ik] ?? 0);
            if (isset($levels[$v])) $ratings[$ik] = $v;
        }
        $n = trim(preg_replace('/\s+/u', ' ', (string)($_POST['section_note'][$sk] ?? '')));
        if (mb_strlen($n) > HC_NOTE_MAX) $errors[] = $sec['title'] . ': the note must be at most ' . HC_NOTE_MAX . ' characters.';
        if ($n !== '') $notes[$sk] = $n;
    }
    $num = function ($key, $min, $max, $label) use (&$errors) {
        $v = trim((string)($_POST[$key] ?? ''));
        if ($v === '') return null;
        if (!is_numeric($v) || $v < $min || $v > $max) { $errors[] = "$label must be between $min and $max."; return null; }
        return round((float)$v, 1);
    };
    $height = $num('height_cm', 40, 220, 'Height (cm)');
    $weight = $num('weight_kg', 5, 150, 'Weight (kg)');
    $long = [];
    foreach ($longNotes as $k => [$label, $required]) {
        $v = trim(str_replace("\r\n", "\n", (string)($_POST[$k] ?? '')));
        if (mb_strlen($v) > HC_LONG_MAX) $errors[] = "$label must be at most " . HC_LONG_MAX . ' characters.';
        $long[$k] = $v === '' ? null : $v;
        if ($action === 'submit' && $required && mb_strlen($v) < 10) {
            $errors[] = $v === '' ? "$label: not written yet."
                : "$label: too short. Write at least one full sentence (10 characters or more; it has " . mb_strlen($v) . ").";
        }
    }
    if ($action === 'submit') {
        foreach ($template as $sec) {
            $missing = array_values(array_filter($sec['items'], fn($ik) => !isset($ratings[$ik]), ARRAY_FILTER_USE_KEY));
            if ($missing) $errors[] = $sec['title'] . ': choose a rating for ' . implode(', ', $missing) . '.';
        }
    }

    if ($errors) {
        $_SESSION['hc_flash'] = ['danger', implode("\n", $errors)];
        $_SESSION['hc_post'] = $_POST;   // keep what was typed
        header("Location: holistic_card_edit.php?id=$id");
        exit;
    }
    $submit = $action === 'submit';
    $r = pg_query_params($con, "UPDATE holistic_cards SET ratings = $1, section_notes = $2, height_cm = $3, weight_kg = $4,
            overall_remarks = $5, strengths = $6, areas_to_improve = $7, parent_suggestions = $8,
            status = $9, updated_by = $10, updated_on = NOW(), submitted_on = CASE WHEN $9 = 'Submitted' THEN NOW() ELSE submitted_on END
        WHERE id = $11 AND teacher_id = $10 AND status <> 'Submitted'",
        [json_encode($ratings ?: new stdClass()), json_encode($notes ?: new stdClass()), $height, $weight,
         $long['overall_remarks'], $long['strengths'], $long['areas_to_improve'], $long['parent_suggestions'],
         $submit ? 'Submitted' : 'Draft', $associatenumber, $id]);
    if (!$r || pg_affected_rows($r) !== 1) {
        error_log('[holistic_card_edit] ' . pg_last_error($con));
        $_SESSION['hc_flash'] = ['danger', 'Could not save the card. Please try again.'];
        $_SESSION['hc_post'] = $_POST;
        header("Location: holistic_card_edit.php?id=$id");
        exit;
    }
    $nb = hc_neighbours($con, $card);
    $name = $card['studentname'] ?: $card['student_id'];
    if ($submit) {
        $_SESSION['hc_flash'] = ['success', "Submitted the holistic card of $name." . ($nb['next'] ? ' Here is the next student.' : '')];
        header('Location: ' . ($nb['next'] ? "holistic_card_edit.php?id={$nb['next']}" : "holistic_card_edit.php?id=$id"));
    } elseif ($action === 'save_next' && $nb['next']) {
        $_SESSION['hc_flash'] = ['success', "Saved $name as a draft. Here is the next student."];
        header("Location: holistic_card_edit.php?id={$nb['next']}");
    } else {
        $_SESSION['hc_flash'] = ['success', "Saved as a draft. You can come back and finish it any time before submitting."];
        header("Location: holistic_card_edit.php?id=$id");
    }
    exit;
}

$flash = $_SESSION['hc_flash'] ?? null;
$posted = $_SESSION['hc_post'] ?? null;   // values from a save that failed
unset($_SESSION['hc_flash'], $_SESSION['hc_post']);

if ($canView) {
    $nb = hc_neighbours($con, $card);
    $val = [
        'ratings' => $posted ? array_map('intval', (array)($posted['rating'] ?? [])) : $card['ratings'],
        'notes'   => $posted ? (array)($posted['section_note'] ?? []) : $card['section_notes'],
        'height'  => $posted ? ($posted['height_cm'] ?? '') : $card['height_cm'],
        'weight'  => $posted ? ($posted['weight_kg'] ?? '') : $card['weight_kg'],
    ];
    foreach ($longNotes as $k => $_) $val[$k] = $posted ? ($posted[$k] ?? '') : $card[$k];
    [$done, $total] = hc_progress($val['ratings']);
}
$dis = (!empty($canEdit)) ? '' : 'disabled';
$suggest = null;
if (!empty($canEdit)) {
    $hist = hc_history_suggestions($con, $card);
    $firstName = trim(explode(' ', trim((string)($card['studentname'] ?: '')))[0] ?? '') ?: 'The child';
    $suggest = [
        'name'    => $firstName,
        'items'   => array_merge(...array_values(array_map(fn($sec) => $sec['items'], $template))),
        'phrases' => hc_item_phrases(),
        'overall' => hc_overall_phrases(),
        'history' => $hist['history'],
        'last'    => $hist['last'],
    ];
}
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
        .hc-head { display: flex; flex-wrap: wrap; gap: 1rem; align-items: center; }
        .hc-photo { width: 64px; height: 64px; border-radius: 12px; object-fit: cover; background: #eef1f8; border: 1px solid #e3e6ea; }
        .hc-name { font-size: 18px; font-weight: 600; color: #18214d; }
        .hc-meta { color: #6b7280; font-size: 13px; }
        .hc-nav { margin-left: auto; display: flex; gap: .4rem; align-items: center; }
        .hc-prog { min-width: 180px; }
        .hc-bar { height: 7px; background: #eef0f5; border-radius: 4px; overflow: hidden; }
        .hc-bar span { display: block; height: 100%; background: #4154f1; transition: width .2s; }
        .hc-sec { border: 1px solid #e6e9f2; border-radius: 14px; margin-bottom: 1rem; background: #fff; }
        .hc-sec-h { display: flex; align-items: center; gap: .6rem; padding: .75rem 1rem; border-bottom: 1px solid #eef0f5; }
        .hc-sec-h i { color: #4154f1; font-size: 18px; }
        .hc-sec-h h6 { margin: 0; font-weight: 600; color: #18214d; }
        .hc-sec-h .cnt { margin-left: auto; font-size: 12px; color: #6b7280; }
        .hc-item { display: flex; flex-wrap: wrap; align-items: center; gap: .5rem 1rem; padding: .55rem 1rem; border-bottom: 1px dashed #f0f1f6; }
        .hc-item:last-child { border-bottom: 0; }
        .hc-item.missing { background: #fff6f6; }
        .hc-item .lbl { flex: 1 1 260px; font-size: 14px; color: #2b3445; }
        .hc-levels { display: flex; flex-wrap: wrap; gap: .35rem; }
        .hc-lv { border: 1.5px solid #d7dcea; background: #fff; color: #3a4257; border-radius: 999px; padding: .2rem .75rem; font-size: 13px; }
        .hc-lv:hover { border-color: #4154f1; color: #4154f1; background: #fff; }
        .btn-check:checked + .hc-lv.l1 { background: #f97316; border-color: #f97316; color: #fff; }
        .btn-check:checked + .hc-lv.l2 { background: #eab308; border-color: #eab308; color: #fff; }
        .btn-check:checked + .hc-lv.l3 { background: #22a06b; border-color: #22a06b; color: #fff; }
        .btn-check:checked + .hc-lv.l4 { background: #4154f1; border-color: #4154f1; color: #fff; }
        .btn-check:disabled + .hc-lv { opacity: .55; }
        .btn-check:checked:disabled + .hc-lv { opacity: 1; }
        .hc-sec-note { padding: .7rem 1rem .8rem; background: #fafbff; border-top: 1px solid #eef0f5; border-radius: 0 0 14px 14px; }
        .hc-sec-note label { color: #3a4257; }
        .hc-field-msg { font-size: 12.5px; color: #c0392b; margin-top: 3px; min-height: 0; }
        textarea.is-missing { border-color: #e35d5d; box-shadow: 0 0 0 .15rem rgba(227, 93, 93, .15); }
        .hc-sugg { margin-top: .45rem; }
        .hc-sugg-h { font-size: 12px; color: #6b7280; margin-bottom: .25rem; }
        .hc-sugg-h span { color: #9aa1b5; margin-left: .25rem; }
        .hc-sugg-h i { color: #e0a800; }
        .hc-chips { display: flex; flex-wrap: wrap; gap: .3rem; }
        .hc-chip { border: 1px dashed #c9cfe2; background: #fff; color: #3a4257; border-radius: 999px; padding: .15rem .65rem; font-size: 12.5px; text-align: left; cursor: pointer; max-width: 100%; }
        .hc-chip:hover { border-style: solid; border-color: #4154f1; color: #4154f1; background: #f5f7ff; }
        .hc-chip.used { opacity: .45; }
        .hc-chip .src { font-size: 10.5px; color: #9aa1b5; margin-right: .3rem; text-transform: uppercase; letter-spacing: .03em; }
        .hc-chip.last { border-color: #8fb3ff; }
        #hcProblems ul { margin: .3rem 0 0; }
        #hcProblems a { color: inherit; }
        .hc-actions { position: sticky; bottom: 0; background: #fff; border-top: 1px solid #e3e6ea; padding: .8rem 1rem; display: flex; flex-wrap: wrap; gap: .5rem; align-items: center; z-index: 5; box-shadow: 0 -2px 8px rgba(0,0,0,.04); }
        .hc-legend span { font-size: 12px; margin-right: .6rem; white-space: nowrap; }
        .hc-legend i { font-size: 10px; }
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
            <?php if (!$card): ?>
                <?= hc_denied_panel('Holistic card not found', 'This card does not exist or was removed. Please open it again from your list.', $canList ? 'holistic_cards.php' : 'home.php', $canList ? 'Back to holistic cards' : 'Back to home') ?>
            <?php elseif (!$canView): ?>
                <?= hc_denied_panel("You don't have access to this card", 'Holistic progress cards can be opened only by the class teacher they are assigned to, and by Admin or Offline Manager. If you should be preparing this card, ask an Admin to assign it to you.', $canList ? 'holistic_cards.php' : 'home.php', $canList ? 'Back to holistic cards' : 'Back to home') ?>
            <?php else: ?>
                <div class="card">
                    <div class="card-body pt-3">
                        <div class="hc-head mb-3">
                            <?php if (!empty($card['photourl'])): ?>
                                <img class="hc-photo" src="<?= hc_e(function_exists('processImageUrl') ? processImageUrl($card['photourl']) : $card['photourl']) ?>" alt="" onerror="this.style.visibility='hidden'">
                            <?php endif; ?>
                            <div>
                                <div class="hc-name"><?= hc_e($card['studentname'] ?: $card['student_id']) ?> <?= hc_status_badge($card['status']) ?></div>
                                <div class="hc-meta"><?= hc_e($card['student_id']) ?> · <?= hc_e(trim(($card['category'] ?? '') . ' / ' . ($card['class'] ?? ''), ' /')) ?><?= $card['location_name'] ? ' · ' . hc_e($card['location_name']) : '' ?></div>
                                <div class="hc-meta"><?= hc_e($card['exam_type']) ?> <?= hc_e($card['academic_year']) ?> · Class teacher: <?= hc_e($card['teacher_name'] ?: $card['teacher_id']) ?></div>
                            </div>
                            <div class="hc-nav">
                                <div class="hc-prog">
                                    <div class="d-flex justify-content-between small text-muted mb-1"><span id="progText"><?= $done ?>/<?= $total ?> rated</span><span>Student <?= $nb['pos'] ?> of <?= $nb['count'] ?></span></div>
                                    <div class="hc-bar"><span id="progBar" style="width:<?= $total ? round($done * 100 / $total) : 0 ?>%"></span></div>
                                </div>
                                <a class="btn btn-sm btn-outline-secondary hc-go <?= $nb['prev'] ? '' : 'disabled' ?>" href="<?= $nb['prev'] ? 'holistic_card_edit.php?id=' . $nb['prev'] : '#' ?>" title="Previous student"><i class="bi bi-chevron-left"></i></a>
                                <a class="btn btn-sm btn-outline-secondary hc-go <?= $nb['next'] ? '' : 'disabled' ?>" href="<?= $nb['next'] ? 'holistic_card_edit.php?id=' . $nb['next'] : '#' ?>" title="Next student"><i class="bi bi-chevron-right"></i></a>
                                <?php if (MenuConfig::canAccessPage('holistic_cards.php')): ?>
                                    <a class="btn btn-sm btn-outline-primary hc-go" href="holistic_cards.php?<?= hc_e(http_build_query(['exam_type' => $card['exam_type'], 'academic_year' => $card['academic_year'], 'class' => $card['class']])) ?>"><i class="bi bi-list-ul"></i> List</a>
                                <?php endif; ?>
                            </div>
                        </div>

                        <?php if ($flash):
                            $lines = array_values(array_filter(explode("\n", $flash[1]))); ?>
                            <div class="alert alert-<?= hc_e($flash[0]) ?>">
                                <?php if ($flash[0] === 'danger' && count($lines) > 0): ?>
                                    <strong><i class="bi bi-exclamation-triangle"></i> <?= count($lines) === 1 ? 'One thing' : count($lines) . ' things' ?> to fix before this card can be submitted:</strong>
                                    <ul class="mb-0 mt-1"><?php foreach ($lines as $l): ?><li><?= hc_e($l) ?></li><?php endforeach; ?></ul>
                                <?php else: ?><?= hc_e($flash[1]) ?><?php endif; ?>
                            </div>
                        <?php endif; ?>
                        <div class="alert alert-danger d-none" id="hcProblems" role="alert" tabindex="-1"></div>
                        <?php if ($card['status'] === 'Submitted'): ?>
                            <div class="alert alert-success d-flex flex-wrap align-items-center gap-2">
                                <i class="bi bi-lock"></i> Submitted on <?= hc_e(date('d M Y, g:i A', strtotime($card['submitted_on']))) ?>. The card is locked<?= $isAdmin ? '' : '; ask an Admin to unlock it if something needs correcting' ?>.
                                <?php if (MenuConfig::canAccessPage('print-holistic.php')): ?>
                                    <a class="ms-auto btn btn-sm btn-outline-success" target="_blank" href="print-holistic.php?<?= hc_e(http_build_query(['student_id' => $card['student_id'], 'exam_type' => $card['exam_type'], 'academic_year' => $card['academic_year']])) ?>"><i class="bi bi-printer"></i> Print</a>
                                <?php endif; ?>
                            </div>
                        <?php elseif (!$canEdit): ?>
                            <div class="alert alert-info"><i class="bi bi-eye"></i> View only: this card is prepared by <?= hc_e($card['teacher_name'] ?: $card['teacher_id']) ?><?= $card['status'] === 'Draft' ? ' and is still a draft' : ($card['status'] === 'Assigned' ? ' and has not been started yet' : '') ?>.</div>
                        <?php endif; ?>

                        <div class="hc-legend mb-2 text-muted">
                            Scale:
                            <?php foreach ($levels as $n => $t): ?><span><i class="bi bi-circle-fill" style="color:<?= ['', '#f97316', '#eab308', '#22a06b', '#4154f1'][$n] ?>"></i> <?= hc_e($t) ?></span><?php endforeach; ?>
                        </div>

                        <form method="post" id="hcForm" novalidate>
                            <?php foreach ($template as $sk => $sec):
                                $secTotal = count($sec['items']);
                                $secDone = count(array_filter(array_keys($sec['items']), fn($k) => isset($levels[(int)($val['ratings'][$k] ?? 0)]))); ?>
                                <div class="hc-sec" data-sec="<?= hc_e($sk) ?>">
                                    <div class="hc-sec-h"><i class="bi <?= hc_e($sec['icon']) ?>"></i><h6><?= hc_e($sec['title']) ?></h6><span class="cnt"><span class="sec-done"><?= $secDone ?></span>/<?= $secTotal ?></span></div>
                                    <?php if ($sk === 'physical'): ?>
                                        <div class="row g-2 px-3 pt-2">
                                            <div class="col-6 col-md-3">
                                                <label class="form-label small mb-1" for="height_cm">Height (cm)</label>
                                                <input type="number" step="0.1" min="40" max="220" class="form-control form-control-sm" id="height_cm" name="height_cm" value="<?= hc_e($val['height']) ?>" <?= $dis ?>>
                                            </div>
                                            <div class="col-6 col-md-3">
                                                <label class="form-label small mb-1" for="weight_kg">Weight (kg)</label>
                                                <input type="number" step="0.1" min="5" max="150" class="form-control form-control-sm" id="weight_kg" name="weight_kg" value="<?= hc_e($val['weight']) ?>" <?= $dis ?>>
                                            </div>
                                        </div>
                                    <?php endif; ?>
                                    <?php foreach ($sec['items'] as $ik => $label):
                                        $cur = (int)($val['ratings'][$ik] ?? 0); ?>
                                        <div class="hc-item" data-item="<?= hc_e($ik) ?>">
                                            <div class="lbl"><?= hc_e($label) ?></div>
                                            <div class="hc-levels" role="radiogroup" aria-label="<?= hc_e($label) ?>">
                                                <?php foreach ($levels as $n => $t): $rid = 'r_' . $ik . '_' . $n; ?>
                                                    <input type="radio" class="btn-check" name="rating[<?= hc_e($ik) ?>]" id="<?= $rid ?>" value="<?= $n ?>" <?= $cur === $n ? 'checked' : '' ?> <?= $dis ?>>
                                                    <label class="btn hc-lv l<?= $n ?>" for="<?= $rid ?>"><?= hc_e($t) ?></label>
                                                <?php endforeach; ?>
                                            </div>
                                        </div>
                                    <?php endforeach; ?>
                                    <div class="hc-sec-note">
                                        <label class="form-label small fw-semibold mb-1" for="note_<?= hc_e($sk) ?>"><i class="bi bi-pencil"></i> Teacher's note on <?= hc_e(strtolower($sec['title'])) ?> <span class="text-muted fw-normal">(optional, printed under this section)</span></label>
                                        <textarea class="form-control hc-note" id="note_<?= hc_e($sk) ?>" name="section_note[<?= hc_e($sk) ?>]" rows="2" maxlength="<?= HC_NOTE_MAX ?>"
                                            placeholder="e.g. what you observed in <?= hc_e(strtolower($sec['title'])) ?> this term" <?= $dis ?>><?= hc_e($val['notes'][$sk] ?? '') ?></textarea>
                                        <div class="form-text text-end"><span class="hc-count">0</span>/<?= HC_NOTE_MAX ?></div>
                                    </div>
                                </div>
                            <?php endforeach; ?>

                            <div class="hc-sec">
                                <div class="hc-sec-h"><i class="bi bi-chat-square-text"></i><h6>Teacher's notes</h6><span class="cnt">Use the <i class="bi bi-magic" style="font-size:12px;color:#6b7280"></i> button in a box to rephrase what you wrote</span></div>
                                <div class="row g-3 p-3">
                                    <?php foreach ($longNotes as $k => [$label, $required, $ph]): ?>
                                        <div class="col-md-6">
                                            <label class="form-label" for="<?= $k ?>"><?= hc_e($label) ?><?= $required ? '<span class="text-danger">*</span>' : ' <span class="text-muted small">(optional)</span>' ?></label>
                                            <textarea class="form-control" id="<?= $k ?>" name="<?= $k ?>" rows="4" maxlength="<?= HC_LONG_MAX ?>" placeholder="<?= hc_e($ph) ?>" <?= $required ? 'data-required="1"' : '' ?> data-label="<?= hc_e($label) ?>" <?= $dis ?>><?= hc_e($val[$k]) ?></textarea>
                                            <div class="hc-field-msg" data-for="<?= $k ?>"></div>
                                            <?php if ($canEdit): ?>
                                                <div class="hc-sugg" data-note="<?= $k ?>">
                                                    <div class="hc-sugg-h"><i class="bi bi-lightbulb"></i> Suggested lines <span>click to add, then edit as needed</span></div>
                                                    <div class="hc-chips"></div>
                                                </div>
                                            <?php endif; ?>
                                        </div>
                                    <?php endforeach; ?>
                                </div>
                            </div>

                            <?php if ($canEdit): ?>
                                <div class="hc-actions">
                                    <span class="small text-muted me-auto" id="dirtyNote"></span>
                                    <button type="submit" name="action" value="save" class="btn btn-outline-primary"><i class="bi bi-save"></i> Save draft</button>
                                    <?php if ($nb['next']): ?>
                                        <button type="submit" name="action" value="save_next" class="btn btn-outline-primary"><i class="bi bi-save"></i> Save &amp; next <i class="bi bi-chevron-right"></i></button>
                                    <?php endif; ?>
                                    <button type="submit" name="action" value="submit" class="btn btn-success" id="submitBtn"><i class="bi bi-send-check"></i> Submit</button>
                                </div>
                            <?php endif; ?>
                        </form>
                    </div>
                </div>
            <?php endif; ?>
        </section>
    </main>

    <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/js/bootstrap.bundle.min.js" integrity="sha384-kenU1KFdBIe4zVF0s0G1M5b4hcpxyD9F7jL+jjXkk+Q2h455rYXK/7HAuoJl+0I4" crossorigin="anonymous"></script>
    <script src="../assets_new/js/main.js"></script>
    <?php if (!empty($canEdit)): ?>
        <script src="../assets_new/js/text-refiner.js?v=1.2.0"></script>
        <script>
            (function() {
                const form = document.getElementById('hcForm');
                let dirty = false, sending = false;
                const items = () => Array.from(form.querySelectorAll('.hc-item'));
                function progress() {
                    let done = 0;
                    items().forEach(it => { if (it.querySelector('input:checked')) done++; });
                    document.getElementById('progText').textContent = done + '/' + items().length + ' rated';
                    document.getElementById('progBar').style.width = Math.round(done * 100 / items().length) + '%';
                    form.querySelectorAll('.hc-sec[data-sec]').forEach(s => {
                        const el = s.querySelector('.sec-done');
                        if (el) el.textContent = Array.from(s.querySelectorAll('.hc-item')).filter(i => i.querySelector('input:checked')).length;
                    });
                    return done;
                }
                form.addEventListener('change', e => {
                    dirty = true;
                    document.getElementById('dirtyNote').textContent = 'Unsaved changes';
                    const it = e.target.closest('.hc-item');
                    if (it) it.classList.remove('missing');
                    progress();
                });
                form.addEventListener('input', () => { dirty = true; document.getElementById('dirtyNote').textContent = 'Unsaved changes'; });

                // Exactly what is missing, on the page (not a pop-up), with links to each place
                function problems() {
                    const list = [];
                    form.querySelectorAll('.hc-sec[data-sec]').forEach(sec => {
                        const title = sec.querySelector('h6').textContent;
                        const miss = Array.from(sec.querySelectorAll('.hc-item')).filter(it => !it.querySelector('input:checked'));
                        miss.forEach(it => it.classList.add('missing'));
                        if (miss.length) list.push({ el: miss[0], text: title + ': choose a rating for ' + miss.map(it => '"' + it.querySelector('.lbl').textContent + '"').join(', ') });
                    });
                    form.querySelectorAll('textarea[data-required]').forEach(t => {
                        const v = t.value.trim(), msg = form.querySelector('.hc-field-msg[data-for="' + t.id + '"]');
                        let m = '';
                        if (!v) m = 'Not written yet.';
                        else if (v.length < 10) m = 'Too short: write at least one full sentence (10 characters or more; it has ' + v.length + ').';
                        t.classList.toggle('is-missing', !!m);
                        if (msg) msg.textContent = m;
                        if (m) list.push({ el: t, text: t.dataset.label + ': ' + m.charAt(0).toLowerCase() + m.slice(1) });
                    });
                    return list;
                }
                function showProblems(list) {
                    const box = document.getElementById('hcProblems');
                    if (!list.length) { box.classList.add('d-none'); return; }
                    box.innerHTML = '<strong><i class="bi bi-exclamation-triangle"></i> ' + (list.length === 1 ? 'One thing' : list.length + ' things') +
                        ' to fix before this card can be submitted:</strong><ul></ul><div class="small mt-1">Click an item to go to it. You can still use <b>Save draft</b> and finish later.</div>';
                    const ul = box.querySelector('ul');
                    list.forEach(p => {
                        const li = document.createElement('li'), a = document.createElement('a');
                        a.href = '#'; a.textContent = p.text;
                        a.addEventListener('click', ev => { ev.preventDefault(); p.el.scrollIntoView({ behavior: 'smooth', block: 'center' }); if (p.el.focus) setTimeout(() => p.el.focus({ preventScroll: true }), 300); });
                        li.appendChild(a); ul.appendChild(li);
                    });
                    box.classList.remove('d-none');
                    box.scrollIntoView({ behavior: 'smooth', block: 'center' });
                }
                form.querySelectorAll('textarea[data-required]').forEach(t => t.addEventListener('input', () => {
                    if (t.classList.contains('is-missing') && t.value.trim().length >= 10) {
                        t.classList.remove('is-missing');
                        const msg = form.querySelector('.hc-field-msg[data-for="' + t.id + '"]'); if (msg) msg.textContent = '';
                    }
                }));

                form.addEventListener('submit', e => {
                    const btn = e.submitter;
                    if (btn && btn.value === 'submit') {
                        const list = problems();
                        if (list.length) { e.preventDefault(); showProblems(list); return; }
                        showProblems([]);
                        if (!confirm('Submit this holistic card? After submitting it is locked; an Admin can unlock it if a correction is needed.')) { e.preventDefault(); return; }
                    }
                    sending = true;
                    // the clicked button's value must still be posted
                    if (btn) { const h = document.createElement('input'); h.type = 'hidden'; h.name = 'action'; h.value = btn.value; form.appendChild(h); }
                    form.querySelectorAll('button[type="submit"]').forEach(b => b.disabled = true);
                    if (btn) btn.innerHTML = '<span class="spinner-border spinner-border-sm"></span> Saving...';
                });
                window.addEventListener('beforeunload', e => { if (dirty && !sending) { e.preventDefault(); e.returnValue = ''; } });

                // Character counters on the section notes
                form.querySelectorAll('.hc-note').forEach(t => {
                    const c = t.closest('.hc-sec-note').querySelector('.hc-count');   // the rephrase helper wraps the box, so look up from the section
                    const upd = () => { if (c) c.textContent = t.value.length; };
                    t.addEventListener('input', upd); upd();
                });

                // Suggested lines: from the ratings, from this teacher's earlier cards, and the student's last card
                const S = <?= json_encode($suggest, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?>;
                if (S) {
                    const fill = t => t.replace(/\{name\}/g, S.name);
                    const rated = () => {
                        const r = {};
                        form.querySelectorAll('.hc-item').forEach(it => { const c = it.querySelector('input:checked'); if (c) r[it.dataset.item] = parseInt(c.value, 10); });
                        return r;
                    };
                    function lines(note) {
                        const r = rated(), out = [];
                        const add = (text, src, cls) => { if (text && !out.some(o => o.text === text)) out.push({ text, src, cls }); };
                        if (S.last && S.last[note]) add(S.last[note], 'Last card · ' + S.last.label, 'last');
                        const keys = Object.keys(r);
                        const avg = keys.length ? keys.reduce((a, k) => a + r[k], 0) / keys.length : 0;
                        if (note === 'overall_remarks') {
                            const band = avg >= 3.3 ? 'high' : (avg >= 2.3 ? 'mid' : (avg > 0 ? 'low' : null));
                            if (band) S.overall[band].forEach(t => add(fill(t), 'From ratings'));
                            S.overall.any.forEach(t => add(fill(t), 'Common'));
                        }
                        if (note === 'strengths') keys.filter(k => r[k] >= 3).sort((a, b) => r[b] - r[a]).slice(0, 6).forEach(k => add(fill(S.phrases[k][0]), 'From ratings'));
                        if (note === 'areas_to_improve') keys.filter(k => r[k] <= 2).sort((a, b) => r[a] - r[b]).slice(0, 6).forEach(k => add(fill(S.phrases[k][1]), 'From ratings'));
                        if (note === 'parent_suggestions') keys.filter(k => r[k] <= 2).sort((a, b) => r[a] - r[b]).slice(0, 5).forEach(k => add(fill(S.phrases[k][2]), 'From ratings'));
                        (S.history[note] || []).forEach(t => add(fill(t), 'You used before'));
                        return out.slice(0, 10);
                    }
                    function render() {
                        form.querySelectorAll('.hc-sugg').forEach(box => {
                            const note = box.dataset.note, ta = document.getElementById(note), wrap = box.querySelector('.hc-chips');
                            const list = lines(note);
                            wrap.innerHTML = '';
                            if (!list.length) {
                                wrap.innerHTML = '<span class="small text-muted">' + (note === 'strengths' || note === 'areas_to_improve' || note === 'parent_suggestions' ? 'Rate the items above to get suggestions here.' : 'No suggestions yet.') + '</span>';
                                return;
                            }
                            list.forEach(o => {
                                const b = document.createElement('button');
                                b.type = 'button'; b.className = 'hc-chip' + (o.cls ? ' ' + o.cls : '') + (ta.value.includes(o.text) ? ' used' : '');
                                b.title = o.text;
                                b.innerHTML = '<span class="src"></span>';
                                b.querySelector('.src').textContent = o.src;
                                b.appendChild(document.createTextNode(o.text.length > 110 ? o.text.slice(0, 107) + '...' : o.text));
                                b.addEventListener('click', () => {
                                    if (ta.value.includes(o.text)) return;
                                    const cur = ta.value.replace(/\s+$/, '');
                                    ta.value = cur ? cur + (/[.!?।]$/.test(cur) ? ' ' : '. ') + o.text : o.text;
                                    ta.dispatchEvent(new Event('input', { bubbles: true }));
                                    b.classList.add('used');
                                    ta.focus();
                                });
                                wrap.appendChild(b);
                            });
                        });
                    }
                    form.addEventListener('change', e => { if (e.target.matches('.hc-item input')) render(); });
                    form.querySelectorAll('.hc-sugg').forEach(box => document.getElementById(box.dataset.note).addEventListener('input', () => {
                        const ta = document.getElementById(box.dataset.note);
                        box.querySelectorAll('.hc-chip').forEach(c => c.classList.toggle('used', ta.value.includes(c.title)));
                    }));
                    render();
                }
                document.querySelectorAll('.hc-go').forEach(a => a.addEventListener('click', e => {
                    if (dirty && !confirm('You have unsaved changes on this card. Leave without saving?')) e.preventDefault();
                    else dirty = false;
                }));
            })();
        </script>
    <?php endif; ?>
</body>

</html>
