<?php
require_once __DIR__ . "/../../bootstrap.php";

include("../../util/login_util.php");
include("../../util/email.php");
include("../../util/drive.php");

if (!isLoggedIn("aid")) {
    $_SESSION["login_redirect"] = $_SERVER["PHP_SELF"];
    $_SESSION["login_redirect_params"] = $_GET;
    header("Location: index.php");
    exit;
}

validation();

/* =========================================================================
   SETTINGS
   ========================================================================= */
$GS_ROLES = ['Teacher', 'Faculty', 'Intern', 'Centre In-Charge', 'Centre Coordinator', 'Member', 'HR', 'Counselor', 'Support Staff', 'Other'];
$GS_TYPES = ['Annual', 'Quarterly', 'Project End'];
// appraisee_response has 20 slots: 1-10 are shown as "Goals", 11-20 as "Attributes" on every goal sheet page
const GS_MAX_GOALS      = 10;
const GS_MAX_ATTRIBUTES = 10;

$isAdmin = ($role === 'Admin');
$h = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$selfUrl = strtok($_SERVER['REQUEST_URI'], '?');

/* =========================================================================
   HELPERS
   ========================================================================= */
function gs_flash($type, $msg)
{
    $_SESSION['gs_flash'][] = ['type' => $type, 'msg' => $msg];
}

function gs_redirect($params = [])
{
    $url = strtok($_SERVER['REQUEST_URI'], '?');
    header('Location: ' . $url . ($params ? '?' . http_build_query($params) : ''));
    exit;
}

/** Postgres text[] literal from a PHP array */
function gs_pg_array(array $values)
{
    return '{' . implode(',', array_map(fn($v) => '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $v) . '"', $values)) . '}';
}

/** Member row or null */
function gs_member($con, $id)
{
    if ($id === null || $id === '') return null;
    $r = pg_query_params($con, "SELECT associatenumber, fullname, email FROM rssimyaccount_members WHERE associatenumber = $1", [$id]);
    return $r ? (pg_fetch_assoc($r) ?: null) : null;
}

function gs_valid_date($d)
{
    $dt = DateTime::createFromFormat('Y-m-d', (string)$d);
    return $dt && $dt->format('Y-m-d') === $d;
}

$errors = [];
$old = [];      // re-fill the create form after a validation error

/* =========================================================================
   POST: CREATE GOAL SHEET
   ========================================================================= */
$formType = $_POST['form-type'] ?? '';

/* Active library items as JSON (Create tab > Sync), so new items show up without reloading the form */
if (($_GET['action'] ?? '') === 'library_json' && ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'fetch') {
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    $items = [];
    $lr = pg_query($con, "SELECT id, parameter, expectation, item_type, COALESCE(category, '') AS category,
                                 array_to_json(applicable_roles) AS roles, max_rating, sort_order
                          FROM goal_library WHERE is_active
                          ORDER BY item_type DESC, category NULLS LAST, sort_order, id");
    if ($lr) while ($r = pg_fetch_assoc($lr)) {
        $items[] = [
            'id' => (int)$r['id'],
            'parameter' => html_entity_decode($r['parameter'], ENT_QUOTES, 'UTF-8'),
            'expectation' => html_entity_decode($r['expectation'], ENT_QUOTES, 'UTF-8'),
            'type' => $r['item_type'], 'category' => $r['category'],
            'roles' => json_decode($r['roles'], true) ?: [], 'max_rating' => (int)$r['max_rating'],
            'sort_order' => (int)$r['sort_order'], 'active' => true,
        ];
    }
    echo json_encode(['success' => (bool)$lr, 'items' => $items]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $formType === 'create_goalsheet') {
    $old = $_POST;
    $appraisee  = trim($_POST['appraisee_associate_number'] ?? '');
    $manager1   = trim($_POST['manager1_associatenumber'] ?? '');
    $manager    = trim($_POST['manager_associate_number'] ?? '');
    $reviewer   = trim($_POST['reviewer_associate_number'] ?? '');
    $gsRole     = $_POST['role'] ?? '';
    $atype      = $_POST['appraisal_type'] ?? '';
    $ayear      = $_POST['appraisal_year'] ?? '';
    $startDate  = $_POST['effective_start_date'] ?? '';
    $endDate    = $_POST['effective_end_date'] ?? '';

    // --- people ---
    if ($appraisee === '') $errors[] = 'Select the appraisee.';
    if ($manager === '')   $errors[] = 'Select the manager.';
    if ($reviewer === '')  $errors[] = 'Select the reviewer.';
    $people = ['Appraisee' => $appraisee, 'Immediate manager' => $manager1, 'Manager' => $manager, 'Reviewer' => $reviewer];
    $members = [];
    foreach ($people as $label => $id) {
        if ($id === '') continue;
        $members[$label] = gs_member($con, $id);
        if (!$members[$label]) $errors[] = "$label ($id) was not found.";
    }
    if ($appraisee !== '' && in_array($appraisee, array_filter([$manager1, $manager, $reviewer]), true)) {
        $errors[] = 'The appraisee cannot also be the immediate manager, manager or reviewer of the same goal sheet.';
    }

    // --- details ---
    if (!in_array($gsRole, $GS_ROLES, true)) $errors[] = 'Select a role.';
    if (!in_array($atype, $GS_TYPES, true))  $errors[] = 'Select an appraisal type.';
    if (!preg_match('/^(\d{4})-(\d{4})$/', $ayear, $ym) || (int)$ym[2] !== (int)$ym[1] + 1) $errors[] = 'Select an appraisal year.';
    if (!gs_valid_date($startDate) || !gs_valid_date($endDate)) $errors[] = 'Enter valid effective start and end dates.';
    elseif ($endDate < $startDate) $errors[] = 'Effective end date cannot be before the start date.';

    // --- goals & attributes (texts always re-read from the library, never trusted from the browser) ---
    $ids = array_values(array_unique(array_filter(array_map('intval', (array)($_POST['items'] ?? [])))));
    $ratings = (array)($_POST['max_rating'] ?? []);
    $goals = $attributes = [];
    if (!$ids) {
        $errors[] = 'Select at least one goal or attribute.';
    } else {
        $lr = pg_query_params($con, "SELECT id, parameter, expectation, item_type FROM goal_library WHERE is_active AND id = ANY($1::int[])", ['{' . implode(',', $ids) . '}']);
        $lib = [];
        if ($lr) while ($row = pg_fetch_assoc($lr)) $lib[(int)$row['id']] = $row;
        foreach ($ids as $id) {
            if (!isset($lib[$id])) {
                $errors[] = 'One of the selected items is no longer available in the library. Please review the selection.';
                break;
            }
            $rating = filter_var($ratings[$id] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 5]]);
            if ($rating === false) {
                $errors[] = 'Max rating must be a whole number from 1 to 5 ("' . $lib[$id]['parameter'] . '").';
                continue;
            }
            $item = $lib[$id] + ['max_rating' => $rating];
            if ($item['item_type'] === 'Goal') $goals[] = $item;
            else $attributes[] = $item;
        }
        if (count($goals) > GS_MAX_GOALS)           $errors[] = 'A goal sheet can have at most ' . GS_MAX_GOALS . ' goals (selected: ' . count($goals) . ').';
        if (count($attributes) > GS_MAX_ATTRIBUTES) $errors[] = 'A goal sheet can have at most ' . GS_MAX_ATTRIBUTES . ' attributes (selected: ' . count($attributes) . ').';
    }

    if (!$errors) {
        $goalsheetid = uniqid();
        $columns = [
            'goalsheetid',
            'appraisee_associatenumber',
            'manager1_associatenumber',
            'manager_associatenumber',
            'reviewer_associatenumber',
            'effective_start_date',
            'effective_end_date',
            'role',
            'appraisaltype',
            'appraisalyear',
            'goalsheet_created_by',
            'goalsheet_created_on'
        ];
        $values  = [
            $goalsheetid,
            $appraisee,
            $manager1 !== '' ? $manager1 : null,
            $manager,
            $reviewer,
            $startDate,
            $endDate,
            $gsRole,
            $atype,
            $ayear,
            $associatenumber,
            date('Y-m-d H:i:s')
        ];

        // Goals -> slots 1..10, Attributes -> slots 11..20 (same layout every goal sheet page expects)
        $slots = [];
        foreach ($goals as $i => $g)      $slots[1 + $i]  = $g;
        foreach ($attributes as $i => $a) $slots[11 + $i] = $a;
        foreach ($slots as $n => $item) {
            // stored HTML-escaped, exactly like before (the goal sheet pages print these values as-is)
            // (decode first so text imported from the old table, which may already be escaped, is not escaped twice)
            $columns[] = "parameter_$n";
            $values[] = htmlspecialchars(html_entity_decode($item['parameter'], ENT_QUOTES, 'UTF-8'), ENT_QUOTES, 'UTF-8');
            $columns[] = "expectation_$n";
            $values[] = htmlspecialchars(html_entity_decode($item['expectation'], ENT_QUOTES, 'UTF-8'), ENT_QUOTES, 'UTF-8');
            $columns[] = "max_rating_$n";
            $values[] = $item['max_rating'];
        }

        $ph = implode(', ', array_map(fn($i) => '$' . ($i + 1), array_keys($values)));
        $ins = pg_query_params($con, 'INSERT INTO appraisee_response (' . implode(', ', $columns) . ") VALUES ($ph)", $values);

        if ($ins && pg_affected_rows($ins) === 1) {
            $ap = $members['Appraisee'];
            if (!empty($ap['email'])) {
                sendEmail("goal_sheet_creation_appraisee", [
                    "goalsheetid"    => $goalsheetid,
                    "appraisaltype"  => $atype,
                    "appraisalyear"  => $ayear,
                    "appraisee_name" => $ap['fullname'],
                    "link"           => "https://login.rssi.in/rssi-member/my_appraisal.php?form-type=appraisee&get_id=" . urlencode($atype) . "&get_year=" . urlencode($ayear),
                ], $ap['email'], false);
            }
            gs_flash('success', "The goal sheet for {$ap['fullname']} ($appraisee) has been created with " . count($goals) . " goal(s) and " . count($attributes) . " attribute(s). Goal sheet ID: $goalsheetid");
            gs_redirect(['tab' => 'create']);
        }
        $errors[] = "We were unable to create the goal sheet for associate number $appraisee. Please try again later or contact support.";
    }
}

/* =========================================================================
   POST: GOAL LIBRARY (Admin)
   ========================================================================= */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array($formType, ['library_save', 'library_toggle'], true)) {
    if (!$isAdmin) {
        gs_flash('danger', 'Only Admin can modify the goal library.');
        gs_redirect(['tab' => 'library']);
    }

    if ($formType === 'library_toggle') {
        $id = (int)($_POST['id'] ?? 0);
        $active = ($_POST['active'] ?? '') === '1';
        pg_query_params($con, "UPDATE goal_library SET is_active = $1, updated_by = $2, updated_on = NOW() WHERE id = $3", [$active ? 't' : 'f', $associatenumber, $id]);
        gs_flash('success', $active ? 'Item activated.' : 'Item deactivated. It will no longer be offered for new goal sheets (existing goal sheets are not affected).');
        gs_redirect(['tab' => 'library']);
    }

    $id          = (int)($_POST['id'] ?? 0);
    $parameter   = trim($_POST['parameter'] ?? '');
    $expectation = trim($_POST['expectation'] ?? '');
    $itemType    = $_POST['item_type'] ?? '';
    $category    = trim($_POST['category'] ?? '');
    $roles       = array_values(array_intersect((array)($_POST['roles'] ?? []), $GS_ROLES));
    $maxRating   = filter_var($_POST['max_rating'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 5]]);
    $sortOrder   = (int)($_POST['sort_order'] ?? 0);
    $isActive    = isset($_POST['is_active']) ? 't' : 'f';

    $libErrors = [];
    if ($parameter === '')   $libErrors[] = 'Parameter is required.';
    if ($expectation === '') $libErrors[] = 'Expectation is required.';
    if (!in_array($itemType, ['Goal', 'Attribute'], true)) $libErrors[] = 'Select Goal or Attribute.';
    if (!$roles)             $libErrors[] = 'Select at least one role.';
    if ($maxRating === false) $libErrors[] = 'Max rating must be a whole number from 1 to 5.';

    if ($libErrors) {
        foreach ($libErrors as $e) gs_flash('danger', $e);
    } elseif ($id > 0) {
        pg_query_params(
            $con,
            "UPDATE goal_library SET parameter=$1, expectation=$2, item_type=$3, category=$4, applicable_roles=$5,
                               max_rating=$6, sort_order=$7, is_active=$8, updated_by=$9, updated_on=NOW() WHERE id=$10",
            [$parameter, $expectation, $itemType, $category !== '' ? $category : null, gs_pg_array($roles), $maxRating, $sortOrder, $isActive, $associatenumber, $id]
        );
        gs_flash('success', 'Library item updated. Existing goal sheets keep the text they were created with.');
    } else {
        pg_query_params(
            $con,
            "INSERT INTO goal_library (parameter, expectation, item_type, category, applicable_roles, max_rating, sort_order, is_active, created_by)
                               VALUES ($1,$2,$3,$4,$5,$6,$7,$8,$9)",
            [$parameter, $expectation, $itemType, $category !== '' ? $category : null, gs_pg_array($roles), $maxRating, $sortOrder, $isActive, $associatenumber]
        );
        gs_flash('success', 'Library item added.');
    }
    gs_redirect(['tab' => 'library']);
}

/* =========================================================================
   POST: CHANGE APPROVERS (Admin, only while the process is not closed)
   ========================================================================= */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $formType === 'approvers_save') {
    $gsid = trim($_POST['goalsheetid'] ?? '');
    if (!$isAdmin) {
        gs_flash('danger', 'Only Admin can change approvers.');
        gs_redirect(['tab' => 'approvers', 'goalsheetid' => $gsid]);
    }
    $cur = pg_query_params($con, "SELECT goalsheetid, appraisee_associatenumber, manager1_associatenumber, manager_associatenumber,
                                         reviewer_associatenumber, ipf_process_closed_on
                                  FROM appraisee_response WHERE goalsheetid = $1", [$gsid]);
    $gs = $cur ? pg_fetch_assoc($cur) : null;

    $new = [
        'manager1_associatenumber' => trim($_POST['manager1_associatenumber'] ?? ''),
        'manager_associatenumber'  => trim($_POST['manager_associate_number'] ?? ''),
        'reviewer_associatenumber' => trim($_POST['reviewer_associate_number'] ?? ''),
    ];
    $apErrors = [];
    if (!$gs) $apErrors[] = 'Goal sheet not found.';
    elseif ($gs['ipf_process_closed_on'] !== null) $apErrors[] = 'This goal sheet process is already closed. Approvers can no longer be changed.';
    else {
        if ($new['manager_associatenumber'] === '')  $apErrors[] = 'Manager is required.';
        if ($new['reviewer_associatenumber'] === '') $apErrors[] = 'Reviewer is required.';
        foreach ($new as $field => $val) {
            if ($val !== '' && !gs_member($con, $val)) $apErrors[] = "Associate $val was not found.";
            if ($val !== '' && $val === $gs['appraisee_associatenumber']) $apErrors[] = 'The appraisee cannot be their own immediate manager, manager or reviewer.';
        }
    }

    if ($apErrors) {
        foreach (array_unique($apErrors) as $e) gs_flash('danger', $e);
    } else {
        $changes = [];
        foreach ($new as $field => $val) {
            $oldVal = $gs[$field] ?? null;
            $newVal = $val !== '' ? $val : null;
            if ((string)$oldVal !== (string)$newVal) $changes[$field] = [$oldVal, $newVal];
        }
        if (!$changes) {
            gs_flash('info', 'No changes to save.');
        } else {
            pg_query($con, 'BEGIN');
            $upd = pg_query_params(
                $con,
                "UPDATE appraisee_response
                                          SET manager1_associatenumber = $1, manager_associatenumber = $2, reviewer_associatenumber = $3
                                          WHERE goalsheetid = $4 AND ipf_process_closed_on IS NULL",
                [$new['manager1_associatenumber'] ?: null, $new['manager_associatenumber'], $new['reviewer_associatenumber'], $gsid]
            );
            $ok = $upd && pg_affected_rows($upd) === 1;
            foreach ($changes as $field => [$o, $n]) {
                if (!$ok) break;
                $ok = (bool)pg_query_params(
                    $con,
                    "INSERT INTO goalsheet_approver_log (goalsheetid, field, old_value, new_value, changed_by) VALUES ($1,$2,$3,$4,$5)",
                    [$gsid, $field, $o, $n, $associatenumber]
                );
            }
            pg_query($con, $ok ? 'COMMIT' : 'ROLLBACK');
            gs_flash($ok ? 'success' : 'danger', $ok ? 'Approvers updated (' . count($changes) . ' change(s)).' : 'Could not update approvers. The process may have just been closed. Please reload and try again.');
        }
    }
    gs_redirect(['tab' => 'approvers', 'goalsheetid' => $gsid]);
}

/* =========================================================================
   PAGE DATA
   ========================================================================= */
$tab = $_GET['tab'] ?? 'create';
if (!in_array($tab, ['create', 'library', 'approvers'], true) || ($tab !== 'create' && !$isAdmin)) $tab = 'create';
if ($errors) $tab = 'create';

$flash = $_SESSION['gs_flash'] ?? [];
unset($_SESSION['gs_flash']);

// Library (active items for the builder, all items for the library tab)
$library = [];
$lr = pg_query($con, "SELECT id, parameter, expectation, item_type, COALESCE(category, '') AS category,
                             array_to_json(applicable_roles) AS roles, max_rating, sort_order, is_active
                      FROM goal_library
                      ORDER BY item_type DESC, category NULLS LAST, sort_order, id");
if ($lr) {
    while ($r = pg_fetch_assoc($lr)) {
        $library[] = [
            'id'          => (int)$r['id'],
            // old imported texts may be stored HTML-escaped: show them as plain text
            'parameter'   => html_entity_decode($r['parameter'], ENT_QUOTES, 'UTF-8'),
            'expectation' => html_entity_decode($r['expectation'], ENT_QUOTES, 'UTF-8'),
            'type'        => $r['item_type'],
            'category'    => $r['category'],
            'roles'       => json_decode($r['roles'], true) ?: [],
            'max_rating'  => (int)$r['max_rating'],
            'sort_order'  => (int)$r['sort_order'],
            'active'      => $r['is_active'] === 't',
        ];
    }
}
$activeLibrary = array_values(array_filter($library, fn($i) => $i['active']));
$categories = array_values(array_unique(array_filter(array_column($library, 'category'))));
sort($categories);

// Appraisal year options: current FY first + 4 previous
$fyStart = (int)date('n') <= 3 ? (int)date('Y') - 1 : (int)date('Y');
$yearOptions = [];
for ($i = -1; $i < 4; $i++) $yearOptions[] = ($fyStart - $i) . '-' . ($fyStart - $i + 1);

// Names for associates already chosen (re-fill Select2 after an error)
$prefill = [];
foreach (['appraisee_associate_number', 'manager1_associatenumber', 'manager_associate_number', 'reviewer_associate_number'] as $f) {
    $m = gs_member($con, trim($old[$f] ?? ''));
    if ($m) $prefill[$f] = ['id' => $m['associatenumber'], 'text' => $m['fullname'] . ' - ' . $m['associatenumber']];
}
$oldSelected = [];
foreach ((array)($old['items'] ?? []) as $id) {
    $oldSelected[] = ['id' => (int)$id, 'rating' => (int)($old['max_rating'][$id] ?? 0)];
}

// Approvers tab
$apGs = null;
$apLog = [];
$apSearch = trim($_GET['goalsheetid'] ?? '');
if ($tab === 'approvers' && $apSearch !== '') {
    $r = pg_query_params($con, "SELECT ar.goalsheetid, ar.appraisaltype, ar.appraisalyear, ar.role, ar.effective_start_date, ar.effective_end_date,
                                       ar.ipf_process_closed_on, ar.appraisee_response_complete, ar.manager1_evaluation_complete,
                                       ar.manager_evaluation_complete, ar.reviewer_response_complete,
                                       ar.appraisee_associatenumber, a.fullname AS aname,
                                       ar.manager1_associatenumber, m1.fullname AS m1name,
                                       ar.manager_associatenumber,  m.fullname  AS mname,
                                       ar.reviewer_associatenumber, rv.fullname AS rname
                                FROM appraisee_response ar
                                LEFT JOIN rssimyaccount_members a  ON a.associatenumber  = ar.appraisee_associatenumber
                                LEFT JOIN rssimyaccount_members m1 ON m1.associatenumber = ar.manager1_associatenumber
                                LEFT JOIN rssimyaccount_members m  ON m.associatenumber  = ar.manager_associatenumber
                                LEFT JOIN rssimyaccount_members rv ON rv.associatenumber = ar.reviewer_associatenumber
                                WHERE ar.goalsheetid = $1", [$apSearch]);
    $apGs = $r ? (pg_fetch_assoc($r) ?: null) : null;
    if ($apGs) {
        $lg = pg_query_params($con, "SELECT l.*, c.fullname AS changed_by_name FROM goalsheet_approver_log l
                                     LEFT JOIN rssimyaccount_members c ON c.associatenumber = l.changed_by
                                     WHERE l.goalsheetid = $1 ORDER BY l.changed_on DESC", [$apSearch]);
        if ($lg) $apLog = pg_fetch_all($lg) ?: [];
    }
}
$fieldLabels = ['manager1_associatenumber' => 'Immediate Manager', 'manager_associatenumber' => 'Manager', 'reviewer_associatenumber' => 'Reviewer'];
?>
<!DOCTYPE html>
<html>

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
    <meta name="description" content="">
    <meta name="author" content="">
    <meta charset="UTF-8">
    <meta http-equiv="X-UA-Compatible" content="IE=Edge">
    <meta name="viewport" content="width=device-width, initial-scale=1, maximum-scale=1">
    <?php include 'includes/meta.php' ?>

    <link rel="shortcut icon" href="../img/favicon.ico" type="image/x-icon" />
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-rbsA2VBKQhggwzxH7pPCaAqO46MgnOM80zW1RWuH61DGLwZJEdK2Kadq2F9CUG65" crossorigin="anonymous">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <link href="../assets_new/css/style.css?v=1.1.0" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/select2@4.0.13/dist/css/select2.min.css" rel="stylesheet" />
    <script src="https://code.jquery.com/jquery-3.7.1.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/select2@4.0.13/dist/js/select2.min.js"></script>

    <style>
        .select2-container .select2-selection--single {
            height: 38px;
            border: 1px solid #ced4da;
            border-radius: .375rem;
        }

        .select2-container--default .select2-selection--single .select2-selection__rendered {
            line-height: 36px;
        }

        .select2-container--default .select2-selection--single .select2-selection__arrow {
            height: 36px;
        }

        .gs-step {
            font-size: 1.05rem;
            font-weight: 600;
            margin-bottom: .75rem;
        }

        .gs-step .num {
            display: inline-flex;
            width: 26px;
            height: 26px;
            border-radius: 50%;
            background: #CE1212;
            color: #fff;
            align-items: center;
            justify-content: center;
            font-size: .85rem;
            margin-right: .4rem;
        }

        .gs-box {
            border: 1px solid #dee2e6;
            border-radius: .5rem;
            background: #fff;
            display: flex;
            flex-direction: column;
            height: 100%;
        }

        .gs-box-head {
            padding: .75rem;
            border-bottom: 1px solid #dee2e6;
            background: #f8f9fa;
            border-radius: .5rem .5rem 0 0;
        }

        .gs-list {
            overflow-y: auto;
            height: 460px;
            padding: .5rem;
        }

        .gs-item {
            border: 1px solid #e9ecef;
            border-radius: .4rem;
            padding: .5rem .6rem;
            margin-bottom: .4rem;
            display: flex;
            gap: .5rem;
            align-items: flex-start;
            background: #fff;
        }

        .gs-item:hover {
            border-color: #b6d4fe;
        }

        .gs-item .txt {
            flex: 1;
            min-width: 0;
        }

        .gs-item .p {
            font-weight: 600;
            font-size: .9rem;
        }

        .gs-item .e {
            font-size: .8rem;
            color: #6c757d;
            white-space: pre-line;
        }

        .gs-item .meta {
            font-size: .72rem;
            margin-top: .2rem;
        }

        .gs-sec-title {
            font-size: .8rem;
            font-weight: 700;
            text-transform: uppercase;
            color: #495057;
            margin: .4rem 0;
            display: flex;
            justify-content: space-between;
        }

        .gs-count.full {
            color: #CE1212;
        }

        .gs-empty {
            color: #adb5bd;
            font-size: .85rem;
            text-align: center;
            padding: 1rem;
            border: 1px dashed #dee2e6;
            border-radius: .4rem;
        }

        .gs-actions .btn {
            padding: .1rem .35rem;
        }

        .gs-rating {
            width: 70px;
        }

        .badge-goal {
            background: #0d6efd;
        }

        .badge-attr {
            background: #6f42c1;
        }

        .lib-roles .badge {
            font-weight: 500;
        }

        tr.inactive td {
            opacity: .5;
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

        <section class="section dashboard">
            <div class="row">
                <div class="col-12">
                    <div class="card">
                        <div class="card-body pt-4">

                            <?php foreach ($flash as $f): ?>
                                <div class="alert alert-<?= $h($f['type']) ?> alert-dismissible fade show" role="alert">
                                    <?= $h($f['msg']) ?>
                                    <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
                                </div>
                            <?php endforeach; ?>
                            <?php if ($errors): ?>
                                <div class="alert alert-danger">
                                    <strong>Please fix the following:</strong>
                                    <ul class="mb-0"><?php foreach (array_unique($errors) as $e): ?><li><?= $h($e) ?></li><?php endforeach; ?></ul>
                                </div>
                            <?php endif; ?>

                            <ul class="nav nav-tabs mb-4">
                                <li class="nav-item"><a class="nav-link <?= $tab === 'create' ? 'active' : '' ?>" href="?tab=create"><i class="bi bi-file-earmark-plus"></i> Create Goal Sheet</a></li>
                                <?php if ($isAdmin): ?>
                                    <li class="nav-item"><a class="nav-link <?= $tab === 'library' ? 'active' : '' ?>" href="?tab=library"><i class="bi bi-collection"></i> Goal Library</a></li>
                                    <li class="nav-item"><a class="nav-link <?= $tab === 'approvers' ? 'active' : '' ?>" href="?tab=approvers"><i class="bi bi-people"></i> Change Approvers</a></li>
                                <?php endif; ?>
                            </ul>

                            <?php if ($tab === 'create'): ?>
                                <!-- ================================================================ -->
                                <!-- CREATE GOAL SHEET                                                 -->
                                <!-- ================================================================ -->
                                <form method="post" id="createForm" autocomplete="off">
                                    <input type="hidden" name="form-type" value="create_goalsheet">

                                    <div class="gs-step"><span class="num">1</span>Goal sheet details</div>
                                    <div class="row g-3 mb-4">
                                        <?php
                                        $assocFields = [
                                            ['appraisee_associate_number', 'Appraisee', true],
                                            ['manager1_associatenumber', 'Immediate Manager', false],
                                            ['manager_associate_number', 'Manager', true],
                                            ['reviewer_associate_number', 'Reviewer', true],
                                        ];
                                        foreach ($assocFields as [$name, $label, $req]): ?>
                                            <div class="col-md-6 col-xl-3">
                                                <label class="form-label" for="<?= $name ?>"><?= $label ?><?= $req ? ' <span class="text-danger">*</span>' : '' ?></label>
                                                <select class="form-select associate-select" id="<?= $name ?>" name="<?= $name ?>" <?= $req ? 'required' : '' ?>>
                                                    <?php if (isset($prefill[$name])): ?>
                                                        <option value="<?= $h($prefill[$name]['id']) ?>" selected><?= $h($prefill[$name]['text']) ?></option>
                                                    <?php endif; ?>
                                                </select>
                                            </div>
                                        <?php endforeach; ?>

                                        <div class="col-md-6 col-xl-2">
                                            <label class="form-label" for="gs_role">Role <span class="text-danger">*</span></label>
                                            <select class="form-select" name="role" id="gs_role" required>
                                                <option value="">--Select Role--</option>
                                                <?php foreach ($GS_ROLES as $r): ?>
                                                    <option <?= ($old['role'] ?? '') === $r ? 'selected' : '' ?>><?= $h($r) ?></option>
                                                <?php endforeach; ?>
                                            </select>
                                            <div class="form-text">Filters the library on the left.</div>
                                        </div>
                                        <div class="col-md-6 col-xl-2">
                                            <label class="form-label">Appraisal Type <span class="text-danger">*</span></label>
                                            <select class="form-select" name="appraisal_type" required>
                                                <option value="">--Select--</option>
                                                <?php foreach ($GS_TYPES as $t): ?>
                                                    <option <?= ($old['appraisal_type'] ?? '') === $t ? 'selected' : '' ?>><?= $h($t) ?></option>
                                                <?php endforeach; ?>
                                            </select>
                                        </div>
                                        <div class="col-md-4 col-xl-2">
                                            <label class="form-label" for="sd">Effective Start Date <span class="text-danger">*</span></label>
                                            <input type="date" class="form-control" name="effective_start_date" id="sd" value="<?= $h($old['effective_start_date'] ?? '') ?>" required>
                                        </div>
                                        <div class="col-md-4 col-xl-2">
                                            <label class="form-label" for="gs_duration">Duration</label>
                                            <select class="form-select" id="gs_duration" aria-describedby="durHelp">
                                                <option value="">Custom (pick end date)</option>
                                                <option value="1">1 month</option>
                                                <option value="3">3 months</option>
                                                <option value="6">6 months</option>
                                                <option value="9">9 months</option>
                                                <option value="12">12 months</option>
                                                <option value="fy">Till 31 March (end of year)</option>
                                            </select>
                                            <div class="form-text" id="durHelp">Fills the end date from the start date.</div>
                                        </div>
                                        <div class="col-md-4 col-xl-2">
                                            <label class="form-label" for="ed">Effective End Date <span class="text-danger">*</span></label>
                                            <input type="date" class="form-control" name="effective_end_date" id="ed" value="<?= $h($old['effective_end_date'] ?? '') ?>" required>
                                        </div>
                                        <div class="col-md-4 col-xl-2">
                                            <label class="form-label">Appraisal Year <span class="text-danger">*</span></label>
                                            <select class="form-select" name="appraisal_year" required>
                                                <option value="">--Select--</option>
                                                <?php foreach ($yearOptions as $y): ?>
                                                    <option <?= ($old['appraisal_year'] ?? '') === $y ? 'selected' : '' ?>><?= $h($y) ?></option>
                                                <?php endforeach; ?>
                                            </select>
                                        </div>
                                    </div>

                                    <div class="gs-step"><span class="num">2</span>Goals &amp; attributes
                                        <span class="text-muted fw-normal small ms-2">Up to <?= GS_MAX_GOALS ?> goals and <?= GS_MAX_ATTRIBUTES ?> attributes (20 in total)</span>
                                    </div>

                                    <?php if (!$activeLibrary): ?>
                                        <div class="alert alert-warning">The goal library is empty. <?= $isAdmin ? 'Add items in the <a href="?tab=library">Goal Library</a> tab first.' : 'Please ask an Admin to add goals and attributes to the library.' ?></div>
                                    <?php endif; ?>

                                    <div class="row g-3 mb-3">
                                        <!-- LEFT: available -->
                                        <div class="col-lg-6">
                                            <div class="gs-box">
                                                <div class="gs-box-head">
                                                    <div class="d-flex justify-content-between align-items-center mb-2">
                                                        <div class="d-flex align-items-center gap-2">
                                                            <strong>Available</strong>
                                                            <a href="#" role="button" class="btn btn-sm btn-outline-secondary py-0 px-2" id="syncLib" title="Load goals and attributes added to the library since this page was opened (your selection is kept)"><i class="bi bi-arrow-repeat"></i> Sync</a>
                                                            <span class="small text-muted" id="syncInfo"></span>
                                                        </div>
                                                        <div class="form-check form-switch small mb-0">
                                                            <input class="form-check-input" type="checkbox" id="showAllRoles">
                                                            <label class="form-check-label" for="showAllRoles">Show items for all roles</label>
                                                        </div>
                                                    </div>
                                                    <div class="row g-2">
                                                        <div class="col-7"><input type="search" class="form-control form-control-sm" id="libSearch" placeholder="Search parameter or expectation"></div>
                                                        <div class="col-5">
                                                            <select class="form-select form-select-sm" id="libType">
                                                                <option value="">Goals &amp; attributes</option>
                                                                <option value="Goal">Goals only</option>
                                                                <option value="Attribute">Attributes only</option>
                                                            </select>
                                                        </div>
                                                        <div class="col-8"><select class="form-select form-select-sm" id="groupSelect"></select></div>
                                                        <div class="col-4 d-grid"><a href="#" role="button" class="btn btn-sm btn-outline-primary" id="addGroup"><i class="bi bi-collection"></i> Add group</a></div>
                                                    </div>
                                                </div>
                                                <div class="gs-list" id="availList"></div>
                                                <div class="p-2 border-top d-flex gap-2">
                                                    <a href="#" role="button" class="btn btn-sm btn-primary" id="addChecked">Add selected <i class="bi bi-arrow-right"></i></a>
                                                    <a href="#" role="button" class="btn btn-sm btn-outline-primary" id="addShown">Add all shown <i class="bi bi-chevron-double-right"></i></a>
                                                    <span class="ms-auto small text-muted align-self-center" id="availCount"></span>
                                                </div>
                                            </div>
                                        </div>

                                        <!-- RIGHT: selected -->
                                        <div class="col-lg-6">
                                            <div class="gs-box">
                                                <div class="gs-box-head d-flex justify-content-between align-items-center">
                                                    <strong>Selected for this associate</strong>
                                                    <span class="small"><span id="totalCount">0</span>/20 &nbsp;
                                                        <a href="#" role="button" class="link-danger small" id="clearAll">Clear all</a></span>
                                                </div>
                                                <div class="gs-list" id="selList">
                                                    <div class="gs-sec-title"><span>Goals</span><span class="gs-count" id="goalCount">0/<?= GS_MAX_GOALS ?></span></div>
                                                    <div id="selGoals"></div>
                                                    <div class="gs-sec-title mt-3"><span>Attributes</span><span class="gs-count" id="attrCount">0/<?= GS_MAX_ATTRIBUTES ?></span></div>
                                                    <div id="selAttrs"></div>
                                                </div>
                                                <div class="p-2 border-top small text-muted">
                                                    <i class="bi bi-info-circle"></i> Max rating (1&ndash;5) is the weight of each item. Use <i class="bi bi-arrow-up"></i><i class="bi bi-arrow-down"></i> to change the order shown on the goal sheet.
                                                </div>
                                            </div>
                                        </div>
                                    </div>

                                    <div class="d-flex gap-2">
                                        <button type="submit" class="btn btn-success" id="createBtn"><i class="bi bi-check2-circle"></i> Create goal sheet</button>
                                    </div>
                                </form>

                            <?php elseif ($tab === 'library'): ?>
                                <!-- ================================================================ -->
                                <!-- GOAL LIBRARY (Admin)                                              -->
                                <!-- ================================================================ -->
                                <div class="row g-4">
                                    <div class="col-xl-4">
                                        <div class="gs-box p-3">
                                            <h5 id="libFormTitle">Add library item</h5>
                                            <form method="post" id="libForm">
                                                <input type="hidden" name="form-type" value="library_save">
                                                <input type="hidden" name="id" id="lib_id" value="">
                                                <div class="mb-2">
                                                    <label class="form-label">Type <span class="text-danger">*</span></label>
                                                    <div>
                                                        <div class="form-check form-check-inline"><input class="form-check-input" type="radio" name="item_type" id="t_goal" value="Goal" required checked><label class="form-check-label" for="t_goal">Goal</label></div>
                                                        <div class="form-check form-check-inline"><input class="form-check-input" type="radio" name="item_type" id="t_attr" value="Attribute"><label class="form-check-label" for="t_attr">Attribute</label></div>
                                                    </div>
                                                </div>
                                                <div class="mb-2">
                                                    <label class="form-label" for="lib_parameter">Parameter <span class="text-danger">*</span></label>
                                                    <input type="text" class="form-control" name="parameter" id="lib_parameter" required>
                                                </div>
                                                <div class="mb-2">
                                                    <label class="form-label" for="lib_expectation">Expectation <span class="text-danger">*</span></label>
                                                    <textarea class="form-control" name="expectation" id="lib_expectation" rows="4" required></textarea>
                                                </div>
                                                <div class="mb-2">
                                                    <label class="form-label" for="lib_category">Group</label>
                                                    <input type="text" class="form-control" name="category" id="lib_category" list="categoryList" placeholder="e.g. Teacher - Core goals">
                                                    <datalist id="categoryList"><?php foreach ($categories as $c): ?><option value="<?= $h($c) ?>"><?php endforeach; ?></datalist>
                                                    <div class="form-text">Items in the same group can be added to a goal sheet in one click.</div>
                                                </div>
                                                <div class="mb-2">
                                                    <label class="form-label">Applicable roles <span class="text-danger">*</span></label>
                                                    <div class="form-check"><input class="form-check-input" type="checkbox" id="roleAll"><label class="form-check-label fw-semibold" for="roleAll">All roles</label></div>
                                                    <div class="row">
                                                        <?php foreach ($GS_ROLES as $i => $r): ?>
                                                            <div class="col-6">
                                                                <div class="form-check"><input class="form-check-input role-cb" type="checkbox" name="roles[]" value="<?= $h($r) ?>" id="role_<?= $i ?>"><label class="form-check-label" for="role_<?= $i ?>"><?= $h($r) ?></label></div>
                                                            </div>
                                                        <?php endforeach; ?>
                                                    </div>
                                                </div>
                                                <div class="row g-2 mb-2">
                                                    <div class="col-6">
                                                        <label class="form-label" for="lib_max">Max rating (weight)</label>
                                                        <select class="form-select" name="max_rating" id="lib_max">
                                                            <?php for ($i = 1; $i <= 5; $i++): ?><option value="<?= $i ?>" <?= $i === 5 ? 'selected' : '' ?>><?= $i ?></option><?php endfor; ?>
                                                        </select>
                                                    </div>
                                                    <div class="col-6">
                                                        <label class="form-label" for="lib_sort">Order</label>
                                                        <input type="number" class="form-control" name="sort_order" id="lib_sort" value="0">
                                                    </div>
                                                </div>
                                                <div class="form-check mb-3"><input class="form-check-input" type="checkbox" name="is_active" id="lib_active" checked><label class="form-check-label" for="lib_active">Active (offered for new goal sheets)</label></div>
                                                <button type="submit" class="btn btn-primary" id="libSave">Add item</button>
                                                <a href="#" role="button" class="btn btn-outline-secondary d-none" id="libCancel">Cancel edit</a>
                                            </form>
                                        </div>
                                    </div>

                                    <div class="col-xl-8">
                                        <div class="row g-2 mb-2">
                                            <div class="col-md-4"><input type="search" class="form-control form-control-sm" id="lf_search" placeholder="Search"></div>
                                            <div class="col-md-2">
                                                <select class="form-select form-select-sm" id="lf_type">
                                                    <option value="">All types</option>
                                                    <option>Goal</option>
                                                    <option>Attribute</option>
                                                </select>
                                            </div>
                                            <div class="col-md-3">
                                                <select class="form-select form-select-sm" id="lf_group">
                                                    <option value="">All groups</option>
                                                    <?php foreach ($categories as $c): ?><option><?= $h($c) ?></option><?php endforeach; ?>
                                                </select>
                                            </div>
                                            <div class="col-md-3">
                                                <select class="form-select form-select-sm" id="lf_role">
                                                    <option value="">All roles</option>
                                                    <?php foreach ($GS_ROLES as $r): ?><option><?= $h($r) ?></option><?php endforeach; ?>
                                                </select>
                                            </div>
                                        </div>
                                        <div class="small text-muted mb-2"><span id="lf_count"></span></div>
                                        <div class="table-responsive">
                                            <table class="table table-sm align-middle" id="libTable">
                                                <thead class="table-light">
                                                    <tr>
                                                        <th>Type</th>
                                                        <th>Group</th>
                                                        <th style="min-width:220px">Parameter / Expectation</th>
                                                        <th>Roles</th>
                                                        <th>Max</th>
                                                        <th></th>
                                                    </tr>
                                                </thead>
                                                <tbody>
                                                    <?php foreach ($library as $it): ?>
                                                        <tr class="<?= $it['active'] ? '' : 'inactive' ?>"
                                                            data-type="<?= $h($it['type']) ?>" data-group="<?= $h($it['category']) ?>"
                                                            data-roles="<?= $h(json_encode($it['roles'])) ?>"
                                                            data-text="<?= $h(mb_strtolower($it['parameter'] . ' ' . $it['expectation'])) ?>">
                                                            <td><span class="badge <?= $it['type'] === 'Goal' ? 'badge-goal' : 'badge-attr' ?>"><?= $h($it['type']) ?></span>
                                                                <?php if (!$it['active']): ?><br><span class="badge bg-secondary mt-1">Inactive</span><?php endif; ?></td>
                                                            <td class="small"><?= $h($it['category'] ?: '-') ?></td>
                                                            <td>
                                                                <div class="fw-semibold small"><?= $h($it['parameter']) ?></div>
                                                                <div class="small text-muted" style="white-space:pre-line"><?= $h($it['expectation']) ?></div>
                                                            </td>
                                                            <td class="lib-roles small"><?= count($it['roles']) === count($GS_ROLES) ? '<span class="badge bg-light text-dark border">All roles</span>' : implode(' ', array_map(fn($r) => '<span class="badge bg-light text-dark border">' . $h($r) . '</span>', $it['roles'])) ?></td>
                                                            <td><?= (int)$it['max_rating'] ?></td>
                                                            <td class="text-nowrap">
                                                                <a href="#" role="button" class="btn btn-sm btn-outline-primary lib-edit" title="Edit" data-item="<?= $h(json_encode($it)) ?>"><i class="bi bi-pencil"></i></a>
                                                                <form method="post" class="d-inline">
                                                                    <input type="hidden" name="form-type" value="library_toggle">
                                                                    <input type="hidden" name="id" value="<?= (int)$it['id'] ?>">
                                                                    <input type="hidden" name="active" value="<?= $it['active'] ? '0' : '1' ?>">
                                                                    <button type="submit" class="btn btn-sm <?= $it['active'] ? 'btn-outline-danger' : 'btn-outline-success' ?>" title="<?= $it['active'] ? 'Deactivate' : 'Activate' ?>">
                                                                        <i class="bi <?= $it['active'] ? 'bi-eye-slash' : 'bi-eye' ?>"></i>
                                                                    </button>
                                                                </form>
                                                            </td>
                                                        </tr>
                                                    <?php endforeach; ?>
                                                </tbody>
                                            </table>
                                            <?php if (!$library): ?><div class="text-muted">No items yet. Add the first one using the form.</div><?php endif; ?>
                                        </div>
                                    </div>
                                </div>

                            <?php else: ?>
                                <!-- ================================================================ -->
                                <!-- CHANGE APPROVERS (Admin)                                          -->
                                <!-- ================================================================ -->
                                <form method="get" class="row g-2 mb-4">
                                    <input type="hidden" name="tab" value="approvers">
                                    <div class="col-md-4"><input type="text" class="form-control" name="goalsheetid" value="<?= $h($apSearch) ?>" placeholder="Goal sheet ID" required></div>
                                    <div class="col-auto"><button type="submit" class="btn btn-primary"><i class="bi bi-search"></i> Find</button></div>
                                </form>

                                <?php if ($apSearch !== '' && !$apGs): ?>
                                    <div class="alert alert-warning">No goal sheet found with ID <?= $h($apSearch) ?>.</div>
                                <?php elseif ($apGs): ?>
                                    <?php $closed = $apGs['ipf_process_closed_on'] !== null; ?>
                                    <div class="row g-4">
                                        <div class="col-lg-5">
                                            <table class="table table-sm">
                                                <tr>
                                                    <th style="width:40%">Goal sheet ID</th>
                                                    <td><?= $h($apGs['goalsheetid']) ?></td>
                                                </tr>
                                                <tr>
                                                    <th>Appraisee</th>
                                                    <td><?= $h($apGs['aname'] . ' (' . $apGs['appraisee_associatenumber'] . ')') ?></td>
                                                </tr>
                                                <tr>
                                                    <th>Role</th>
                                                    <td><?= $h($apGs['role']) ?></td>
                                                </tr>
                                                <tr>
                                                    <th>Appraisal</th>
                                                    <td><?= $h($apGs['appraisaltype'] . ' ' . $apGs['appraisalyear']) ?></td>
                                                </tr>
                                                <tr>
                                                    <th>Effective dates</th>
                                                    <td><?= $h(date('d/m/Y', strtotime($apGs['effective_start_date'])) . ' - ' . date('d/m/Y', strtotime($apGs['effective_end_date']))) ?></td>
                                                </tr>
                                                <tr>
                                                    <th>Process closed</th>
                                                    <td><?= $closed ? $h(date('d/m/Y h:i A', strtotime($apGs['ipf_process_closed_on']))) : '<span class="badge bg-success">Open</span>' ?></td>
                                                </tr>
                                            </table>
                                        </div>
                                        <div class="col-lg-7">
                                            <?php if ($closed): ?>
                                                <div class="alert alert-secondary"><i class="bi bi-lock"></i> This goal sheet process is closed, so the approvers can no longer be changed.</div>
                                                <table class="table table-sm">
                                                    <tr>
                                                        <th>Immediate Manager</th>
                                                        <td><?= $h($apGs['manager1_associatenumber'] ? $apGs['m1name'] . ' (' . $apGs['manager1_associatenumber'] . ')' : '-') ?></td>
                                                    </tr>
                                                    <tr>
                                                        <th>Manager</th>
                                                        <td><?= $h($apGs['mname'] . ' (' . $apGs['manager_associatenumber'] . ')') ?></td>
                                                    </tr>
                                                    <tr>
                                                        <th>Reviewer</th>
                                                        <td><?= $h($apGs['rname'] . ' (' . $apGs['reviewer_associatenumber'] . ')') ?></td>
                                                    </tr>
                                                </table>
                                            <?php else: ?>
                                                <?php
                                                $stageNotes = [];
                                                if ($apGs['manager1_evaluation_complete'] === 'yes') $stageNotes[] = 'the immediate manager has already submitted';
                                                if ($apGs['manager_evaluation_complete'] === 'yes')  $stageNotes[] = 'the manager has already submitted';
                                                if ($apGs['reviewer_response_complete'] === 'yes')   $stageNotes[] = 'the reviewer has already submitted';
                                                ?>
                                                <?php if ($stageNotes): ?>
                                                    <div class="alert alert-warning small"><i class="bi bi-exclamation-triangle"></i> Note: <?= $h(implode(', ', $stageNotes)) ?>. A new person will not re-do a stage that is already complete.</div>
                                                <?php endif; ?>
                                                <form method="post" id="approverForm">
                                                    <input type="hidden" name="form-type" value="approvers_save">
                                                    <input type="hidden" name="goalsheetid" value="<?= $h($apGs['goalsheetid']) ?>">
                                                    <input type="hidden" id="ap_appraisee" value="<?= $h($apGs['appraisee_associatenumber']) ?>">
                                                    <?php foreach (
                                                        [
                                                            ['manager1_associatenumber', 'Immediate Manager', 'manager1_associatenumber', 'm1name', false],
                                                            ['manager_associate_number', 'Manager', 'manager_associatenumber', 'mname', true],
                                                            ['reviewer_associate_number', 'Reviewer', 'reviewer_associatenumber', 'rname', true],
                                                        ] as [$name, $label, $col, $nameCol, $req]
                                                    ): ?>
                                                        <div class="mb-3">
                                                            <label class="form-label" for="ap_<?= $name ?>"><?= $label ?><?= $req ? ' <span class="text-danger">*</span>' : '' ?></label>
                                                            <select class="form-select associate-select" id="ap_<?= $name ?>" name="<?= $name ?>" <?= $req ? 'required' : '' ?>>
                                                                <?php if ($apGs[$col]): ?>
                                                                    <option value="<?= $h($apGs[$col]) ?>" selected><?= $h(($apGs[$nameCol] ?? '') . ' - ' . $apGs[$col]) ?></option>
                                                                <?php endif; ?>
                                                            </select>
                                                        </div>
                                                    <?php endforeach; ?>
                                                    <button type="submit" class="btn btn-warning"><i class="bi bi-save"></i> Save approvers</button>
                                                </form>
                                            <?php endif; ?>
                                        </div>
                                    </div>

                                    <h6 class="mt-4">Change history</h6>
                                    <?php if ($apLog): ?>
                                        <table class="table table-sm small">
                                            <thead class="table-light">
                                                <tr>
                                                    <th>When</th>
                                                    <th>Field</th>
                                                    <th>From</th>
                                                    <th>To</th>
                                                    <th>Changed by</th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                <?php foreach ($apLog as $l): ?>
                                                    <tr>
                                                        <td><?= $h(date('d/m/Y h:i A', strtotime($l['changed_on']))) ?></td>
                                                        <td><?= $h($fieldLabels[$l['field']] ?? $l['field']) ?></td>
                                                        <td><?= $h($l['old_value'] ?? '-') ?></td>
                                                        <td><?= $h($l['new_value'] ?? '-') ?></td>
                                                        <td><?= $h(($l['changed_by_name'] ?? '') . ' (' . $l['changed_by'] . ')') ?></td>
                                                    </tr>
                                                <?php endforeach; ?>
                                            </tbody>
                                        </table>
                                    <?php else: ?>
                                        <p class="small text-muted">No changes recorded.</p>
                                    <?php endif; ?>
                                <?php endif; ?>
                            <?php endif; ?>

                        </div>
                    </div>
                </div>
            </div>
        </section>
    </main>

    <a href="#" class="back-to-top d-flex align-items-center justify-content-center"><i class="bi bi-arrow-up-short"></i></a>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.2.3/dist/js/bootstrap.bundle.min.js" integrity="sha384-kenU1KFdBIe4zVF0s0G1M5b4hcpxyD9F7jL+jjXkk+Q2h455rYXK/7HAuoJl+0I4" crossorigin="anonymous"></script>
    <script src="../assets_new/js/main.js"></script>

    <script>
        // Associate pickers (same source as before)
        $(function() {
            $('.associate-select').select2({
                ajax: {
                    url: 'fetch_associates.php',
                    dataType: 'json',
                    delay: 250,
                    data: params => ({
                        q: params.term,
                        isActive: true
                    }),
                    processResults: data => ({
                        results: data.results
                    }),
                    cache: true
                },
                minimumInputLength: 2,
                placeholder: 'Search name or associate number',
                allowClear: true,
                width: '100%'
            });
        });
    </script>

    <?php if ($tab === 'create'): ?>
        <script>
            (function() {
                let LIB = <?= json_encode($activeLibrary, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
                const MAX = {
                    Goal: <?= GS_MAX_GOALS ?>,
                    Attribute: <?= GS_MAX_ATTRIBUTES ?>
                };
                let byId = Object.fromEntries(LIB.map(i => [i.id, i]));
                // selected: [{id, rating}] in display order
                let selected = <?= json_encode($oldSelected) ?>.filter(s => byId[s.id]).map(s => ({
                    id: s.id,
                    rating: s.rating >= 1 && s.rating <= 5 ? s.rating : byId[s.id].max_rating
                }));
                const checked = new Set();

                const $ = id => document.getElementById(id);
                const el = (tag, attrs = {}, kids = []) => {
                    const n = document.createElement(tag);
                    for (const [k, v] of Object.entries(attrs)) {
                        if (k === 'text') n.textContent = v;
                        else if (k === 'class') n.className = v;
                        else n.setAttribute(k, v);
                    }
                    [].concat(kids).forEach(c => c && n.appendChild(typeof c === 'string' ? document.createTextNode(c) : c));
                    return n;
                };
                const roleSel = $('gs_role');
                const isSelected = id => selected.some(s => s.id === id);
                const countOf = type => selected.filter(s => byId[s.id].type === type).length;

                function roleFiltered() {
                    const role = roleSel.value;
                    if ($('showAllRoles').checked || !role) return LIB;
                    return LIB.filter(i => i.roles.includes(role));
                }

                function visibleItems() {
                    const q = $('libSearch').value.trim().toLowerCase();
                    const t = $('libType').value;
                    return roleFiltered().filter(i => !isSelected(i.id) &&
                        (!t || i.type === t) &&
                        (!q || (i.parameter + ' ' + i.expectation + ' ' + i.category).toLowerCase().includes(q)));
                }

                function renderGroups() {
                    const gs = $('groupSelect');
                    const prev = gs.value;
                    const counts = {};
                    roleFiltered().forEach(i => {
                        if (i.category && !isSelected(i.id)) counts[i.category] = (counts[i.category] || 0) + 1;
                    });
                    gs.innerHTML = '';
                    gs.appendChild(el('option', {
                        value: '',
                        text: Object.keys(counts).length ? 'Select a group…' : 'No groups available'
                    }));
                    Object.keys(counts).sort().forEach(g => gs.appendChild(el('option', {
                        value: g,
                        text: `${g} (${counts[g]})`
                    })));
                    if (counts[prev]) gs.value = prev;
                }

                function itemMeta(i) {
                    return el('div', {
                        class: 'meta'
                    }, [
                        el('span', {
                            class: 'badge ' + (i.type === 'Goal' ? 'badge-goal' : 'badge-attr'),
                            text: i.type
                        }),
                        i.category ? el('span', {
                            class: 'text-muted ms-1',
                            text: i.category
                        }) : null
                    ]);
                }

                function renderAvailable() {
                    const list = $('availList');
                    list.innerHTML = '';
                    const items = visibleItems();
                    if (!roleSel.value && !$('showAllRoles').checked) {
                        list.appendChild(el('div', {
                            class: 'gs-empty',
                            text: 'Select the role in step 1 to see the goals and attributes for that role, or switch on "Show items for all roles".'
                        }));
                    } else if (!items.length) {
                        list.appendChild(el('div', {
                            class: 'gs-empty',
                            text: 'No more items match.'
                        }));
                    }
                    if (roleSel.value || $('showAllRoles').checked) {
                        items.forEach(i => {
                            const cb = el('input', {
                                type: 'checkbox',
                                class: 'form-check-input mt-1'
                            });
                            cb.checked = checked.has(i.id);
                            cb.addEventListener('change', () => cb.checked ? checked.add(i.id) : checked.delete(i.id));
                            const row = el('label', {
                                class: 'gs-item',
                                title: 'Double-click to add'
                            }, [
                                cb,
                                el('div', {
                                    class: 'txt'
                                }, [el('div', {
                                    class: 'p',
                                    text: i.parameter
                                }), el('div', {
                                    class: 'e',
                                    text: i.expectation
                                }), itemMeta(i)])
                            ]);
                            row.addEventListener('dblclick', e => {
                                e.preventDefault();
                                add([i.id]);
                            });
                            list.appendChild(row);
                        });
                    }
                    $('availCount').textContent = (roleSel.value || $('showAllRoles').checked) ? items.length + ' shown' : '';
                }

                function renderSelected() {
                    const renderList = (type, box) => {
                        box.innerHTML = '';
                        const rows = selected.filter(s => byId[s.id].type === type);
                        if (!rows.length) box.appendChild(el('div', {
                            class: 'gs-empty',
                            text: `No ${type.toLowerCase()}s selected yet.`
                        }));
                        rows.forEach((s, idx) => {
                            const i = byId[s.id];
                            const rating = el('select', {
                                    class: 'form-select form-select-sm gs-rating',
                                    name: `max_rating[${i.id}]`,
                                    title: 'Max rating (weight)'
                                },
                                [1, 2, 3, 4, 5].map(n => el('option', {
                                    value: n,
                                    text: n
                                })));
                            rating.value = s.rating;
                            rating.addEventListener('change', () => s.rating = parseInt(rating.value, 10));
                            const btn = (icon, title, fn, cls = 'btn-outline-secondary') => {
                                const b = el('a', {
                                    href: '#',
                                    role: 'button',
                                    class: 'btn btn-sm ' + cls,
                                    title
                                }, [el('i', {
                                    class: 'bi ' + icon
                                })]);
                                b.addEventListener('click', e => {
                                    e.preventDefault();
                                    fn();
                                });
                                return b;
                            };
                            box.appendChild(el('div', {
                                class: 'gs-item'
                            }, [
                                el('span', {
                                    class: 'badge bg-light text-dark border mt-1',
                                    text: String(type === 'Goal' ? idx + 1 : idx + 11)
                                }),
                                el('input', {
                                    type: 'hidden',
                                    name: 'items[]',
                                    value: i.id
                                }),
                                el('div', {
                                    class: 'txt'
                                }, [el('div', {
                                    class: 'p',
                                    text: i.parameter
                                }), el('div', {
                                    class: 'e',
                                    text: i.expectation
                                }), itemMeta(i)]),
                                el('div', {
                                    class: 'd-flex flex-column gap-1 align-items-end'
                                }, [
                                    rating,
                                    el('div', {
                                        class: 'gs-actions d-flex gap-1'
                                    }, [
                                        btn('bi-arrow-up', 'Move up', () => move(s.id, -1)),
                                        btn('bi-arrow-down', 'Move down', () => move(s.id, 1)),
                                        btn('bi-x-lg', 'Remove', () => remove(s.id), 'btn-outline-danger')
                                    ])
                                ])
                            ]));
                        });
                    };
                    renderList('Goal', $('selGoals'));
                    renderList('Attribute', $('selAttrs'));
                    const g = countOf('Goal'),
                        a = countOf('Attribute');
                    $('goalCount').textContent = `${g}/${MAX.Goal}`;
                    $('attrCount').textContent = `${a}/${MAX.Attribute}`;
                    $('goalCount').classList.toggle('full', g >= MAX.Goal);
                    $('attrCount').classList.toggle('full', a >= MAX.Attribute);
                    $('totalCount').textContent = g + a;
                }

                function renderAll() {
                    renderGroups();
                    renderAvailable();
                    renderSelected();
                }

                function add(ids) {
                    const skipped = {
                        Goal: 0,
                        Attribute: 0
                    };
                    ids.forEach(id => {
                        const i = byId[id];
                        if (!i || isSelected(id)) return;
                        if (countOf(i.type) >= MAX[i.type]) {
                            skipped[i.type]++;
                            return;
                        }
                        selected.push({
                            id,
                            rating: i.max_rating
                        });
                        checked.delete(id);
                    });
                    renderAll();
                    const msg = [];
                    if (skipped.Goal) msg.push(`${skipped.Goal} goal(s) not added: the limit is ${MAX.Goal} goals.`);
                    if (skipped.Attribute) msg.push(`${skipped.Attribute} attribute(s) not added: the limit is ${MAX.Attribute} attributes.`);
                    if (msg.length) alert(msg.join('\n'));
                }

                function remove(id) {
                    selected = selected.filter(s => s.id !== id);
                    renderAll();
                }

                function move(id, dir) {
                    const type = byId[id].type;
                    const sameType = selected.filter(s => byId[s.id].type === type);
                    const idx = sameType.findIndex(s => s.id === id),
                        to = idx + dir;
                    if (to < 0 || to >= sameType.length) return;
                    [sameType[idx], sameType[to]] = [sameType[to], sameType[idx]];
                    selected = [...sameType, ...selected.filter(s => byId[s.id].type !== type)];
                    renderSelected();
                }
                const click = (id, fn) => $(id).addEventListener('click', e => {
                    e.preventDefault();
                    fn();
                });

                click('addChecked', () => {
                    if (!checked.size) return alert('Tick the items you want to add, or double-click an item.');
                    add(LIB.filter(i => checked.has(i.id)).map(i => i.id));
                });
                click('addShown', () => add(visibleItems().map(i => i.id)));
                click('addGroup', () => {
                    const g = $('groupSelect').value;
                    if (!g) return alert('Select a group first.');
                    add(roleFiltered().filter(i => i.category === g).map(i => i.id));
                });
                click('clearAll', () => {
                    if (selected.length && confirm('Remove all selected goals and attributes?')) {
                        selected = [];
                        renderAll();
                    }
                });

                ['libSearch'].forEach(id => $(id).addEventListener('input', renderAvailable));
                ['libType'].forEach(id => $(id).addEventListener('change', renderAvailable));
                $('showAllRoles').addEventListener('change', renderAll);
                roleSel.addEventListener('change', () => {
                    const role = roleSel.value;
                    const notForRole = role ? selected.filter(s => !byId[s.id].roles.includes(role)).length : 0;
                    if (notForRole) alert(`${notForRole} selected item(s) are not marked for the role "${role}". They are kept; remove them if they don't apply.`);
                    renderAll();
                });

                $('createForm').addEventListener('submit', e => {
                    const v = n => (document.querySelector(`[name="${n}"]`) || {}).value || '';
                    const ap = v('appraisee_associate_number');
                    if (ap && [v('manager1_associatenumber'), v('manager_associate_number'), v('reviewer_associate_number')].includes(ap)) {
                        e.preventDefault();
                        return alert('The appraisee cannot also be the immediate manager, manager or reviewer of the same goal sheet.');
                    }
                    if ($('ed').value && $('sd').value && $('ed').value < $('sd').value) {
                        e.preventDefault();
                        return alert('Effective end date cannot be before the start date.');
                    }
                    if (!selected.length) {
                        e.preventDefault();
                        return alert('Select at least one goal or attribute.');
                    }
                    if (!confirm(`Create this goal sheet with ${countOf('Goal')} goal(s) and ${countOf('Attribute')} attribute(s)?`)) {
                        e.preventDefault();
                        return;
                    }
                    $('createBtn').disabled = true;
                    $('createBtn').innerHTML = '<span class="spinner-border spinner-border-sm"></span> Creating...';
                });

                /* ---- Sync: reload the library list without reloading the page (selection and form are kept) ---- */
                let syncing = false;
                function syncLibrary(quiet) {
                    if (syncing) return;
                    syncing = true;
                    const b = $('syncLib'), info = $('syncInfo');
                    const old = b.innerHTML;
                    b.innerHTML = '<span class="spinner-border spinner-border-sm"></span> Syncing';
                    fetch('create_goalsheet.php?action=library_json', { headers: { 'X-Requested-With': 'fetch' }, cache: 'no-store' })
                        .then(r => r.json())
                        .then(d => {
                            if (!d.success) throw new Error();
                            const before = new Set(LIB.map(i => i.id));
                            LIB = d.items;
                            byId = Object.fromEntries(LIB.map(i => [i.id, i]));
                            const added = LIB.filter(i => !before.has(i.id)).length;
                            const gone = selected.filter(s => !byId[s.id]).length;
                            selected = selected.filter(s => byId[s.id]);   // items switched off in the library can't be used
                            renderAll();
                            const t = new Date().toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });
                            info.textContent = (added ? added + ' new item' + (added === 1 ? '' : 's') : (quiet ? '' : 'Up to date')) + (added || !quiet ? ' · ' + t : '');
                            if (gone) alert(gone + ' selected item(s) were switched off in the library and have been removed from this goal sheet.');
                        })
                        .catch(() => { if (!quiet) info.textContent = 'Could not sync. Please try again.'; })
                        .finally(() => { b.innerHTML = old; syncing = false; });
                }
                click('syncLib', () => syncLibrary(false));

                /* ---- Duration: fills the end date from the start date ---- */
                const pad = n => String(n).padStart(2, '0');
                const iso = d => d.getFullYear() + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate());
                function endFor(start, dur) {
                    const [y, m, d] = start.split('-').map(Number);
                    if (dur === 'fy') return iso(new Date(m >= 4 ? y + 1 : y, 2, 31));   // 31 March of that appraisal year
                    const months = parseInt(dur, 10);
                    // same day N months later, minus one day (1 Apr + 12 months = 31 Mar); short months clamp to their last day
                    const target = new Date(y, m - 1 + months, 1);
                    const lastDay = new Date(target.getFullYear(), target.getMonth() + 1, 0).getDate();
                    target.setDate(Math.min(d, lastDay));
                    target.setDate(target.getDate() - 1);
                    return iso(target);
                }
                const dur = $('gs_duration');
                let settingEnd = false;
                function applyDuration() {
                    if (!dur.value || !$('sd').value) return;
                    settingEnd = true;
                    $('ed').value = endFor($('sd').value, dur.value);
                    settingEnd = false;
                    $('durHelp').textContent = 'End date set to ' + new Date($('ed').value + 'T00:00').toLocaleDateString('en-GB', { day: '2-digit', month: 'short', year: 'numeric' }) + '.';
                }
                dur.addEventListener('change', () => {
                    if (dur.value && !$('sd').value) $('durHelp').textContent = 'Pick the start date first.';
                    else if (!dur.value) $('durHelp').textContent = 'Pick the end date yourself.';
                    applyDuration();
                });
                $('sd').addEventListener('change', applyDuration);
                $('ed').addEventListener('change', () => {
                    if (!settingEnd && dur.value) { dur.value = ''; $('durHelp').textContent = 'Custom end date.'; }
                });
                // Suggest a duration from the appraisal type when none is chosen yet
                const typeSel = document.querySelector('[name="appraisal_type"]');
                if (typeSel) typeSel.addEventListener('change', () => {
                    if (dur.value || $('ed').value) return;
                    const map = { 'Quarterly': '3', 'Annual': 'fy' };
                    if (map[typeSel.value]) { dur.value = map[typeSel.value]; applyDuration(); }
                });

                renderAll();
            })();
        </script>
    <?php elseif ($tab === 'library'): ?>
        <script>
            (function() {
                const $ = id => document.getElementById(id);
                const roleCbs = [...document.querySelectorAll('.role-cb')];
                $('roleAll').addEventListener('change', e => roleCbs.forEach(cb => cb.checked = e.target.checked));
                roleCbs.forEach(cb => cb.addEventListener('change', () => $('roleAll').checked = roleCbs.every(c => c.checked)));

                function resetForm() {
                    $('libForm').reset();
                    $('lib_id').value = '';
                    $('libFormTitle').textContent = 'Add library item';
                    $('libSave').textContent = 'Add item';
                    $('libCancel').classList.add('d-none');
                }
                document.querySelectorAll('.lib-edit').forEach(a => a.addEventListener('click', e => {
                    e.preventDefault();
                    const it = JSON.parse(a.dataset.item);
                    $('lib_id').value = it.id;
                    $(it.type === 'Goal' ? 't_goal' : 't_attr').checked = true;
                    $('lib_parameter').value = it.parameter;
                    $('lib_expectation').value = it.expectation;
                    $('lib_category').value = it.category || '';
                    roleCbs.forEach(cb => cb.checked = it.roles.includes(cb.value));
                    $('roleAll').checked = roleCbs.every(c => c.checked);
                    $('lib_max').value = it.max_rating;
                    $('lib_sort').value = it.sort_order;
                    $('lib_active').checked = it.active;
                    $('libFormTitle').textContent = 'Edit library item #' + it.id;
                    $('libSave').textContent = 'Save changes';
                    $('libCancel').classList.remove('d-none');
                    $('libForm').scrollIntoView({
                        behavior: 'smooth'
                    });
                }));
                $('libCancel').addEventListener('click', e => {
                    e.preventDefault();
                    resetForm();
                });
                $('libForm').addEventListener('submit', e => {
                    if (!roleCbs.some(c => c.checked)) {
                        e.preventDefault();
                        alert('Select at least one role.');
                    }
                });

                // Library table filters
                const rows = [...document.querySelectorAll('#libTable tbody tr')];

                function filter() {
                    const q = $('lf_search').value.trim().toLowerCase(),
                        t = $('lf_type').value,
                        g = $('lf_group').value,
                        r = $('lf_role').value;
                    let n = 0;
                    rows.forEach(tr => {
                        const show = (!q || tr.dataset.text.includes(q)) && (!t || tr.dataset.type === t) &&
                            (!g || tr.dataset.group === g) && (!r || JSON.parse(tr.dataset.roles).includes(r));
                        tr.style.display = show ? '' : 'none';
                        if (show) n++;
                    });
                    $('lf_count').textContent = `${n} of ${rows.length} item(s)`;
                }
                ['lf_search'].forEach(id => $(id).addEventListener('input', filter));
                ['lf_type', 'lf_group', 'lf_role'].forEach(id => $(id).addEventListener('change', filter));
                filter();
            })();
        </script>
    <?php else: ?>
        <script>
            const apForm = document.getElementById('approverForm');
            if (apForm) apForm.addEventListener('submit', e => {
                const ap = document.getElementById('ap_appraisee').value;
                const vals = ['manager1_associatenumber', 'manager_associate_number', 'reviewer_associate_number'].map(n => (apForm.querySelector(`[name="${n}"]`) || {}).value || '');
                if (vals.includes(ap)) {
                    e.preventDefault();
                    return alert('The appraisee cannot be their own immediate manager, manager or reviewer.');
                }
                if (!confirm('Save the new approvers for this goal sheet?')) e.preventDefault();
            });
        </script>
    <?php endif; ?>
</body>

</html>