<?php
/**
 * Due dates for goal sheet reminders (used only by goalsheet_remind.php; nothing is shown on the goal sheet pages).
 *
 * Each step is due a number of business days (Monday-Friday, holidays not counted) before the goal sheet's
 * effective end date. Admin sets the numbers on goalsheet_reminder_settings.php (table goalsheet_reminder_settings,
 * see migrations/goalsheet_reminder_settings.sql); until then the defaults below apply.
 * If the goal sheet reached a person late, they still get at least 'min_days' business days from the day it
 * reached them. The IPF response stays due 3 days after the IPF is released.
 */
if (!defined('GRD_DEFAULTS')) {
    define('GRD_DEFAULTS', ['self' => 10, 'manager1' => 7, 'manager' => 5, 'reviewer' => 3, 'min_days' => 2]);
    define('GRD_LABELS', [
        'self'     => 'Appraisee self-assessment',
        'manager1' => 'Immediate manager evaluation',
        'manager'  => 'Manager evaluation',
        'reviewer' => 'Reviewer approval',
        'min_days' => 'Minimum time for a step that arrives late',
    ]);
    define('GRD_MAX', 60);
}

/** Saved settings, else the defaults */
function grd_settings($con): array
{
    static $cache = null;
    if ($cache !== null) return $cache;
    $cache = GRD_DEFAULTS;
    $r = @pg_query($con, "SELECT setting, value FROM goalsheet_reminder_settings");
    if ($r) while ($row = pg_fetch_assoc($r)) {
        if (array_key_exists($row['setting'], $cache)) $cache[$row['setting']] = (int)$row['value'];
    }
    return $cache;
}

/** $n business days before a date (Y-m-d in, Y-m-d out) */
function grd_bd_before(string $ymd, int $n): string
{
    $ts = strtotime($ymd);
    while ($n > 0) {
        $ts = strtotime('-1 day', $ts);
        if ((int)date('N', $ts) <= 5) $n--;
    }
    return date('Y-m-d', $ts);
}

/** $n business days after a date (Y-m-d in, Y-m-d out) */
function grd_bd_after(string $ymd, int $n): string
{
    $ts = strtotime(substr($ymd, 0, 10));
    while ($n > 0) {
        $ts = strtotime('+1 day', $ts);
        if ((int)date('N', $ts) <= 5) $n--;
    }
    return date('Y-m-d', $ts);
}

/** Due date (Y-m-d) of the step the goal sheet is waiting on, or '' when it cannot be worked out */
function grd_due(array $g, string $stage, array $cfg): string
{
    if ($stage === 'ipf') {
        return !empty($g['goalsheet_reviewed_on']) ? date('Y-m-d', strtotime($g['goalsheet_reviewed_on'] . ' +3 days')) : '';
    }
    if (empty($g['effective_end_date']) || !isset($cfg[$stage])) return '';
    $due = grd_bd_before($g['effective_end_date'], $cfg[$stage]);
    // the day the goal sheet reached this person
    $arrived = '';
    if ($stage === 'manager1') $arrived = (string)($g['goalsheet_submitted_on'] ?? '');
    if ($stage === 'manager') $arrived = (string)(!empty($g['manager1_associatenumber']) ? ($g['goalsheet_evaluated1_on'] ?? '') : ($g['goalsheet_submitted_on'] ?? ''));
    if ($stage === 'reviewer') $arrived = (string)($g['goalsheet_evaluated_on'] ?? '');
    if ($arrived !== '') {
        $min = grd_bd_after($arrived, $cfg['min_days']);
        if ($min > $due) $due = $min;
    }
    return $due;
}

/** Check values from the settings page. Returns [clean values, errors] */
function grd_validate(array $in): array
{
    $clean = [];
    $errors = [];
    foreach (GRD_DEFAULTS as $k => $def) {
        $v = trim((string)($in[$k] ?? ''));
        $min = $k === 'min_days' ? 1 : 0;
        if ($v === '' || !ctype_digit($v) || (int)$v < $min || (int)$v > GRD_MAX) {
            $errors[] = GRD_LABELS[$k] . ": enter a whole number of business days from $min to " . GRD_MAX . '.';
        } else {
            $clean[$k] = (int)$v;
        }
    }
    $order = ['self', 'manager1', 'manager', 'reviewer'];
    for ($i = 1; $i < count($order); $i++) {
        [$a, $b] = [$order[$i - 1], $order[$i]];
        if (isset($clean[$a], $clean[$b]) && $clean[$b] > $clean[$a]) {
            $errors[] = GRD_LABELS[$b] . ' cannot be due before ' . strtolower(GRD_LABELS[$a]) . '.';
        }
    }
    return [$clean, $errors];
}
