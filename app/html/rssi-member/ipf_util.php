<?php
/**
 * Shared IPF logic for the manager evaluation pages
 * (manager_response.php, mresponse_save.php, mresponse_submit.php, m1response_submit.php).
 *
 * IPF = weighted average of the ratings (0-5):
 *     IPF = Σ(rating × weight) / Σ(weight)
 * weight = the item's Max Rating (1-5) set when the goal sheet was created.
 * Old goal sheets without a valid Max Rating use weight 1 for that item, so a sheet
 * where every item has the same weight gives exactly the old simple average.
 */

if (!function_exists('ipf_weight')) {

    function ipf_weight($maxRating)
    {
        $w = filter_var($maxRating, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 5]]);
        return $w === false ? 1 : $w;
    }

    /** A slot is a real goal/attribute only when it has a parameter */
    function ipf_slot_used(array $sheet, $i)
    {
        return trim(html_entity_decode((string)($sheet["parameter_$i"] ?? ''), ENT_QUOTES, 'UTF-8')) !== '';
    }

    /**
     * Read ratings from the posted form.
     * Returns [ratings (slot => int|null), invalidSlots[], unratedSlots[]]
     */
    function ipf_ratings_from_post(array $sheet, array $post)
    {
        $ratings = $invalid = $unrated = [];
        for ($i = 1; $i <= 20; $i++) {
            $ratings[$i] = null;
            if (!ipf_slot_used($sheet, $i)) continue;               // empty slot: never rated
            $v = $post["rating_obtained_$i"] ?? null;
            if ($v === null || $v === '') {
                $unrated[] = $i;
                continue;
            }
            $r = filter_var($v, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 5]]);
            if ($r === false) $invalid[] = $i;
            else $ratings[$i] = $r;
        }
        return [$ratings, $invalid, $unrated];
    }

    /** Weighted IPF (2 decimals) or null when nothing is rated */
    function ipf_calculate(array $sheet, array $ratings)
    {
        $sumW = 0;
        $sumRW = 0;
        for ($i = 1; $i <= 20; $i++) {
            if (!isset($ratings[$i]) || $ratings[$i] === null || !ipf_slot_used($sheet, $i)) continue;
            $w = ipf_weight($sheet["max_rating_$i"] ?? null);
            $sumW  += $w;
            $sumRW += $ratings[$i] * $w;
        }
        return $sumW > 0 ? round($sumRW / $sumW, 2) : null;
    }

    function ipf_load_sheet($con, $goalsheetid)
    {
        $r = pg_query_params($con, "SELECT * FROM appraisee_response WHERE goalsheetid = $1", [$goalsheetid]);
        return $r ? (pg_fetch_assoc($r) ?: null) : null;
    }

    /**
     * Server-side access check (mirrors what manager_response.php shows).
     * $action: 'save' | 'submit_manager1' | 'submit_manager'
     * Returns an error message, or null when allowed.
     */
    function ipf_access_error($sheet, $user, $role, $action)
    {
        if (!$sheet) return 'Goal sheet not found.';
        $isAdmin    = ($role === 'Admin');
        $isManager1 = !empty($sheet['manager1_associatenumber']) && $sheet['manager1_associatenumber'] === $user;
        $isManager  = $sheet['manager_associatenumber'] === $user;
        $hasM1      = !empty($sheet['manager1_associatenumber']);
        $m1Done     = $sheet['manager1_evaluation_complete'] === 'yes';

        if ($sheet['ipf_process_closed_on'] !== null)          return 'This goal sheet process is closed.';
        if ($sheet['appraisee_response_complete'] !== 'yes')    return 'The self-assessment has not been submitted yet.';
        if ($sheet['manager_evaluation_complete'] === 'yes')    return 'The manager evaluation has already been submitted.';

        switch ($action) {
            case 'submit_manager1':
                if (!$isManager1) return 'Only the immediate manager can submit this evaluation.';
                if ($m1Done)      return 'The immediate manager evaluation has already been submitted.';
                return null;

            case 'submit_manager':
                if (!$isManager && !$isAdmin) return 'Only the manager can submit this evaluation.';
                if ($hasM1 && !$m1Done && !$isAdmin) return 'The immediate manager has not submitted their evaluation yet.';
                return null;

            case 'save':
            default:
                if (!$isManager1 && !$isManager && !$isAdmin) return "You don't have access to this goal sheet.";
                if ($isManager1 && !$isAdmin && $m1Done) return 'You have already submitted your evaluation.';
                if ($isManager && !$isManager1 && !$isAdmin && $hasM1 && !$m1Done) return 'The immediate manager has not submitted their evaluation yet.';
                return null;
        }
    }

    /**
     * Save remarks + ratings + IPF. $extraSet: extra "column => value" pairs (e.g. completion flags).
     * Returns affected rows (0 on failure).
     */
    function ipf_save($con, $goalsheetid, array $post, array $ratings, $ipf, array $extraSet = [])
    {
        $params = [];
        $p = function ($v) use (&$params) { $params[] = $v; return '$' . count($params); };
        $set = [];
        foreach ($extraSet as $col => $val) $set[] = "$col = " . $p($val);
        for ($i = 1; $i <= 20; $i++) {
            // Only when the form sends remark boxes (the old table layout). The conversation layout keeps
            // comments in appraisee_response_N, so old remarks are left untouched here.
            if (array_key_exists("manager_remarks_$i", $post)) {
                $set[] = "manager_remarks_$i = " . $p($post["manager_remarks_$i"]) . "::text";
            }
            $set[] = "rating_obtained_$i = " . $p($ratings[$i]) . "::integer";
        }
        $set[] = "ipf = " . $p($ipf) . "::numeric";
        $sql = "UPDATE appraisee_response SET " . implode(', ', $set) . " WHERE goalsheetid = " . $p($goalsheetid)
             . " AND ipf_process_closed_on IS NULL AND COALESCE(manager_evaluation_complete, '') <> 'yes'";
        $res = pg_query_params($con, $sql, $params);
        if ($res === false) {
            error_log('[ipf_save] ' . pg_last_error($con));
            return 0;
        }
        return pg_affected_rows($res);
    }

    /** name + email of the people on a goal sheet */
    function ipf_people($con, $sheet)
    {
        $out = [];
        foreach (['appraisee' => 'appraisee_associatenumber', 'manager1' => 'manager1_associatenumber',
                  'manager' => 'manager_associatenumber', 'reviewer' => 'reviewer_associatenumber'] as $k => $col) {
            $out[$k] = ['name' => '', 'email' => '', 'id' => $sheet[$col] ?? null];
            if (empty($sheet[$col])) continue;
            $r = pg_query_params($con, "SELECT fullname, email FROM rssimyaccount_members WHERE associatenumber = $1", [$sheet[$col]]);
            if ($r && ($row = pg_fetch_assoc($r))) $out[$k] = ['name' => $row['fullname'], 'email' => $row['email'], 'id' => $sheet[$col]];
        }
        return $out;
    }

    /** Result page shared by the three handlers */
    function ipf_render_result($ok, $goalsheetid, $title, $message, $error = null)
    {
        $h = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
        $back = 'manager_response.php?goalsheetid=' . urlencode((string)$goalsheetid);
        ?>
        <!DOCTYPE html>
        <html>
        <head>
            <meta charset="UTF-8">
            <meta name="viewport" content="width=device-width, initial-scale=1">
            <?php include 'includes/meta.php' ?>
            <link rel="shortcut icon" href="../img/favicon.ico" type="image/x-icon" />
            <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/bootstrap/5.1.0/css/bootstrap.min.css">
        </head>
        <body>
            <div class="container mt-4">
                <div class="alert alert-<?= $ok ? 'success' : 'danger' ?>" role="alert">
                    <h4 class="alert-heading"><?= $h($title) ?></h4>
                    <hr>
                    <p><?= $h($message) ?></p>
                    <?php if ($error): ?><p class="mb-2"><strong>Reason:</strong> <?= $h($error) ?></p><?php endif; ?>
                    <a href="<?= $h($back) ?>" class="btn btn-primary">Back to Goal Sheet</a>
                </div>
            </div>
            <?php if ($ok): ?>
                <script>
                    if (window.history.replaceState) window.history.replaceState(null, null, window.location.href);
                </script>
            <?php endif; ?>
        </body>
        </html>
        <?php
    }
}


/**
 * Appraisee feedback on the appraisal discussion (table appraisal_discussion_feedback,
 * see migrations/appraisal_discussion_feedback.sql). Asked once the IPF is released and
 * BEFORE the appraisee sees the IPF, ratings and post-submission comments, so the answers
 * describe the discussion itself and not the result. Only Admin sees them (ipf-management.php).
 */
if (!function_exists('ipf_discussion_feedback')) {

    /** The feedback row, null when not given yet, or false when the table doesn't exist (feature off). */
    function ipf_discussion_feedback($con, $goalsheetid)
    {
        static $cache = [];
        if (array_key_exists($goalsheetid, $cache)) return $cache[$goalsheetid];
        $r = @pg_query_params($con, "SELECT * FROM appraisal_discussion_feedback WHERE goalsheetid = $1", [(string)$goalsheetid]);
        return $cache[$goalsheetid] = $r ? (pg_fetch_assoc($r) ?: null) : false;
    }

    /** True while the IPF stays hidden from this user because they still have to share the discussion feedback. */
    function ipf_feedback_pending($con, array $sheet, $user)
    {
        if ((string)($sheet['appraisee_associatenumber'] ?? '') !== (string)$user) return false;
        if (($sheet['reviewer_response_complete'] ?? '') !== 'yes') return false;
        if (!empty($sheet['ipf_response']) || !empty($sheet['ipf_process_closed_on'])) return false;
        return ipf_discussion_feedback($con, $sheet['goalsheetid']) === null;
    }

    /** Questions (also used by the Admin view) */
    function ipf_feedback_questions()
    {
        return [
            'overall_rating' => 'Overall, how did the discussion go?',
            'explained'      => 'Did your manager explain how your performance was assessed?',
            'guidance'       => 'Did you get clear guidance on what to improve or focus on next?',
            'heard'          => 'Did you feel heard and able to share your point of view?',
        ];
    }

    function ipf_feedback_rating_labels()
    {
        return [1 => 'Very poor', 2 => 'Poor', 3 => 'Okay', 4 => 'Good', 5 => 'Excellent'];
    }
}

