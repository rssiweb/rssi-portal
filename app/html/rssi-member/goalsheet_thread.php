<?php
/**
 * Continuous-feedback comment threads for goal sheets.
 * ----------------------------------------------------------------------------
 * NO table changes. Each goal/attribute keeps its whole conversation in its
 * existing appraisee_response_N cell as JSON:
 *   {"v":1,"c":[{"id":"…","by":"A1","r":"appraisee","at":"2026-12-20T09:10:00+05:30","ed":null,"t":"text"}, …]}
 * r = appraisee | manager1 | manager | reviewer | admin
 *
 * Old goal sheets (plain text) are converted only when shown:
 *   appraisee_response_N text -> one appraisee comment dated on goalsheet_submitted_on
 *   manager_remarks_N text    -> one manager comment dated on goalsheet_evaluated_on
 * They are written in the new format only when someone posts on that goal.
 *
 * Visibility for the appraisee:
 *   - before they submit: everything, instantly
 *   - after they submit and until the IPF is released (reviewer approved):
 *     only comments that were posted before their submission (plus their own)
 *   - after the IPF is released: everything
 */

require_once __DIR__ . '/ipf_util.php';

if (!function_exists('gt_parse')) {

    define('GT_EDIT_WINDOW', 300);   // seconds (5 minutes)
    define('GT_MAX_LEN', 1000);      // characters per comment

    $GLOBALS['GT_ROLE_LABELS'] = ['appraisee' => 'Appraisee', 'manager1' => 'Immediate Manager', 'manager' => 'Manager', 'reviewer' => 'Reviewer', 'admin' => 'Admin'];

    /** Decode a cell. Returns the comment list, or null when the cell is old plain text / empty. */
    function gt_parse($cell)
    {
        if ($cell === null || $cell === '') return null;
        $s = ltrim((string)$cell);
        if (strpos($s, '{&quot;') === 0) $s = html_entity_decode($s, ENT_QUOTES, 'UTF-8'); // tolerate an escaped copy
        if ($s === '' || $s[0] !== '{') return null;                                        // old plain text
        $d = json_decode($s, true);
        // any key order / spacing is fine (e.g. if a DB tool re-formats the JSON)
        return (is_array($d) && ($d['v'] ?? null) == 1 && isset($d['c']) && is_array($d['c'])) ? $d['c'] : null;
    }

    function gt_encode(array $comments)
    {
        return json_encode(['v' => 1, 'c' => array_values($comments)], JSON_UNESCAPED_UNICODE);
    }

    function gt_slot_used(array $sheet, $i)
    {
        return trim(html_entity_decode((string)($sheet["parameter_$i"] ?? ''), ENT_QUOTES, 'UTF-8')) !== '';
    }

    function gt_iso($ts)
    {
        return $ts ? date('c', strtotime($ts)) : null;
    }

    /** All comments of a slot (stored thread, or old text shown as dated comments), oldest first. */
    function gt_comments(array $sheet, $i)
    {
        $thread = gt_parse($sheet["appraisee_response_$i"] ?? null);
        if ($thread !== null) {
            usort($thread, fn($a, $b) => strtotime($a['at']) <=> strtotime($b['at']));
            return $thread;
        }
        $out = [];
        $old = trim((string)($sheet["appraisee_response_$i"] ?? ''));
        if ($old !== '') {
            $out[] = ['id' => "legacy-a$i", 'by' => $sheet['appraisee_associatenumber'], 'r' => 'appraisee',
                      'at' => gt_iso($sheet['goalsheet_submitted_on'] ?? null) ?? gt_iso($sheet['goalsheet_created_on'] ?? null) ?? date('c'),
                      'ed' => null, 't' => html_entity_decode($old, ENT_QUOTES, 'UTF-8'), 'legacy' => true];
        }
        $rem = trim((string)($sheet["manager_remarks_$i"] ?? ''));
        if ($rem !== '') {
            $by = !empty($sheet['goalsheet_evaluated_by']) ? $sheet['goalsheet_evaluated_by'] : ($sheet['goalsheet_evaluated1_by'] ?? $sheet['manager_associatenumber']);
            $r  = ($by === ($sheet['manager1_associatenumber'] ?? null) && $by !== $sheet['manager_associatenumber']) ? 'manager1' : 'manager';
            $out[] = ['id' => "legacy-m$i", 'by' => $by, 'r' => $r,
                      'at' => gt_iso($sheet['goalsheet_evaluated_on'] ?? null) ?? gt_iso($sheet['goalsheet_evaluated1_on'] ?? null) ?? date('c'),
                      'ed' => null, 't' => html_entity_decode($rem, ENT_QUOTES, 'UTF-8'), 'legacy' => true, 'legacy_remark' => true];
        }
        usort($out, fn($a, $b) => strtotime($a['at']) <=> strtotime($b['at']));
        return $out;
    }

    /** The viewer's role on this goal sheet (most specific first) or null when not involved. */
    function gt_viewer_role(array $sheet, $user, $siteRole)
    {
        if ($user === $sheet['appraisee_associatenumber']) return 'appraisee';
        if (!empty($sheet['manager1_associatenumber']) && $user === $sheet['manager1_associatenumber']) return 'manager1';
        if ($user === $sheet['manager_associatenumber']) return 'manager';
        if ($user === $sheet['reviewer_associatenumber']) return 'reviewer';
        if ($siteRole === 'Admin') return 'admin';
        return null;
    }

    /** Can this viewer post / edit / delete comments right now? */
    function gt_can_comment(array $sheet, $viewerRole)
    {
        if (!$viewerRole) return false;
        if ($sheet['ipf_process_closed_on'] !== null) return false;
        if (($sheet['reviewer_response_complete'] ?? '') === 'yes') return false;   // IPF released
        switch ($viewerRole) {
            case 'appraisee': return ($sheet['appraisee_response_complete'] ?? '') !== 'yes';
            case 'manager1':  return ($sheet['manager1_evaluation_complete'] ?? '') !== 'yes' && ($sheet['manager_evaluation_complete'] ?? '') !== 'yes';
            case 'manager':   return ($sheet['manager_evaluation_complete'] ?? '') !== 'yes';
            case 'reviewer':  return ($sheet['manager_evaluation_complete'] ?? '') === 'yes';
            case 'admin':     return true;
        }
        return false;
    }

    /** Filter comments by what this viewer may see. */
    function gt_visible(array $sheet, array $comments, $viewerRole, $user)
    {
        if ($viewerRole !== 'appraisee') return $comments;
        $released  = ($sheet['reviewer_response_complete'] ?? '') === 'yes';
        // Until the appraisee shares feedback on the appraisal discussion, keep showing what they saw before the release
        if ($released && isset($GLOBALS['con']) && ipf_feedback_pending($GLOBALS['con'], $sheet, $user)) $released = false;
        $submitted = ($sheet['appraisee_response_complete'] ?? '') === 'yes';
        if ($released) return $comments;
        $cutoff = !empty($sheet['goalsheet_submitted_on']) ? strtotime($sheet['goalsheet_submitted_on']) : null;
        return array_values(array_filter($comments, function ($c) use ($user, $submitted, $cutoff) {
            if ($c['by'] === $user) return true;
            if (!empty($c['legacy_remark'])) return false;          // old manager remarks: as before, only after IPF
            if (!$submitted) return true;
            return $cutoff !== null && strtotime($c['at']) <= $cutoff;
        }));
    }

    /** Profile photo URL (same as the rest of the app: Drive links go through proxy_image.php) */
    function gt_photo_url($photo)
    {
        if (empty($photo)) return null;
        if (!function_exists('processImageUrl') && is_file(__DIR__ . '/../image_functions.php')) include_once __DIR__ . '/../image_functions.php';
        return function_exists('processImageUrl') ? processImageUrl($photo) : $photo;
    }

    /** Photo URL of an associate loaded by gt_names() (null when none) */
    function gt_photo_of($id)
    {
        return $GLOBALS['GT_PHOTOS'][$id] ?? null;
    }

    /** Names for a list of associate numbers (also caches their photos for gt_photo_of) */
    function gt_names($con, array $ids)
    {
        $ids = array_values(array_unique(array_filter($ids)));
        if (!$ids) return [];
        $r = pg_query_params($con, "SELECT associatenumber, fullname, photo FROM rssimyaccount_members WHERE associatenumber = ANY($1::text[])",
            ['{' . implode(',', array_map(fn($v) => '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $v) . '"', $ids)) . '}']);
        $out = [];
        if ($r) while ($row = pg_fetch_assoc($r)) {
            $out[$row['associatenumber']] = $row['fullname'];
            $GLOBALS['GT_PHOTOS'][$row['associatenumber']] = gt_photo_url($row['photo']);
        }
        return $out;
    }

    /**
     * Round avatar: photo when available, otherwise a coloured circle with initials.
     * All styling is inline so it shows regardless of the site's CSS; a broken photo falls back to the initials.
     */
    function gt_avatar_html($id, $name, $size = 46)
    {
        $h = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
        $photo = gt_photo_of($id);
        $style = gt_avatar_style($id) . ";position:relative;display:inline-flex;align-items:center;justify-content:center;flex-shrink:0;"
               . "width:{$size}px;height:{$size}px;border-radius:50%;overflow:hidden;color:#fff;font-weight:600;font-size:" . round($size * 0.36) . "px;";
        $img = $photo ? '<img src="' . $h($photo) . '" alt="" loading="lazy" onerror="this.remove()" style="position:absolute;inset:0;width:100%;height:100%;object-fit:cover;">' : '';
        return '<span class="gt-av" style="' . $style . '">' . $h(gt_initials($name, '?')) . $img . '</span>';
    }

    function gt_initials($name, $fallback = '?')
    {
        $parts = preg_split('/\s+/', trim((string)$name));
        $ini = strtoupper(mb_substr($parts[0] ?? '', 0, 1) . (count($parts) > 1 ? mb_substr(end($parts), 0, 1) : ''));
        return $ini !== '' ? $ini : $fallback;
    }

    /** Comments ready for the browser (everything escaped there via textContent) */
    function gt_client_comments(array $comments, array $names, $user, $canComment)
    {
        global $GT_ROLE_LABELS;
        $now = time();
        return array_map(function ($c) use ($names, $user, $canComment, $now, $GT_ROLE_LABELS) {
            $at = strtotime($c['at']);
            $mine = $c['by'] === $user && empty($c['legacy']);
            $until = $mine && $canComment && ($now - $at) < GT_EDIT_WINDOW ? ($at + GT_EDIT_WINDOW) : null;
            $name = $names[$c['by']] ?? $c['by'];
            return [
                'id'        => $c['id'],
                'by'        => $c['by'],
                'name'      => $name,
                'initials'  => gt_initials($name),
                'photo'     => gt_photo_of($c['by']),
                'role'      => $c['r'],
                'roleLabel' => $GT_ROLE_LABELS[$c['r']] ?? $c['r'],
                'at'        => date('j M Y, g:i A', $at),
                'edited'    => !empty($c['ed']),
                'text'      => $c['t'],
                'mine'      => $mine,
                'until'     => $until,                // unix time until which edit/delete is allowed
                'legacy'    => !empty($c['legacy']),
            ];
        }, $comments);
    }

    /** Everything the page needs for all slots */
    function gt_page_data($con, array $sheet, $viewerRole, $user)
    {
        $slots = [];
        $ids = [$user];
        $raw = [];
        for ($i = 1; $i <= 20; $i++) {
            if (!gt_slot_used($sheet, $i)) continue;
            $raw[$i] = gt_visible($sheet, gt_comments($sheet, $i), $viewerRole, $user);
            foreach ($raw[$i] as $c) $ids[] = $c['by'];
        }
        $names = gt_names($con, $ids);
        $can = gt_can_comment($sheet, $viewerRole);
        foreach ($raw as $i => $list) $slots[$i] = gt_client_comments($list, $names, $user, $can);
        return ['slots' => $slots, 'canComment' => $can, 'names' => $names];
    }

    /** Same status rules as the existing pages */
    function gt_status(array $a)
    {
        $s = '';
        if ($a['appraisee_response_complete'] == "" && $a['manager_evaluation_complete'] == "" && $a['reviewer_response_complete'] == "" && $a['ipf_process_closed_on'] == null) $s = 'Self-assessment';
        elseif ($a['appraisee_response_complete'] == "yes" && $a['manager_evaluation_complete'] == "" && $a['reviewer_response_complete'] == "" && $a['ipf_process_closed_on'] == null) $s = 'Manager assessment in progress';
        elseif ($a['appraisee_response_complete'] == "yes" && $a['manager_evaluation_complete'] == "yes" && $a['reviewer_response_complete'] == "" && $a['ipf_process_closed_on'] == null) $s = 'Reviewer assessment in progress';
        elseif ($a['appraisee_response_complete'] == "yes" && $a['manager_evaluation_complete'] == "yes" && $a['reviewer_response_complete'] == "yes" && $a['ipf_response'] == null) $s = 'IPF released';
        elseif ($a['ipf_response'] == 'accepted') $s = 'IPF Accepted';
        elseif ($a['ipf_response'] == 'rejected') $s = 'IPF Rejected';
        elseif (($a['appraisee_response_complete'] == "" || $a['appraisee_response_complete'] == "yes") && $a['manager_evaluation_complete'] == "" && $a['reviewer_response_complete'] == "" && $a['ipf_process_closed_on'] != null) $s = 'Incomplete';
        $colors = ['IPF Rejected' => 'danger', 'Self-assessment' => 'danger', 'IPF Accepted' => 'success', 'IPF released' => 'success',
                   'Manager assessment in progress' => 'warning', 'Reviewer assessment in progress' => 'primary'];
        return [$s, $colors[$s] ?? 'secondary'];
    }

    /**
     * Where the goal sheet is in the workflow, shown under the appraisee's name.
     * Returns [label, colour]
     */
    function gt_stage(array $a)
    {
        $hasM1 = !empty($a['manager1_associatenumber']);
        if ($a['ipf_process_closed_on'] !== null) {
            return (gt_status($a)[0] === 'Incomplete') ? ['Process Closed (Incomplete)', '#6c757d'] : ['Process Closed', '#4cb56f'];
        }
        if (($a['ipf_response'] ?? '') === 'accepted')        return ['IPF Accepted', '#4cb56f'];
        if (($a['ipf_response'] ?? '') === 'rejected')        return ['IPF Rejected', '#dc3545'];
        if (($a['reviewer_response_complete'] ?? '') === 'yes') return ['IPF Released', '#4cb56f'];
        if (($a['manager_evaluation_complete'] ?? '') === 'yes') return ['Reviewer Assessment in Progress', '#0d6efd'];
        if (($a['appraisee_response_complete'] ?? '') === 'yes') {
            return ($hasM1 && ($a['manager1_evaluation_complete'] ?? '') !== 'yes')
                ? ['Immediate Manager Evaluation in Progress', '#f39c12']
                : ['Manager Evaluation in Progress', '#f39c12'];
        }
        return ['Continuous Feedback', '#f45b5b'];
    }

    /** Name + id for appraisee / manager1 / manager / reviewer */
    function gt_people($con, array $sheet)
    {
        $cols = ['appraisee' => 'appraisee_associatenumber', 'manager1' => 'manager1_associatenumber', 'manager' => 'manager_associatenumber', 'reviewer' => 'reviewer_associatenumber'];
        $names = gt_names($con, array_map(fn($c) => $sheet[$c] ?? null, $cols));
        $out = [];
        foreach ($cols as $k => $c) $out[$k] = [$names[$sheet[$c] ?? ''] ?? '', $sheet[$c] ?? ''];
        return $out;
    }

    /**
     * "Goal Sheet Status" card: each workflow step with who did it (name + associate number) and when.
     * Steps not reached yet are shown greyed out so everyone can see what comes next.
     */
    function gt_render_status_card(array $a, $con = null)
    {
        $con = $con ?? ($GLOBALS['con'] ?? null);
        $h = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
        $hasM1 = !empty($a['manager1_associatenumber']);
        $ipfResp = $a['ipf_response'] ?? null;
        $steps = [
            ['Goal sheet created',              'goalsheet_created_on',    'goalsheet_created_by',    'bi-file-earmark-plus', true],
            ['Self-assessment submitted',       'goalsheet_submitted_on',  'goalsheet_submitted_by',  'bi-send-check',        true],
            ['Immediate manager evaluation',    'goalsheet_evaluated1_on', 'goalsheet_evaluated1_by', 'bi-person-check',      $hasM1 || !empty($a['goalsheet_evaluated1_on'])],
            ['Manager evaluation',              'goalsheet_evaluated_on',  'goalsheet_evaluated_by',  'bi-person-check-fill', true],
            ['Reviewer approved (IPF released)','goalsheet_reviewed_on',   'goalsheet_reviewed_by',   'bi-patch-check',       true],
            [$ipfResp === 'rejected' ? 'IPF rejected by appraisee' : ($ipfResp === 'accepted' ? 'IPF accepted by appraisee' : 'IPF response'),
                                                'ipf_response_on',         'ipf_response_by',         $ipfResp === 'rejected' ? 'bi-x-circle' : 'bi-hand-thumbs-up', true],
            ['Process closed',                  'ipf_process_closed_on',   'ipf_process_closed_by',   'bi-lock',              true],
        ];
        $steps = array_values(array_filter($steps, fn($st) => $st[4]));
        $ids = array_filter(array_map(fn($st) => $a[$st[2]] ?? null, $steps));
        $names = $con ? gt_names($con, $ids) : [];
        echo '<div class="card mt-4"><div class="card-header">Goal Sheet Status</div><ul class="list-group list-group-flush">';
        foreach ($steps as [$label, $onCol, $byCol, $icon]) {
            $on = $a[$onCol] ?? null;
            $by = $a[$byCol] ?? null;
            $done = $on !== null && $on !== '';
            echo '<li class="list-group-item d-flex align-items-center gap-3' . ($done ? '' : ' text-muted') . '" style="' . ($done ? '' : 'opacity:.55') . '">';
            echo '<i class="bi ' . $icon . '" style="font-size:1.3rem;width:1.6rem;color:' . ($done ? '#4cb56f' : '#adb5bd') . '"></i>';
            echo '<div class="flex-grow-1"><div class="fw-semibold">' . $h($label) . '</div>';
            if ($done) {
                echo '<div class="small text-muted">' . $h(date('j M Y, g:i A', strtotime($on))) . '</div>';
            } else {
                echo '<div class="small">Pending</div>';
            }
            echo '</div>';
            if ($done && $by) {
                $name = $names[$by] ?? '';
                echo '<div class="d-flex align-items-center gap-2 text-end">'
                    . '<div><div>' . $h($name !== '' ? $name : $by) . '</div>' . ($name !== '' ? '<div class="small text-muted">' . $h($by) . '</div>' : '') . '</div>'
                    . gt_avatar_html($by, $name !== '' ? $name : $by, 36) . '</div>';
            }
            echo '</li>';
        }
        echo '</ul></div>';
    }

    /**
     * "How it works" guide: workflow with the current step highlighted + what this role needs to do.
     * Rendered once per page by gt_render_workspace(). Opens automatically on a role's first visit.
     */
    function gt_render_guide(array $sheet, $viewerRole)
    {
        $h = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
        $hasM1 = !empty($sheet['manager1_associatenumber']);
        $endDate = $sheet['effective_end_date'] ?? null;
        // Submission window: only mention the opening date while it is still ahead (otherwise it reads like a stale date)
        $opensTs = $endDate ? strtotime($endDate . ' -30 days') : null;
        $opensFuture = $opensTs && $opensTs > strtotime(date('Y-m-d'));
        $opensNote = $opensFuture ? ' (opens ' . date('j M Y', $opensTs) . ')' : '';

        // Workflow steps and which one is current
        $steps = [
            ['created',  'Goal sheet created',           'Admin sets the goals & attributes, their weightage and the approvers.'],
            ['cf',       'Continuous feedback',          'Appraisee and managers discuss each goal through the period using comments.'],
            ['self',     'Self-assessment submitted',    'The appraisee submits the self-assessment' . $opensNote . '. Comments close for the appraisee.'],
        ];
        if ($hasM1) $steps[] = ['m1', 'Immediate manager evaluation', 'Rates every item (0-5) and submits to the manager.'];
        $steps[] = ['m',        'Manager evaluation',            'Reviews/adjusts the ratings and submits to the reviewer.'];
        $steps[] = ['rev',      'Reviewer approval',             'Approves (IPF released) or unlocks it back to the manager.'];
        $steps[] = ['ipf',      'IPF accepted / rejected',       'The appraisee shares feedback on the discussion, then sees ratings, comments and IPF, and responds.'];
        $steps[] = ['closed',   'Process closed',                'Admin closes the process. Nothing can be changed after this.'];
        $a = $sheet;
        if ($a['ipf_process_closed_on'] !== null)                     $cur = 'closed';
        elseif (!empty($a['ipf_response']))                            $cur = 'ipf';
        elseif (($a['reviewer_response_complete'] ?? '') === 'yes')    $cur = 'ipf';
        elseif (($a['manager_evaluation_complete'] ?? '') === 'yes')   $cur = 'rev';
        elseif (($a['appraisee_response_complete'] ?? '') === 'yes')   $cur = ($hasM1 && ($a['manager1_evaluation_complete'] ?? '') !== 'yes') ? 'm1' : 'm';
        else                                                           $cur = 'cf';
        $curIdx = array_search($cur, array_column($steps, 0), true);

        // What this role does on this page
        $roleTitle = ['appraisee' => 'You are the Appraisee', 'manager1' => 'You are the Immediate Manager', 'manager' => 'You are the Manager',
                      'reviewer' => 'You are the Reviewer', 'admin' => 'You are viewing as Admin'][$viewerRole] ?? 'Your role';
        $todo = [
            'appraisee' => [
                'Use the comment box on each goal and attribute to share progress, evidence and questions throughout the period. Your managers see them straight away and can reply.',
                'Check the <strong>Weightage</strong> (1-5) on each card: higher weightage items count more towards your IPF, so give them the most attention.',
                'You can edit or delete your own comment for <strong>5 minutes</strong> after posting. After that it is permanent.',
                'When you are ready, click <strong>SUBMIT EVALUATION</strong> at the bottom' . ($opensFuture ? ' (available from <strong>' . $h(date('j M Y', $opensTs)) . '</strong>)' : '') . '. This sends the goal sheet to your ' . ($hasM1 ? 'immediate manager' : 'manager') . ' for evaluation.',
                'After you submit you cannot add or change comments. Comments your managers post after your submission become visible when the IPF is released.',
                'Made a mistake after submitting? Click <strong>Request unlock</strong> in the bar at the bottom. Your manager can then unlock it so you can edit and resubmit. This can be done <strong>once</strong>, and only before the manager evaluation is completed.',
                'Once the reviewer approves, you will first answer a few quick questions about how your appraisal discussion went. Then you will see your ratings, all comments and the IPF, and can <strong>Accept</strong> or <strong>Reject</strong> the IPF from the bar at the bottom of this page (within 3 days of release).',
            ],
            'manager1' => [
                'You can comment on any goal from the day the goal sheet is created: guide the appraisee through the period, not only at the end.',
                'Ratings open after the appraisee submits the self-assessment. Rate <strong>every</strong> goal and attribute from 0 to 5.',
                'Use <strong>Save ratings</strong> to keep a draft. The live IPF in the overview updates as you rate.',
                'Click <strong>SUBMIT EVALUATION</strong> when done. The goal sheet then goes to the manager, who sees your ratings and can adjust them.',
                'After you submit you cannot add comments or change your ratings. You can edit or delete your own comment within 5 minutes of posting.',
            ],
            'manager' => [
                'You can comment on any goal from the day the goal sheet is created.',
                $hasM1 ? 'Ratings open after the <strong>immediate manager</strong> submits. Their ratings are pre-filled; review and adjust them.'
                       : 'Ratings open after the appraisee submits the self-assessment.',
                'Rate <strong>every</strong> goal and attribute from 0 to 5. Use <strong>Save ratings</strong> for a draft; the live IPF updates as you rate.',
                'Click <strong>SUBMIT EVALUATION</strong> to send the goal sheet to the reviewer. After that you cannot comment or change ratings.',
                'If the appraisee asks for an unlock, a yellow banner appears at the top of the goal sheet. Click <strong>Unlock goal sheet</strong> there to let them edit and resubmit (one time only).',
                'You can edit or delete your own comment within 5 minutes of posting.',
            ],
            'reviewer' => [
                'The goal sheet opens for you after the manager submits the evaluation.',
                'Go through the ratings, weightage and the full conversation on each goal. You can add goal-specific comments with the comment box.',
                'Write your overall feedback in <strong>Reviewer Remarks</strong> at the bottom.',
                'Click <strong>Approved</strong> to release the IPF to the appraisee. This closes all comment threads.',
                'Click <strong>Unlock</strong> to send it back to the manager for changes.',
            ],
            'admin' => [
                'You can view every goal sheet and comment as Admin while the process is open.',
                'On the appraisee page you can submit the self-assessment on the appraisee\'s behalf; on the manager page you can submit as the manager.',
                'To change the immediate manager, manager or reviewer of an open goal sheet, use <strong>Create Goal Sheet &rarr; Change Approvers</strong> (or the person icon in IPF Management).',
                'Close the process from <strong>IPF Management</strong> once the IPF has been responded to.',
            ],
        ][$viewerRole] ?? [];
        ?>
        <div class="modal fade" id="gtGuide" tabindex="-1" aria-labelledby="gtGuideTitle" aria-hidden="true">
            <div class="modal-dialog modal-lg modal-dialog-scrollable">
                <div class="modal-content">
                    <div class="modal-header">
                        <h5 class="modal-title" id="gtGuideTitle"><i class="bi bi-signpost-split"></i> How the appraisal works</h5>
                        <a href="#" role="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close" style="display:inline-block"></a>
                    </div>
                    <div class="modal-body">
                        <h6 class="fw-bold mb-3">Workflow</h6>
                        <ol class="gt-steps">
                            <?php foreach ($steps as $i => [$key, $title, $desc]):
                                $state = $i < $curIdx ? 'done' : ($i === $curIdx ? 'current' : 'todo'); ?>
                                <li class="gt-step <?= $state ?>">
                                    <span class="gt-step-dot"><?= $state === 'done' ? '<i class="bi bi-check-lg"></i>' : $i + 1 ?></span>
                                    <div>
                                        <div class="fw-semibold"><?= $h($title) ?><?= $state === 'current' ? ' <span class="badge bg-danger ms-1">Now</span>' : '' ?></div>
                                        <div class="small text-muted"><?= $h($desc) ?></div>
                                    </div>
                                </li>
                            <?php endforeach; ?>
                        </ol>

                        <?php if ($todo): ?>
                            <h6 class="fw-bold mt-4 mb-2"><?= $h($roleTitle) ?>: what to do on this page</h6>
                            <ul class="gt-todo">
                                <?php foreach ($todo as $t): ?><li><?= $t /* trusted static text */ ?></li><?php endforeach; ?>
                            </ul>
                        <?php endif; ?>

                        <h6 class="fw-bold mt-4 mb-2">Good to know</h6>
                        <div class="row g-3 small">
                            <div class="col-md-6"><div class="gt-tip"><i class="bi bi-chat-dots"></i>
                                <div><strong>Comments</strong><br>Each goal has its own conversation. Before the appraisee submits, everyone on the goal sheet sees new comments instantly. Comments save as soon as you post them, and the page picks up others' comments every minute.</div></div></div>
                            <div class="col-md-6"><div class="gt-tip"><i class="bi bi-pencil-square"></i>
                                <div><strong>5-minute edit window</strong><br>You can edit or delete your own comment for 5 minutes (a countdown is shown). After that it is part of the record.</div></div></div>
                            <div class="col-md-6"><div class="gt-tip"><i class="bi bi-speedometer"></i>
                                <div><strong>Weightage &amp; IPF</strong><br>Ratings are 0-5 for every item. Weightage (1-5) decides how much an item counts: IPF = &Sigma;(rating &times; weight) &divide; &Sigma;(weight). Example: 5 on a weight-2 item and 3 on a weight-5 item gives (10 + 15) &divide; 7 = 3.57.</div></div></div>
                            <div class="col-md-6"><div class="gt-tip"><i class="bi bi-lock"></i>
                                <div><strong>Submitting is final</strong><br>Each person's submit ends their part of the conversation. Use Save (managers) to keep ratings as a draft until you are sure.</div></div></div>
                            <div class="col-md-6"><div class="gt-tip"><i class="bi bi-graph-up-arrow"></i>
                                <div><strong>Feedforward</strong><br>The Feedforward button shows trainings, courses, certifications, posts, appreciations, allocation and LWP for the appraisal period.</div></div></div>
                        </div>
                    </div>
                    <div class="modal-footer justify-content-between">
                        <span class="small text-muted">You can open this guide any time with the <i class="bi bi-question-circle"></i> How it works button.</span>
                        <a href="#" role="button" class="btn btn-primary" data-bs-dismiss="modal">Got it</a>
                    </div>
                </div>
            </div>
        </div>
        <style>
            .gt-steps { list-style: none; padding: 0; margin: 0; }
            .gt-step { display: flex; gap: .8rem; padding: .45rem 0; position: relative; }
            .gt-step:not(:last-child)::after { content: ""; position: absolute; left: 14px; top: 2.2rem; bottom: -.3rem; width: 2px; background: #e3e6ea; }
            .gt-step-dot { width: 30px; height: 30px; border-radius: 50%; display: inline-flex; align-items: center; justify-content: center; flex-shrink: 0; font-size: .85rem; font-weight: 600; background: #e9ecef; color: #6c757d; position: relative; z-index: 1; }
            .gt-step.done .gt-step-dot { background: #4cb56f; color: #fff; }
            .gt-step.current .gt-step-dot { background: #f45b5b; color: #fff; box-shadow: 0 0 0 4px rgba(244, 91, 91, .2); }
            .gt-step.todo { opacity: .7; }
            .gt-todo li { margin-bottom: .4rem; }
            .gt-tip { display: flex; gap: .6rem; border: 1px solid #e3e6ea; border-radius: 8px; padding: .7rem .8rem; height: 100%; }
            .gt-tip > i { color: #f45b5b; font-size: 1.2rem; }
            .gt-guide-btn { pointer-events: auto !important; opacity: 1 !important; }
        </style>
        <script>
            (function() {
                const m = document.getElementById('gtGuide');
                if (!m) return;
                if (m.parentElement !== document.body) document.body.appendChild(m);   // never inside a form / disabled fieldset
                // First visit for this role on this browser: open the guide once
                const key = 'gtGuideSeen_<?= $h($viewerRole ?: 'none') ?>';
                let seen = true;
                try { seen = localStorage.getItem(key) === '1'; } catch (e) {}
                if (!seen) {
                    window.addEventListener('load', () => {
                        if (window.bootstrap && bootstrap.Modal) bootstrap.Modal.getOrCreateInstance(m).show();
                    });
                }
                m.addEventListener('hidden.bs.modal', () => { try { localStorage.setItem(key, '1'); } catch (e) {} });
            })();
        </script>
        <?php
    }

    function gt_avatar_style($id)
    {
        $h = (int)round(hexdec(substr(md5((string)$id), 0, 2)) / 255 * 360); // whole number (PHP 8.1+ warns on float %)
        return sprintf('background:linear-gradient(135deg,hsl(%d,65%%,45%%),hsl(%d,70%%,55%%))', $h, ($h + 40) % 360);
    }

    /**
     * Renders the overview card + Goals/Attributes tabs with one card per item.
     * Must be placed INSIDE the page's form when ratings are editable (rating selects are posted).
     *
     * $opts:
     *   rating    => 'edit' | 'show' | 'hidden'
     *   ratingDisabled => bool  (edit mode only)
     *   ipf       => string shown in the overview ('' to hide)
     *   status    => [label, bootstrapColor]
     *   people    => ['appraisee'=>[name,id], 'manager1'=>…, 'manager'=>…, 'reviewer'=>…]
     *   notice    => optional info text above the tabs
     *   api       => comment API url
     */
    function gt_render_workspace($con, array $sheet, $viewerRole, $user, array $opts)
    {
        $h = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
        $data = gt_page_data($con, $sheet, $viewerRole, $user);
        $people = $opts['people'] ?? [];
        $rating = $opts['rating'] ?? 'hidden';
        $count = ['goal' => 0, 'attr' => 0, 'goalC' => 0, 'attrC' => 0];
        foreach ($data['slots'] as $i => $list) {
            $k = $i <= 10 ? 'goal' : 'attr';
            $count[$k]++;
            $count[$k . 'C'] += count($list);
        }
        gt_names($con, array_filter([$sheet['appraisee_associatenumber'], $sheet['manager1_associatenumber'] ?? null, $sheet['manager_associatenumber'], $sheet['reviewer_associatenumber'], $sheet['goalsheet_created_by'] ?? null])); // loads photos
        $createdBy = $data['names'][$sheet['goalsheet_created_by'] ?? ''] ?? ($sheet['goalsheet_created_by'] ?? '');
        if (!isset($data['names'][$sheet['goalsheet_created_by'] ?? '']) && !empty($sheet['goalsheet_created_by'])) {
            $n = gt_names($con, [$sheet['goalsheet_created_by']]);
            $createdBy = $n[$sheet['goalsheet_created_by']] ?? $sheet['goalsheet_created_by'];
        }
        $fmtD = fn($d) => $d ? date('M j, Y', strtotime($d)) : '-';
        [$statusLabel, $statusColor] = $opts['status'] ?? ['', 'secondary'];
        ?>
        <div class="gt-wrap">
            <!-- ===== Overview ===== -->
            <div class="gt-card gt-overview mb-4">
                <div class="gt-ov-head">
                    <div class="d-flex gap-3 align-items-center">
                        <?= gt_avatar_html($sheet['appraisee_associatenumber'], $people['appraisee'][0] ?? '', 56) ?>
                        <div>
                            <div class="gt-muted small"><span class="text-uppercase">Goal sheet</span> <?= $h($sheet['goalsheetid']) ?></div>
                            <div class="gt-ov-title"><?= $h(($people['appraisee'][0] ?? '') . ' (' . $sheet['appraisee_associatenumber'] . ')') ?></div>
                            <?php [$stage, $stageColor] = gt_stage($sheet); ?>
                            <div class="gt-cf" style="color:<?= $h($stageColor) ?>"><i class="bi bi-record-circle"></i> <?= $h($stage) ?></div>
                        </div>
                    </div>
                    <div class="text-end d-flex flex-wrap gap-2 justify-content-end align-items-start">
                        <a href="#" role="button" class="btn btn-sm btn-outline-secondary gt-guide-btn" data-bs-toggle="modal" data-bs-target="#gtGuide"><i class="bi bi-question-circle"></i> How it works</a>
                        <?php if (!empty($opts['feedforward'])) echo $opts['feedforward']; ?>
                    </div>
                </div>
                <div class="gt-ov-body">
                    <div class="row g-3 mb-3">
                        <div class="col-6 col-lg-3"><div class="gt-muted">Appraisal Type</div><div><?= $h($sheet['appraisaltype'] . ' ' . $sheet['appraisalyear']) ?></div></div>
                        <div class="col-6 col-lg-3"><div class="gt-muted">Effective Start Date</div><div><?= $h($fmtD($sheet['effective_start_date'])) ?></div></div>
                        <div class="col-6 col-lg-3"><div class="gt-muted">Effective End Date</div><div><?= $h($fmtD($sheet['effective_end_date'])) ?></div></div>
                        <div class="col-6 col-lg-3"><div class="gt-muted">Role</div><div><?= $h($sheet['role']) ?></div></div>
                    </div>
                    <div class="row g-3 mb-3">
                        <?php foreach (['manager1' => 'Immediate Manager', 'manager' => 'Manager', 'reviewer' => 'Reviewer'] as $k => $label):
                            if (empty($people[$k][1])) continue; ?>
                            <div class="col-md-4 d-flex align-items-center gap-2">
                                <?= gt_avatar_html($people[$k][1], $people[$k][0], 46) ?>
                                <div><div class="gt-muted small"><?= $label ?></div><div class="fw-semibold"><?= $h($people[$k][0]) ?></div><div class="gt-muted small"><?= $h($people[$k][1]) ?></div></div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                    <div class="d-flex flex-wrap gap-3 align-items-stretch">
                        <a href="#" class="gt-tile" data-gt-tab="goals"><i class="bi bi-flag"></i>
                            <div><div class="gt-tile-n"><?= $count['goal'] ?></div><div>Goal(s)</div><div class="gt-muted small"><i class="bi bi-chat-left-text"></i> <span id="gt-count-goal"><?= $count['goalC'] ?></span> Comments</div></div></a>
                        <a href="#" class="gt-tile" data-gt-tab="attrs"><i class="bi bi-person-badge"></i>
                            <div><div class="gt-tile-n"><?= $count['attr'] ?></div><div>Attribute(s)</div><div class="gt-muted small"><i class="bi bi-chat-left-text"></i> <span id="gt-count-attr"><?= $count['attrC'] ?></span> Comments</div></div></a>
                        <?php if (($opts['ipf'] ?? '') !== ''): ?>
                            <div class="gt-tile gt-tile-static"><i class="bi bi-speedometer2"></i>
                                <div><div class="gt-tile-n"><?= $h($opts['ipf']) ?></div><div>IPF</div><div class="gt-muted small" id="rating-average"></div></div></div>
                        <?php elseif ($rating === 'edit'): ?>
                            <div class="gt-tile gt-tile-static"><i class="bi bi-speedometer2"></i>
                                <div><div class="gt-tile-n">&ndash;</div><div>IPF</div><div class="gt-muted small" id="rating-average"></div></div></div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>

            <?php if (!empty($opts['notice'])): ?><div class="alert alert-info small"><i class="bi bi-info-circle"></i> <?= $h($opts['notice']) ?></div><?php endif; ?>

            <!-- ===== Tabs ===== -->
            <div class="gt-tabs mb-3">
                <a href="#" class="gt-tab active" data-gt-tab="goals">GOAL(S)</a>
                <a href="#" class="gt-tab" data-gt-tab="attrs">ATTRIBUTE(S)</a>
            </div>
            <p class="gt-muted small mb-3">Rating Scale: 5- Very Satisfied, 4- Satisfied, 3- Neutral, 2- Unsatisfied, 1- Very Unsatisfied &middot;
                <strong>Weightage</strong> (1&ndash;5) shows how much each item counts: IPF = &Sigma;(rating &times; weight) &divide; &Sigma;(weight).</p>

            <?php foreach (['goals' => [1, 10, 'Scoping & planning (Operational efficiency, Individual contribution, Gearing up for future, Student centricity, Audits & Compliance)'],
                            'attrs' => [11, 20, 'Attributes are competencies essential for performing a role.']] as $pane => [$from, $to, $intro]): ?>
                <div class="gt-pane <?= $pane === 'goals' ? '' : 'd-none' ?>" data-gt-pane="<?= $pane ?>">
                    <p class="gt-muted small"><?= $h($intro) ?></p>
                    <?php $any = false;
                    for ($i = $from; $i <= $to; $i++):
                        if (!gt_slot_used($sheet, $i)) continue;
                        $any = true;
                        $w = function_exists('ipf_weight') ? ipf_weight($sheet["max_rating_$i"] ?? null) : (int)($sheet["max_rating_$i"] ?? 1); ?>
                        <div class="gt-card gt-item mb-3" id="gt-item-<?= $i ?>">
                            <div class="d-flex justify-content-between gap-3">
                                <div>
                                    <div class="gt-param"><?= $sheet["parameter_$i"] /* stored HTML-escaped */ ?></div>
                                    <div class="gt-expect"><?= nl2br($sheet["expectation_$i"] ?? '') ?></div>
                                    <div class="gt-note"><i class="bi bi-info-circle"></i> <?= $i <= 10 ? 'Goal' : 'Attribute' ?> set by manager/reviewer cannot be modified</div>
                                </div>
                                <a href="#" class="gt-toggle" title="Collapse / expand"><i class="bi bi-chevron-up"></i></a>
                            </div>
                            <div class="gt-metrics">
                                <div class="gt-metric"><i class="bi bi-speedometer"></i><div><div class="gt-muted small">WEIGHTAGE</div><div class="gt-metric-v"><?= $w ?>/5</div></div></div>
                                <div class="gt-metric">
                                    <?= gt_avatar_html($sheet['goalsheet_created_by'] ?? '', $createdBy, 38) ?>
                                    <div><div class="gt-muted small">SET BY</div><div><?= $h($createdBy ?: '-') ?></div></div>
                                </div>
                                <div class="gt-metric">
                                    <i class="bi bi-star"></i>
                                    <div><div class="gt-muted small">RATING</div>
                                        <?php if ($rating === 'edit'): $cur = $sheet["rating_obtained_$i"]; ?>
                                            <select name="rating_obtained_<?= $i ?>" id="rating_obtained_<?= $i ?>" class="form-select form-select-sm rating-select" data-weight="<?= $w ?>" <?= !empty($opts['ratingDisabled']) ? 'disabled' : '' ?>>
                                                <option value="" <?= ($cur === null || $cur === '') ? 'selected' : '' ?> disabled>Select</option>
                                                <?php for ($r = 0; $r <= 5; $r++): ?><option value="<?= $r ?>" <?= ($cur !== null && $cur !== '' && (int)$cur === $r) ? 'selected' : '' ?>><?= $r ?></option><?php endfor; ?>
                                            </select>
                                        <?php elseif ($rating === 'show'): ?>
                                            <div class="gt-metric-v"><?= ($sheet["rating_obtained_$i"] !== null && $sheet["rating_obtained_$i"] !== '') ? (int)$sheet["rating_obtained_$i"] . '/5' : '-' ?></div>
                                        <?php else: ?>
                                            <div class="gt-muted small">Shown after IPF release</div>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            </div>
                            <div class="gt-body">
                                <div class="gt-thread" data-slot="<?= $i ?>"></div>
                                <?php if ($data['canComment']): ?>
                                    <div class="gt-composer" data-slot="<?= $i ?>">
                                        <textarea class="form-control" rows="2" maxlength="<?= GT_MAX_LEN ?>" placeholder="Type here to start a conversation..."></textarea>
                                        <div class="d-flex justify-content-between align-items-center mt-1">
                                            <span class="gt-muted small gt-counter">0/<?= GT_MAX_LEN ?></span>
                                            <a href="#" role="button" class="btn btn-sm gt-send"><i class="bi bi-send-fill"></i> Post</a>
                                        </div>
                                    </div>
                                <?php endif; ?>
                            </div>
                        </div>
                    <?php endfor; ?>
                    <?php if (!$any): ?><div class="gt-muted">No <?= $pane === 'goals' ? 'goals' : 'attributes' ?> on this goal sheet.</div><?php endif; ?>
                </div>
            <?php endforeach; ?>
        </div>

        <?php gt_render_guide($sheet, $viewerRole); ?>
        <style>
            .gt-wrap { --gt-red: #f45b5b; }
            .gt-card { background: #fff; border: 1px solid #e3e6ea; border-radius: 8px; box-shadow: 0 1px 3px rgba(0,0,0,.04); }
            .gt-muted { color: #6c757d; }
            .gt-overview .gt-ov-head { display: flex; justify-content: space-between; gap: 1rem; padding: 1.25rem 1.5rem; border-bottom: 1px solid #e3e6ea; background: #fafbfc; border-radius: 8px 8px 0 0; }
            .gt-ov-title { font-size: 1.35rem; font-weight: 600; }
            .gt-cf { color: var(--gt-red); font-weight: 600; margin-top: .25rem; }
            .gt-ov-body { padding: 1.25rem 1.5rem; }
            .gt-avatar { width: 46px; height: 46px; border-radius: 50%; color: #fff; display: inline-flex; align-items: center; justify-content: center; font-weight: 600; flex-shrink: 0; }
            .gt-avatar-sm { width: 38px; height: 38px; font-size: .85rem; }
            .gt-tile { display: flex; gap: .9rem; align-items: center; border: 1px solid #dfe3e8; border-radius: 6px; padding: .9rem 1.2rem; min-width: 190px; color: inherit; text-decoration: none; }
            a.gt-tile:hover { border-color: var(--gt-red); color: inherit; }
            .gt-tile > i { font-size: 1.6rem; color: var(--gt-red); border: 2px solid var(--gt-red); border-radius: 50%; width: 44px; height: 44px; display: inline-flex; align-items: center; justify-content: center; }
            .gt-tile-n { font-size: 1.5rem; font-weight: 600; line-height: 1.1; }
            .gt-tabs { display: flex; gap: 2.5rem; justify-content: center; border-bottom: 1px solid #e3e6ea; }
            .gt-tab { padding: .6rem .25rem; color: #9aa0a6; text-decoration: none; letter-spacing: .15em; font-weight: 500; border-bottom: 3px solid transparent; }
            .gt-tab.active { color: #212529; border-bottom-color: var(--gt-red); }
            .gt-item { padding: 1.25rem 1.5rem; }
            .gt-param { font-weight: 600; font-size: 1.05rem; }
            .gt-expect { margin-top: .2rem; }
            .gt-note { font-size: .82rem; font-style: italic; color: #3b5bdb; margin-top: .35rem; }
            .gt-toggle { color: #212529; font-size: 1.1rem; border: 1.5px solid #212529; border-radius: 50%; width: 32px; height: 32px; display: inline-flex; align-items: center; justify-content: center; flex-shrink: 0; }
            .gt-item.collapsed .gt-body { display: none; }
            .gt-item.collapsed .gt-toggle i { transform: rotate(180deg); }
            .gt-metrics { display: flex; flex-wrap: wrap; gap: 1rem 3rem; padding: 1rem 0; border-bottom: 1px solid #eef0f2; margin-bottom: .75rem; }
            .gt-metric { display: flex; gap: .6rem; align-items: center; min-width: 180px; }
            .gt-metric > i { font-size: 1.6rem; color: var(--gt-red); }
            .gt-metric-v { font-size: 1.15rem; font-weight: 600; }
            .gt-metric select { min-width: 100px; }
            /* Chat-style thread: own comments on the right, everyone else on the left */
            /* no overscroll-behavior: contain here; it trapped the mouse wheel over short or locked threads, so the page would not scroll */
            .gt-thread { background: #f4f6fa; border-radius: 10px; padding: .75rem; max-height: 420px; overflow-y: auto; }
            .gt-thread:has(.gt-empty) { background: transparent; padding: 0; }
            .gt-day { text-align: center; margin: .25rem 0 .6rem; }
            .gt-day span { background: #e3e8f0; color: #5f6b7a; font-size: .72rem; padding: .1rem .65rem; border-radius: 10px; }
            .gt-comment { display: flex; gap: .5rem; align-items: flex-end; margin-bottom: .6rem; }
            .gt-comment.mine { justify-content: flex-end; }
            .gt-bubble { max-width: 75%; padding: .45rem .7rem .3rem; border-radius: 12px; box-shadow: 0 1px 1px rgba(0,0,0,.06); min-width: 0; }
            .gt-comment.theirs .gt-bubble { background: #fff; border-top-left-radius: 3px; }
            .gt-comment.mine .gt-bubble { background: #fde8e8; border-top-right-radius: 3px; }
            .gt-comment.gt-editing .gt-bubble { width: min(100%, 520px); max-width: 100%; }
            .gt-comment .gt-c-head { font-size: .8rem; font-weight: 700; margin-bottom: .05rem; }
            .gt-comment .gt-c-head .gt-role { font-weight: 400; margin-left: .3rem; }
            .gt-comment .gt-c-text { white-space: pre-wrap; word-break: break-word; font-size: .92rem; }
            .gt-comment .gt-c-foot { display: flex; justify-content: flex-end; align-items: baseline; gap: .6rem; flex-wrap: wrap; margin-top: .1rem; }
            .gt-comment .gt-c-meta { font-size: .68rem; color: #8a929a; }
            .gt-comment .gt-c-actions { font-size: .72rem; }
            .gt-comment .gt-c-actions:empty { display: none; }
            .gt-comment .gt-c-actions a { margin: 0 0 0 .5rem; font-size: .72rem; }
            .gt-comment .gt-c-actions .gt-left { font-size: .68rem; }
            .gt-role { font-size: .7rem; border: 1px solid #ced4da; border-radius: 10px; padding: 0 .4rem; color: #495057; }
            .gt-c-actions a { font-size: .78rem; margin-right: .6rem; }
            .gt-empty { color: #adb5bd; font-size: .9rem; padding: .4rem 0 .8rem; }
            .gt-composer textarea { border-radius: 8px; resize: vertical; }
            .gt-send { background: var(--gt-red); color: #fff; border-color: transparent; --bs-btn-color: #fff; --bs-btn-bg: var(--gt-red); --bs-btn-border-color: transparent; --bs-btn-hover-color: #fff; --bs-btn-hover-bg: var(--gt-red); --bs-btn-hover-border-color: transparent; --bs-btn-active-color: #fff; --bs-btn-active-bg: var(--gt-red); --bs-btn-active-border-color: transparent; --bs-btn-disabled-color: #fff; --bs-btn-disabled-bg: var(--gt-red); --bs-btn-disabled-border-color: transparent; } /* same look on Bootstrap 5.1 and 5.2 */
            .gt-send:hover { color: #fff; filter: brightness(.95); }
            .gt-send.disabled { opacity: .75; pointer-events: none; }
            /* Rephrase helper (assets_new/js/text-refiner.js): restyled for the goal sheet pages only. "body" outranks the script's own styles. */
            body .refiner-container textarea { padding-bottom: 2.4rem; }
            body .refiner-icon { width: auto; height: 28px; padding: 0 .7rem; gap: .3rem; right: 10px; bottom: 9px; border-radius: 999px; font-size: 0;
                background: linear-gradient(135deg, #fff4f4, #f6efff); border: 1px solid #f2c6d0; color: #c2416b; box-shadow: 0 1px 2px rgba(0,0,0,.06); transition: all .15s; }
            body .refiner-icon::before { content: "\f589"; font-family: "bootstrap-icons"; font-size: .85rem; line-height: 1; }
            body .refiner-icon::after { content: "Rephrase"; font-size: .78rem; font-weight: 600; letter-spacing: .01em; }
            body .refiner-icon:hover { background: linear-gradient(135deg, #ffe6e6, #efe3ff); border-color: #e8a3b4; transform: translateY(-1px); box-shadow: 0 2px 6px rgba(194,65,107,.18); }
            body .refiner-options { bottom: 44px; right: 6px; min-width: 190px; padding: .35rem; border: 1px solid #eceef1; border-radius: 10px; box-shadow: 0 8px 24px rgba(0,0,0,.12); }
            body .refiner-options::before { content: "Rephrase as"; display: block; padding: .3rem .6rem .35rem; font-size: .72rem; text-transform: uppercase; letter-spacing: .06em; color: #8a929a; }
            body .refiner-option { display: flex; align-items: center; gap: .55rem; margin: 0; padding: .5rem .6rem; border-radius: 7px; font-size: .9rem; color: #343a40; }
            body .refiner-option:hover { background: #fff1f3; color: #c2416b; }
            body .refiner-option.professional::before, body .refiner-option.friendly::before { font-family: "bootstrap-icons"; font-size: 1rem; color: #c2416b; }
            body .refiner-option.professional::before { content: "\f1cc"; }
            body .refiner-option.friendly::before { content: "\f327"; }
            /* While the AI is working */
            body textarea.refining { background: linear-gradient(90deg, #fff, #fdf2f5, #fff); background-size: 200% 100%; animation: gtShimmer 1.2s linear infinite; opacity: 1; }
            body textarea.refining + .refiner-icon { pointer-events: none; }
            body textarea.refining + .refiner-icon::before { content: "\f130"; display: inline-block; animation: gtSpin .8s linear infinite; }
            body textarea.refining + .refiner-icon::after { content: "Rephrasing..."; }
            @keyframes gtShimmer { from { background-position: 200% 0; } to { background-position: -200% 0; } }
            @keyframes gtSpin { to { transform: rotate(360deg); } }
            .gt-c-actions a.disabled { pointer-events: none; color: #6c757d; text-decoration: none; }
            .gt-composer textarea[readonly] { background: #f8f9fa; }
        </style>

        <script>
            (function() {
                const CFG = {
                    api: <?= json_encode($opts['api'] ?? 'goalsheet_comment_api.php') ?>,
                    goalsheetid: <?= json_encode($sheet['goalsheetid']) ?>,
                    canComment: <?= $data['canComment'] ? 'true' : 'false' ?>,
                    me: <?= json_encode((string)$user) ?>,
                    serverNow: <?= time() ?>,
                    maxLen: <?= GT_MAX_LEN ?>
                };
                const SLOTS = <?= json_encode((object)$data['slots'], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
                const skew = CFG.serverNow - Math.floor(Date.now() / 1000);   // server - client seconds
                const now = () => Math.floor(Date.now() / 1000) + skew;
                const avatarStyle = id => {
                    let hsh = 0; for (const ch of String(id)) hsh = (hsh * 31 + ch.charCodeAt(0)) >>> 0;
                    const h = hsh % 360; return `background:linear-gradient(135deg,hsl(${h},65%,45%),hsl(${(h + 40) % 360},70%,55%))`;
                };
                const el = (tag, attrs = {}, kids = []) => {
                    const n = document.createElement(tag);
                    for (const [k, v] of Object.entries(attrs)) {
                        if (k === 'text') n.textContent = v; else if (k === 'class') n.className = v; else n.setAttribute(k, v);
                    }
                    [].concat(kids).forEach(c => c && n.appendChild(typeof c === 'string' ? document.createTextNode(c) : c));
                    return n;
                };
                const fmtLeft = s => `${Math.floor(s / 60)}:${String(s % 60).padStart(2, '0')}`;
                // Busy state for a button/link: spinner + text, not clickable; returns a function that restores it
                function busy(btn, text) {
                    const html = btn.innerHTML;
                    btn.classList.add('disabled');
                    btn.setAttribute('aria-disabled', 'true');
                    btn.innerHTML = `<span class="spinner-border spinner-border-sm me-1" role="status" aria-hidden="true"></span>${text}`;
                    return () => { btn.innerHTML = html; btn.classList.remove('disabled'); btn.removeAttribute('aria-disabled'); };
                }
                const nameColor = id => {
                    let hsh = 0; for (const ch of String(id)) hsh = (hsh * 31 + ch.charCodeAt(0)) >>> 0;
                    return `color:hsl(${hsh % 360},60%,38%)`;
                };
                // Photo when available, coloured initials otherwise (inline styles, falls back if the photo fails)
                function avatar(c) {
                    const a = el('span', { class: 'gt-av', style: avatarStyle(c.by) + ';position:relative;display:inline-flex;align-items:center;justify-content:center;flex-shrink:0;width:38px;height:38px;border-radius:50%;overflow:hidden;color:#fff;font-weight:600;font-size:14px;', text: c.initials });
                    if (c.photo) {
                        const img = el('img', { src: c.photo, alt: '', loading: 'lazy', style: 'position:absolute;inset:0;width:100%;height:100%;object-fit:cover;' });
                        img.addEventListener('error', () => img.remove());
                        a.appendChild(img);
                    }
                    return a;
                }

                function updateCounts() {
                    let g = 0, a = 0;
                    Object.entries(SLOTS).forEach(([slot, list]) => { if (+slot <= 10) g += list.length; else a += list.length; });
                    const cg = document.getElementById('gt-count-goal'), ca = document.getElementById('gt-count-attr');
                    if (cg) cg.textContent = g;
                    if (ca) ca.textContent = a;
                }

                function render(slot) {
                    const box = document.querySelector(`.gt-thread[data-slot="${slot}"]`);
                    if (!box) return;
                    // stay at the newest comment unless the reader has scrolled up to read older ones
                    const first = !box.dataset.shown;
                    const atBottom = first || box.dataset.stick === '1' || box.scrollHeight - box.scrollTop - box.clientHeight < 40;
                    const keepTop = box.scrollTop;
                    box.innerHTML = '';
                    const list = SLOTS[slot] || [];
                    if (!list.length) box.appendChild(el('div', { class: 'gt-empty', text: CFG.canComment ? 'No comments yet. Start the conversation below.' : 'No comments.' }));
                    let lastDay = '';
                    list.forEach(c => {
                        const mine = c.by === CFG.me;
                        const [day, time] = String(c.at).split(', ');
                        if (day !== lastDay) { box.appendChild(el('div', { class: 'gt-day' }, [el('span', { text: day })])); lastDay = day; }
                        const actions = el('div', { class: 'gt-c-actions', 'data-until': c.until || '' });
                        if (c.until && CFG.canComment) {
                            const edit = el('a', { href: '#', role: 'button', text: 'Edit' });
                            const del = el('a', { href: '#', role: 'button', class: 'link-danger', text: 'Delete' });
                            const left = el('span', { class: 'gt-muted small gt-left' });
                            edit.addEventListener('click', e => { e.preventDefault(); startEdit(slot, c); });
                            del.addEventListener('click', e => { e.preventDefault(); remove(slot, c, del); });
                            actions.append(left, edit, del);
                        }
                        const meta = (time || '') + (c.edited ? ' · edited' : '') + (c.legacy ? ' · from the earlier form' : '');
                        const bubble = el('div', { class: 'gt-bubble' }, [
                            mine ? null : el('div', { class: 'gt-c-head' }, [
                                el('span', { style: nameColor(c.by), text: c.name, title: c.by }),
                                el('span', { class: 'gt-role', text: c.roleLabel })
                            ]),
                            el('div', { class: 'gt-c-text', text: c.text }),
                            el('div', { class: 'gt-c-foot' }, [actions, el('span', { class: 'gt-c-meta', text: meta })])
                        ]);
                        box.appendChild(el('div', { class: 'gt-comment ' + (mine ? 'mine' : 'theirs'), id: `gt-c-${c.id}` }, mine ? [bubble] : [avatar(c), bubble]));
                    });
                    box.dataset.shown = '1';
                    box.dataset.stick = '';
                    box.scrollTop = atBottom ? box.scrollHeight : keepTop;
                    tick();
                }

                function tick() {
                    document.querySelectorAll('.gt-c-actions[data-until]').forEach(a => {
                        const until = +a.dataset.until;
                        if (!until) return;
                        const left = until - now();
                        if (left <= 0) { a.innerHTML = ''; a.dataset.until = ''; return; }
                        const span = a.querySelector('.gt-left');
                        if (span) span.textContent = `(editable for ${fmtLeft(left)})`;
                    });
                }
                setInterval(tick, 1000);

                async function call(action, payload) {
                    const fd = new FormData();
                    fd.append('action', action);
                    fd.append('goalsheetid', CFG.goalsheetid);
                    Object.entries(payload).forEach(([k, v]) => fd.append(k, v));
                    const res = await fetch(CFG.api, { method: 'POST', body: fd, credentials: 'same-origin', headers: { 'X-Requested-With': 'fetch' } });
                    let data;
                    try { data = await res.json(); } catch (e) { throw new Error('Unexpected response from server.'); }
                    if (!data.success) throw new Error(data.message || 'Request failed.');
                    if (data.comments) { SLOTS[payload.slot] = data.comments; render(payload.slot); updateCounts(); }
                    return data;
                }

                function startEdit(slot, c) {
                    const node = document.getElementById(`gt-c-${c.id}`);
                    const textBox = node.querySelector('.gt-c-text');
                    const ta = el('textarea', { class: 'form-control form-control-sm', rows: 2, maxlength: CFG.maxLen });
                    ta.value = c.text;
                    const save = el('a', { href: '#', role: 'button', class: 'btn btn-sm gt-send me-2', text: 'Save' });
                    const cancel = el('a', { href: '#', role: 'button', class: 'btn btn-sm btn-outline-secondary', text: 'Cancel' });
                    const wrap = el('div', { class: 'mt-1' }, [ta, el('div', { class: 'mt-1' }, [save, cancel])]);
                    textBox.replaceWith(wrap);
                    node.classList.add('gt-editing');
                    node.querySelector('.gt-c-actions').style.display = 'none';
                    ta.focus();
                    cancel.addEventListener('click', e => { e.preventDefault(); render(slot); });
                    save.addEventListener('click', async e => {
                        e.preventDefault();
                        if (save.classList.contains('disabled')) return;
                        const t = ta.value.trim();
                        if (!t) return alert('A comment cannot be empty. Use Delete to remove it.');
                        const done = busy(save, 'Saving...');
                        ta.readOnly = true;
                        cancel.classList.add('disabled');
                        try { await call('edit', { slot, id: c.id, text: t }); }   // re-renders the thread on success
                        catch (err) { done(); ta.readOnly = false; cancel.classList.remove('disabled'); alert(err.message); }
                    });
                }

                async function remove(slot, c, link) {
                    if (link && link.classList.contains('disabled')) return;
                    if (!confirm('Delete this comment?')) return;
                    const node = document.getElementById(`gt-c-${c.id}`);
                    const done = link ? busy(link, 'Deleting...') : () => {};
                    if (node) {
                        node.style.opacity = '.55';
                        node.querySelectorAll('.gt-c-actions a').forEach(a => { if (a !== link) a.classList.add('disabled'); });
                    }
                    try { await call('delete', { slot, id: c.id }); }   // re-renders the thread on success
                    catch (err) {
                        done();
                        if (node) { node.style.opacity = ''; node.querySelectorAll('.gt-c-actions a').forEach(a => a.classList.remove('disabled')); }
                        alert(err.message);
                    }
                }

                document.querySelectorAll('.gt-composer').forEach(comp => {
                    const slot = comp.dataset.slot;
                    const ta = comp.querySelector('textarea'), counter = comp.querySelector('.gt-counter'), send = comp.querySelector('.gt-send');
                    const recount = () => counter.textContent = `${ta.value.length}/${CFG.maxLen}`;
                    ta.addEventListener('input', recount);
                    // The site's rephrase helper (text-refiner.js) sets the value directly; recount when it finishes
                    new MutationObserver(() => { if (!ta.classList.contains('refining')) recount(); }).observe(ta, { attributes: true, attributeFilter: ['class'] });
                    ta.addEventListener('keydown', e => { if (e.key === 'Enter' && (e.ctrlKey || e.metaKey)) { e.preventDefault(); send.click(); } });
                    send.addEventListener('click', async e => {
                        e.preventDefault();
                        if (send.classList.contains('disabled')) return;
                        const t = ta.value.trim();
                        if (!t) return ta.focus();
                        const done = busy(send, 'Posting...');
                        ta.readOnly = true;
                        const th = document.querySelector(`.gt-thread[data-slot="${slot}"]`);
                        if (th) th.dataset.stick = '1';   // show your new comment
                        try { await call('add', { slot, text: t }); ta.value = ''; counter.textContent = `0/${CFG.maxLen}`; }
                        catch (err) { alert(err.message); }
                        finally { done(); ta.readOnly = false; }
                    });
                });

                // Tabs + collapse
                function showTab(tab) {
                    document.querySelectorAll('.gt-tab').forEach(t => t.classList.toggle('active', t.dataset.gtTab === tab));
                    document.querySelectorAll('.gt-pane').forEach(p => p.classList.toggle('d-none', p.dataset.gtPane !== tab));
                }
                document.querySelectorAll('[data-gt-tab]').forEach(a => a.addEventListener('click', e => {
                    e.preventDefault(); showTab(a.dataset.gtTab);
                    if (a.classList.contains('gt-tile')) document.querySelector('.gt-tabs').scrollIntoView({ behavior: 'smooth' });
                }));
                document.querySelectorAll('.gt-toggle').forEach(t => t.addEventListener('click', e => { e.preventDefault(); t.closest('.gt-item').classList.toggle('collapsed'); }));

                // Pick up new comments from others every 60 seconds (only while the tab is visible and nothing is being typed)
                setInterval(async () => {
                    if (document.hidden) return;
                    if ([...document.querySelectorAll('.gt-wrap textarea')].some(t => t.value.trim() !== '')) return;
                    try {
                        const fd = new FormData(); fd.append('action', 'list'); fd.append('goalsheetid', CFG.goalsheetid);
                        const res = await fetch(CFG.api, { method: 'POST', body: fd, credentials: 'same-origin', headers: { 'X-Requested-With': 'fetch' } });
                        const data = await res.json();
                        if (data.success && data.slots) {
                            Object.keys(data.slots).forEach(s => { SLOTS[s] = data.slots[s]; render(s); });
                            updateCounts();
                        }
                    } catch (e) { /* ignore, try again next minute */ }
                }, 60000);

                Object.keys(SLOTS).forEach(render);
            })();
        </script>
        <?php
    }
}
