<?php
/**
 * Reassign holistic progress cards to another class teacher (one or many), from holistic_cards.php.
 * Access is controlled in the Access Panel (Admin by default, see migrations/holistic_card.sql).
 * Submitted cards are not moved: unlock them first.
 * POST: ids[] (card ids), teacher_id, back (return URL on holistic_cards.php)
 */
require_once __DIR__ . "/../../bootstrap.php";
include("../../util/login_util.php");

if (!isLoggedIn("aid")) {
    $_SESSION["login_redirect"] = $_SERVER["PHP_SELF"];
    header("Location: index.php");
    exit;
}
validation();   // page access (Access Panel)
require_once __DIR__ . '/holistic_util.php';

$back = (string)($_POST['back'] ?? '');
if (!preg_match('#^holistic_cards\.php(\?[^\s<>"]*)?$#', $back)) $back = 'holistic_cards.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ' . $back);
    exit;
}

$ids = array_values(array_unique(array_filter(array_map('intval', (array)($_POST['ids'] ?? [])))));
$teacher = strtoupper(trim((string)($_POST['teacher_id'] ?? '')));

if (!$ids || $teacher === '') {
    $_SESSION['hc_flash'] = ['danger', 'Please select at least one card and the new class teacher.'];
} elseif ($filterstatus !== 'Active') {
    $_SESSION['hc_flash'] = ['danger', 'Only active members can reassign cards.'];
} else {
    $t = pg_query_params($con, "SELECT fullname FROM rssimyaccount_members WHERE associatenumber = $1 AND filterstatus = 'Active'", [$teacher]);
    if (!$t || !pg_num_rows($t)) {
        $_SESSION['hc_flash'] = ['danger', 'The selected class teacher is not an active associate.'];
    } else {
        $name = pg_fetch_result($t, 0, 0);
        $idArr = '{' . implode(',', $ids) . '}';
        $r = pg_query_params($con, "UPDATE holistic_cards SET teacher_id = $1, assigned_by = $2, assigned_on = NOW()
            WHERE id = ANY($3::int[]) AND status <> 'Submitted' AND teacher_id <> $1", [$teacher, $associatenumber, $idArr]);
        $moved = $r ? pg_affected_rows($r) : 0;
        $c = pg_query_params($con, "SELECT COUNT(*) FILTER (WHERE status = 'Submitted'), COUNT(*) FILTER (WHERE teacher_id = $2 AND status <> 'Submitted')
            FROM holistic_cards WHERE id = ANY($1::int[])", [$idArr, $teacher]);
        [$submitted, $already] = $c ? array_map('intval', pg_fetch_row($c)) : [0, 0];
        $already -= $moved;
        $msg = "Reassigned $moved card" . ($moved === 1 ? '' : 's') . " to $name ($teacher).";
        if ($submitted) $msg .= "\n$submitted submitted card" . ($submitted === 1 ? ' was' : 's were') . ' not moved. Unlock ' . ($submitted === 1 ? 'it' : 'them') . ' first if the new teacher should change ' . ($submitted === 1 ? 'it' : 'them') . '.';
        if ($already > 0) $msg .= "\n$already card" . ($already === 1 ? ' was' : 's were') . " already with $name.";
        $_SESSION['hc_flash'] = [$moved ? ($submitted ? 'warning' : 'success') : 'warning', $msg];
    }
}
header('Location: ' . $back);
exit;
