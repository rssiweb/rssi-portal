<?php
/**
 * Goal sheet PDF copies (request -> Admin/HR approval -> emailed PDF; Admin download from IPF Management).
 * Table: goalsheet_copy_requests (migrations/goalsheet_copy_requests.sql).
 * Used by: goalsheet_copy_request.php, goalsheet_copy_approval.php, goalsheet_copy_download.php,
 *          my_appraisal.php (request button), ipf-management.php (PDF copy column), pending_tasks_sources.php.
 */
require_once __DIR__ . '/ipf_util.php';
require_once __DIR__ . '/goalsheet_thread.php';

if (!function_exists('gc_latest')) {

    /** Latest request per goal sheet: [goalsheetid => row without the pdf bytes] */
    function gc_latest($con, array $ids): array
    {
        $ids = array_values(array_filter(array_map('strval', $ids), 'strlen'));
        if (!$ids) return [];
        $r = @pg_query_params($con, "SELECT DISTINCT ON (goalsheetid) id, goalsheetid, status, requested_on, decided_on, remarks,
                (pdf IS NOT NULL) AS has_pdf,
                (SELECT MAX(id) FROM goalsheet_copy_requests x WHERE x.goalsheetid = r.goalsheetid AND x.status = 'Approved' AND x.pdf IS NOT NULL) AS last_pdf_id
            FROM goalsheet_copy_requests r WHERE goalsheetid = ANY($1::text[]) ORDER BY goalsheetid, requested_on DESC",
            ['{' . implode(',', array_map(fn($v) => '"' . str_replace(['\\', '"'], '', $v) . '"', $ids)) . '}']);
        $out = [];
        if ($r) while ($row = pg_fetch_assoc($r)) $out[$row['goalsheetid']] = $row;
        return $out;
    }

    /** Why the user cannot request a copy of this goal sheet right now ('' = they can) */
    function gc_request_block($con, array $sheet, string $user, string $status): string
    {
        if ($sheet['appraisee_associatenumber'] !== $user) return 'Only the appraisee can request a copy of the goal sheet.';
        if ($status !== 'Active') return 'Only active associates can request a copy.';
        if (($sheet['reviewer_response_complete'] ?? '') !== 'yes') return 'You can request a copy once your IPF has been released.';
        if (ipf_feedback_pending($con, $sheet, $user)) return 'Please share your feedback on the appraisal discussion first.';
        $r = pg_query_params($con, "SELECT 1 FROM goalsheet_copy_requests WHERE goalsheetid = $1 AND status = 'Pending'", [$sheet['goalsheetid']]);
        if ($r && pg_num_rows($r)) return 'You already have a request waiting for approval.';
        return '';
    }

    /** Text for the PDF core fonts (Windows-1252): common symbols replaced, other scripts shown as "?" */
    function gc_t($s): string
    {
        $s = html_entity_decode(strip_tags(str_ireplace(['<br>', '<br/>', '<br />'], "\n", (string)$s)), ENT_QUOTES, 'UTF-8');
        $s = str_replace(['–', '—', '‘', '’', '“', '”', '…', '•', '₹', "\r"], ['-', '-', "'", "'", '"', '"', '...', '-', 'Rs.', ''], $s);
        return mb_convert_encoding($s, 'Windows-1252', 'UTF-8');
    }

    /** Build the PDF copy. $req: the request row (id, purpose); [] for a direct Admin download. Returns the PDF bytes. */
    function gc_build_pdf($con, array $sheet, array $req, string $approvedByName = ''): string
    {
        require_once __DIR__ . '/../fpdf186/fpdf.php';
        global $GT_ROLE_LABELS;

        $ids = array_filter([$sheet['appraisee_associatenumber'], $sheet['manager1_associatenumber'] ?? null, $sheet['manager_associatenumber'], $sheet['reviewer_associatenumber']]);
        $comments = [];
        for ($i = 1; $i <= 20; $i++) {
            if (!gt_slot_used($sheet, $i)) continue;
            // Reviewer's comments are left out of the copy. To include them, use the commented line below instead.
            $comments[$i] = array_values(array_filter(gt_comments($sheet, $i), fn($c) => ($c['r'] ?? '') !== 'reviewer'));
            // $comments[$i] = gt_comments($sheet, $i);
            foreach ($comments[$i] as $c) $ids[] = $c['by'];
        }
        $names = gt_names($con, $ids);
        $person = fn($id) => $id ? (($names[$id] ?? $id) . ' (' . $id . ')') : '-';
        $d = fn($v) => $v ? date('d/m/Y', strtotime($v)) : '-';
        $issued = date('d/m/Y');
        $footer = empty($req['id'])
            ? 'Copy of goal sheet ' . $sheet['goalsheetid'] . ' downloaded on ' . $issued . ($approvedByName !== '' ? ' by ' . $approvedByName : '') . '.'
            : 'Copy of goal sheet ' . $sheet['goalsheetid'] . ' issued on ' . $issued
                . ($approvedByName !== '' ? ', approved by ' . $approvedByName : '') . ' (request #' . $req['id'] . ').';

        $pdf = new class('P', 'mm', 'A4') extends FPDF {
            public $footText = '';
            public $logo = '';
            function Header()
            {
                if ($this->logo && is_file($this->logo)) $this->Image($this->logo, 15, 10, 0, 13);   // 13 mm high, width from the image
                $this->SetY(11);
                $this->SetFont('Helvetica', 'B', 13);
                $this->SetTextColor(1, 41, 112);
                $this->Cell(0, 8, 'Goal Sheet', 0, 1, 'R');
                $this->SetFont('Helvetica', '', 8.5);
                $this->SetTextColor(110, 110, 110);
                $this->Cell(0, 4, 'Rina Shiksha Sahayak Foundation (RSSI NGO)', 0, 1, 'R');
                $this->SetDrawColor(225, 228, 235);
                $this->Line(15, 26, 195, 26);
                $this->SetY(30);
                $this->SetTextColor(33, 37, 41);
            }
            function Footer()
            {
                $this->SetY(-14);
                $this->SetDrawColor(225, 228, 235);
                $this->Line(15, $this->GetY(), 195, $this->GetY());
                $this->SetFont('Helvetica', '', 7.5);
                $this->SetTextColor(120, 120, 120);
                $this->Cell(150, 6, gc_t($this->footText), 0, 0, 'L');
                $this->Cell(0, 6, 'Page ' . $this->PageNo() . ' of {nb}', 0, 0, 'R');
            }
        };
        $pdf->footText = $footer;
        // RSSI logo (drawn 13 mm high at the top left)
        $pdf->logo = __DIR__ . '/../img/logo_bg.png';
        $pdf->AliasNbPages();
        $pdf->SetMargins(15, 30, 15);
        $pdf->SetAutoPageBreak(true, 18);
        $pdf->AddPage();

        $section = function (string $title) use ($pdf) {
            if ($pdf->GetY() > 255) $pdf->AddPage();
            $pdf->Ln(3);
            $pdf->SetFont('Helvetica', 'B', 11);
            $pdf->SetFillColor(240, 243, 250);
            $pdf->SetTextColor(1, 41, 112);
            $pdf->Cell(0, 8, gc_t($title), 0, 1, 'L', true);
            $pdf->SetTextColor(33, 37, 41);
            $pdf->Ln(1.5);
        };
        $row = function (string $k, string $v) use ($pdf) {
            $pdf->SetFont('Helvetica', '', 9);
            $pdf->SetTextColor(100, 100, 100);
            $pdf->Cell(48, 6, gc_t($k), 0, 0);
            $pdf->SetTextColor(33, 37, 41);
            $pdf->SetFont('Helvetica', 'B', 9);
            $pdf->MultiCell(0, 6, gc_t($v), 0, 'L');
        };

        // ---- Details ----
        $section('Goal sheet details');
        $row('Goal sheet ID', $sheet['goalsheetid']);
        $row('Appraisee', $person($sheet['appraisee_associatenumber']));
        if (!empty($sheet['role'])) $row('Role', $sheet['role']);
        $row('Appraisal', trim($sheet['appraisaltype'] . ' ' . $sheet['appraisalyear']));
        $row('Period', $d($sheet['effective_start_date'] ?? null) . ' to ' . $d($sheet['effective_end_date'] ?? null));
        if (!empty($sheet['manager1_associatenumber'])) $row('Immediate manager', $person($sheet['manager1_associatenumber']));
        $row('Manager', $person($sheet['manager_associatenumber']));
        $row('Reviewer', $person($sheet['reviewer_associatenumber']));
        $row('IPF', ($sheet['ipf'] !== null && $sheet['ipf'] !== '') ? (string)$sheet['ipf'] : '-');
        if (!empty($sheet['ipf_response'])) $row('IPF response', ucfirst($sheet['ipf_response']) . (!empty($sheet['ipf_response_on']) ? ' on ' . $d($sheet['ipf_response_on']) : ''));
        if (!empty($sheet['ipf_process_closed_on'])) $row('Process closed on', $d($sheet['ipf_process_closed_on']));
        if (!empty($req['purpose'])) $row('Copy requested for', $req['purpose']);

        // ---- Goals and attributes ----
        foreach ([[1, 10, 'Goals'], [11, 20, 'Attributes']] as [$from, $to, $title]) {
            $any = false;
            for ($i = $from; $i <= $to; $i++) if (gt_slot_used($sheet, $i)) $any = true;
            if (!$any) continue;
            $section($title);
            $n = 0;
            for ($i = $from; $i <= $to; $i++) {
                if (!gt_slot_used($sheet, $i)) continue;
                $n++;
                if ($pdf->GetY() > 250) $pdf->AddPage();
                $w = ipf_weight($sheet["max_rating_$i"] ?? null);
                $rating = ($sheet["rating_obtained_$i"] ?? '') !== '' && $sheet["rating_obtained_$i"] !== null ? (int)$sheet["rating_obtained_$i"] . '/5' : '-';
                $pdf->SetFont('Helvetica', 'B', 10);
                $pdf->MultiCell(0, 5.5, gc_t($n . '. ' . ($sheet["parameter_$i"] ?? '')), 0, 'L');
                $exp = trim((string)($sheet["expectation_$i"] ?? ''));
                if ($exp !== '') {
                    $pdf->SetFont('Helvetica', '', 9);
                    $pdf->SetTextColor(80, 80, 80);
                    $pdf->MultiCell(0, 5, gc_t($exp), 0, 'L');
                    $pdf->SetTextColor(33, 37, 41);
                }
                $pdf->SetFont('Helvetica', '', 9);
                $pdf->Cell(40, 6, gc_t('Weightage: ' . $w . '/5'), 0, 0);
                $pdf->SetFont('Helvetica', 'B', 9);
                $pdf->Cell(0, 6, gc_t('Rating: ' . $rating), 0, 1);

                $list = $comments[$i] ?? [];
                if ($list) {
                    $pdf->SetFont('Helvetica', 'I', 8.5);
                    $pdf->SetTextColor(100, 100, 100);
                    $pdf->Cell(0, 5, 'Comments', 0, 1);
                    foreach ($list as $c) {
                        if ($pdf->GetY() > 265) $pdf->AddPage();
                        $who = ($names[$c['by']] ?? $c['by']) . ' (' . ($GT_ROLE_LABELS[$c['r']] ?? $c['r']) . ') - ' . date('d/m/Y, g:i A', strtotime($c['at']));
                        $pdf->SetX(20);
                        $pdf->SetFont('Helvetica', 'B', 8.5);
                        $pdf->SetTextColor(90, 90, 90);
                        $pdf->MultiCell(0, 4.5, gc_t($who), 0, 'L');
                        $pdf->SetX(20);
                        $pdf->SetFont('Helvetica', '', 9);
                        $pdf->SetTextColor(33, 37, 41);
                        $pdf->MultiCell(0, 4.8, gc_t($c['t']), 0, 'L');
                        $pdf->Ln(1);
                    }
                }
                $pdf->SetDrawColor(235, 237, 242);
                $pdf->Line(15, $pdf->GetY() + 1, 195, $pdf->GetY() + 1);
                $pdf->Ln(3.5);
            }
        }

        // ---- Reviewer remarks ----
        // Left out of the copy for now. To include them, remove the /* and */ around this block.
        /*
        if (trim((string)($sheet['reviewer_remarks'] ?? '')) !== '') {
            $section('Reviewer remarks');
            $pdf->SetFont('Helvetica', '', 9.5);
            $pdf->MultiCell(0, 5, gc_t($sheet['reviewer_remarks']), 0, 'L');
        }
        */

        $pdf->Ln(4);
        $pdf->SetFont('Helvetica', 'I', 8);
        $pdf->SetTextColor(120, 120, 120);
        $pdf->MultiCell(0, 4.5, gc_t('This is a system-generated copy of the goal sheet from the RSSI portal. IPF = sum of (rating x weightage) / sum of weightage. For verification, contact RSSI HR at info@rssi.in quoting the goal sheet ID.'), 0, 'L');

        return $pdf->Output('S');
    }

    /** File name of a copy */
    function gc_pdf_name(array $sheet): string
    {
        return 'Goal_Sheet_' . preg_replace('/[^A-Za-z0-9_-]/', '', $sheet['goalsheetid']) . '_' . preg_replace('/[^A-Za-z0-9_-]/', '', $sheet['appraisee_associatenumber']) . '.pdf';
    }
}
