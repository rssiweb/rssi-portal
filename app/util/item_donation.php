<?php
/*
 * Item donations – shared by the public API (html/api/item_donation.php), the review page
 * (html/rssi-member/item_donations.php) and the PDF link (html/item_donation_pdf.php).
 * Tables: item_donations, item_donation_guard (migrations/item_donations.sql).
 * Returning donors: their saved details come from their last item donation, or the money donation portal
 * (donation_userdata), found by phone number. The public side only ever sees them masked.
 */
require_once __DIR__ . '/../bootstrap.php';

const IDN_ORG = 'Rina Shiksha Sahayak Foundation';
const IDN_ORG_ADDR = '1074/801, Jhapetapur, Backside of Municipality, West Midnapore, West Bengal 721301';
const IDN_ORG_CONTACT = 'Phone: 7980168159 / 9717445551 · E-mail: info@rssi.in';
const IDN_SITE = 'https://www.rssi.in/donation-portal';
const IDN_PORTAL = 'https://login.rssi.in';
const IDN_STATUS = ['pending' => ['Waiting for review', 'wait'], 'changes' => ['Changes requested', 'info'], 'approved' => ['Approved', 'ok'], 'rejected' => ['Not accepted', 'bad']];
const IDN_CONDITIONS = ['New', 'Good', 'Used'];

function idn_ready($con): bool
{
    $r = @pg_query($con, "SELECT to_regclass('public.item_donations') IS NOT NULL AND to_regclass('public.item_donation_guard') IS NOT NULL");
    return $r && pg_fetch_result($r, 0, 0) === 't';
}

function idn_get($con, int $id): ?array
{
    $r = pg_query_params($con, "SELECT * FROM item_donations WHERE id = $1", [$id]);
    $x = $r ? pg_fetch_assoc($r) : null;
    if ($x) {
        $x['items'] = json_decode($x['items'] ?: '[]', true) ?: []; $x['history'] = json_decode($x['history'] ?: '[]', true) ?: [];
        $x['branch'] = $x['branch'] ?? null; $x['received_branch'] = $x['received_branch'] ?? null;   // before the migration adds them
        $names = idn_centres($con);
        $x['branch_name'] = $names[(string)$x['branch']] ?? '';
        $x['received_branch_name'] = $names[(string)$x['received_branch']] ?? '';
    }
    return $x ?: null;
}

/**
 * Settings for the public form (item_donation_settings), with defaults for anything not set yet:
 *   open, closed_message          accept item donations, and the message shown when closed
 *   notice                        short message at the top of the form ('' = none)
 *   pickup, pickup_off_message    offer "Please pick them up", and what to say when it is off
 *   centres                       centre ids shown on the form ([] = all active centres)
 *   pickup_centres                centres that offer pick-up ([] = all shown centres)
 *   pickup_min_days, pickup_max_days   earliest pick-up date (days from today) and how far ahead
 *   max_items, conditions         most items on one form, conditions donors can choose
 *   notify_emails                 staff emailed for each new or corrected form
 */
function idn_settings_defaults(): array
{
    return ['open' => true, 'closed_message' => 'We are not accepting item donations right now. Please check back soon, or contact us.',
            'notice' => '', 'pickup' => true, 'pickup_off_message' => 'Pick-up is not available right now – please drop the items at the centre.',
            'centres' => [], 'pickup_centres' => [], 'pickup_min_days' => 1, 'pickup_max_days' => 60,
            'max_items' => 40, 'conditions' => IDN_CONDITIONS, 'notify_emails' => []];
}

function idn_settings($con): array
{
    static $cache = null;
    if ($cache !== null) return $cache;
    $d = idn_settings_defaults(); $s = [];
    $r = @pg_query($con, "SELECT settings FROM item_donation_settings WHERE id = 1");
    if ($r && pg_num_rows($r)) $s = json_decode((string)pg_fetch_result($r, 0, 0), true) ?: [];
    $out = array_merge($d, array_intersect_key($s, $d));
    $out['conditions'] = array_values(array_intersect(IDN_CONDITIONS, (array)$out['conditions'])) ?: IDN_CONDITIONS;
    return $cache = $out;
}

/** Centres a donor can choose (id => name), and the ones that offer pick-up. */
function idn_form_centres($con): array
{
    $s = idn_settings($con);
    $all = idn_centres($con, true);
    $shown = $s['centres'] ? array_intersect_key($all, array_flip(array_map('strval', $s['centres']))) : $all;
    if (!$shown) $shown = $all;                                     // never an empty list
    $pick = $s['pickup_centres'] ? array_intersect_key($shown, array_flip(array_map('strval', $s['pickup_centres']))) : $shown;
    return ['shown' => $shown, 'pickup' => $s['pickup'] ? $pick : []];
}

/** Email the staff listed in the settings about a new or corrected form. */
function idn_notify_staff($con, array $d, string $what = 'new'): void
{
    $to = array_values(array_filter(idn_settings($con)['notify_emails'], fn($e) => filter_var($e, FILTER_VALIDATE_EMAIL)));
    if (!$to) return;
    require_once __DIR__ . '/email.php';
    $e = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
    sendEmail('item_donation_staff', ['what' => $what === 'new' ? 'New item donation' : 'Corrected item donation', 'ref' => $e($d['ref']), 'name' => $e($d['name']),
        'phone' => $e($d['phone']), 'items' => $e(idn_items_text($d['items'])), 'centre' => $e($d['branch_name'] ?: '–'),
        'delivery' => $e($d['delivery'] === 'pickup' ? 'Pick-up' . ($d['pickup_date'] ? ' on ' . date('j M Y', strtotime($d['pickup_date'])) : '') : 'Drop at the centre'),
        'link' => $e(IDN_PORTAL . '/rssi-member/item_donations.php?id=' . (int)$d['id'])], implode(',', $to), true);
}

/** Centres (office_locations) id => name. $activeOnly for the donor's choice on the form. */
function idn_centres($con, bool $activeOnly = false): array
{
    static $all = null, $active = null;
    if ($all === null) {
        $all = []; $active = [];
        $r = @pg_query($con, "SELECT id, name, is_active FROM office_locations ORDER BY name");
        while ($r && ($x = pg_fetch_assoc($r))) { $all[(string)$x['id']] = $x['name']; if ($x['is_active'] === 't') $active[(string)$x['id']] = $x['name']; }
    }
    return $activeOnly ? $active : $all;
}

function idn_by(string $col, $con, string $val): ?array
{
    if (!in_array($col, ['ref', 'edit_token', 'pdf_token'], true) || $val === '') return null;
    $r = pg_query_params($con, "SELECT id FROM item_donations WHERE $col = $1", [$val]);
    return ($r && pg_num_rows($r)) ? idn_get($con, (int)pg_fetch_result($r, 0, 0)) : null;
}

/** 10-digit Indian mobile (drops +91 / 0 in front), or '' */
function idn_phone(string $p): string
{
    $d = preg_replace('/\D/', '', $p);
    if (strlen($d) === 12 && str_starts_with($d, '91')) $d = substr($d, 2);
    if (strlen($d) === 11 && $d[0] === '0') $d = substr($d, 1);
    return preg_match('/^[6-9]\d{9}$/', $d) ? $d : '';
}

/** "Riya Kumari" -> "R*** K*****", "riya@gmail.com" -> "ri**@gmail.com" */
function idn_mask_name(string $n): string
{
    return implode(' ', array_map(fn($w) => mb_substr($w, 0, 1) . str_repeat('*', max(2, mb_strlen($w) - 1)), preg_split('/\s+/', trim($n)) ?: []));
}
function idn_mask_email(string $e): string
{
    if (!str_contains($e, '@')) return '';
    [$u, $d] = explode('@', $e, 2);
    return mb_substr($u, 0, min(2, mb_strlen($u))) . str_repeat('*', max(3, mb_strlen($u) - 2)) . '@' . $d;
}

/** Saved details for a phone. The money donation portal's record (donation_userdata) is the donor's main profile for
 *  name, email and address; the last item donation adds company, city, state and PIN (and fills any gaps). */
function idn_saved_profile($con, string $phone): ?array
{
    $r = @pg_query_params($con, "SELECT name, company, email, address, city, state, pin FROM item_donations WHERE phone = $1 ORDER BY id DESC LIMIT 1", [$phone]);
    $p = ($r && pg_num_rows($r)) ? pg_fetch_assoc($r) : null;
    $d = idn_money_row($con, $phone);
    if (!$p && !$d) return null;
    $p = array_map(fn($v) => trim((string)$v), $p ?: ['name' => '', 'company' => '', 'email' => '', 'address' => '', 'city' => '', 'state' => '', 'pin' => '']);
    if ($d) {
        foreach (['name' => 'fullname', 'email' => 'email', 'address' => 'postaladdress'] as $k => $col) {
            $v = trim(html_entity_decode((string)$d[$col], ENT_QUOTES, 'UTF-8'));
            if ($v !== '') $p[$k] = $v;
        }
    }
    return $p;
}

/** The donor's row in donation_userdata (money donations), matched on the last 10 digits of the phone. */
function idn_money_row($con, string $phone): ?array
{
    if ($phone === '') return null;
    $r = @pg_query_params($con, "SELECT tel, fullname, email, id_type, id_number, postaladdress FROM donation_userdata WHERE right(regexp_replace(tel::text, '\\D', '', 'g'), 10) = $1 ORDER BY tel LIMIT 1", [$phone]);
    return ($r && pg_num_rows($r)) ? pg_fetch_assoc($r) : null;
}

/** Which required details a saved profile does not have (these the donor must fill in). */
function idn_missing(array $p): array
{
    $m = [];
    if ($p['name'] === '') $m[] = 'name';
    if (!filter_var($p['email'], FILTER_VALIDATE_EMAIL)) $m[] = 'email';
    if (mb_strlen($p['address']) < 5) $m[] = 'address';
    if ($p['city'] === '') $m[] = 'city';
    if ($p['state'] === '') $m[] = 'state';
    if (!preg_match('/^\d{6}$/', $p['pin'])) $m[] = 'pin';
    return $m;
}

/** Add a line to the record's history. */
function idn_log($con, int $id, string $by, string $action, string $note = '', array $changes = []): void
{
    $e = ['at' => date('Y-m-d H:i:s'), 'by' => $by, 'action' => $action] + ($note !== '' ? ['note' => $note] : []) + ($changes ? ['changes' => $changes] : []);
    pg_query_params($con, "UPDATE item_donations SET history = history || $2::jsonb, updated_at = now() WHERE id = $1", [$id, json_encode([$e], JSON_UNESCAPED_UNICODE)]);
}

function idn_token(): string { return bin2hex(random_bytes(16)); }
function idn_track_url(array $d): string { return IDN_SITE . '?track=' . rawurlencode($d['ref']); }
function idn_edit_url(array $d): string { return IDN_SITE . '?edit=' . rawurlencode((string)$d['edit_token']); }
function idn_pdf_url(array $d): string { return IDN_PORTAL . '/item_donation_pdf.php?t=' . rawurlencode((string)$d['pdf_token']); }
/** Public page that confirms the PDF is genuine (the QR code on the PDF opens it). */
function idn_verify_url(array $d): string { return IDN_PORTAL . '/item_donation_pdf.php?v=' . rawurlencode((string)$d['pdf_token']); }

function idn_items_text(array $items): string
{
    return implode('; ', array_map(fn($i) => trim(($i['qty'] ?? '') . ' × ' . ($i['item'] ?? '') . (!empty($i['condition']) ? ' (' . $i['condition'] . ')' : ''), ' ×'), $items));
}

/** Text for the PDF core fonts (Windows-1252). */
function idn_t($s): string
{
    $s = html_entity_decode(strip_tags((string)$s), ENT_QUOTES, 'UTF-8');
    $s = str_replace(['–', '–', '‘', '’', '“', '”', '…', '•', '·', '₹', '×', "\r"], ['-', '-', "'", "'", '"', '"', '...', '-', '-', 'Rs.', 'x', ''], $s);
    return mb_convert_encoding($s, 'Windows-1252', 'UTF-8');
}

/** The PDF copy of an approved donation, laid out like the paper Item Donation Form. Returns the PDF bytes. */
function idn_pdf(array $d, string $receivedByName = '', string $approvedByName = ''): string
{
    require_once __DIR__ . '/../html/fpdf186/fpdf.php';
    $pdf = new class('P', 'mm', 'A4') extends FPDF {
        public $logo = '';
        public $ref = '';
        function Header()
        {
            if ($this->logo && is_file($this->logo)) $this->Image($this->logo, 15, 10, 0, 14);
            $this->SetY(11);
            $this->SetFont('Helvetica', 'B', 14);
            $this->SetTextColor(1, 41, 112);
            $this->Cell(0, 8, 'Item Donation Form', 0, 1, 'R');
            $this->SetFont('Helvetica', '', 8.5);
            $this->SetTextColor(110, 110, 110);
            $this->Cell(0, 4, idn_t('Ref. ' . $this->ref), 0, 1, 'R');
            $this->SetDrawColor(225, 228, 235);
            $this->Line(15, 27, 195, 27);
            $this->SetY(31);
            $this->SetTextColor(33, 37, 41);
        }
        function Footer()
        {
            $this->SetY(-22);
            $this->SetDrawColor(225, 228, 235);
            $this->Line(15, $this->GetY(), 195, $this->GetY());
            $this->SetFont('Helvetica', 'B', 8);
            $this->SetTextColor(1, 41, 112);
            $this->Cell(0, 5, idn_t(strtoupper(IDN_ORG)), 0, 1, 'C');
            $this->SetFont('Helvetica', '', 7.5);
            $this->SetTextColor(110, 110, 110);
            $this->Cell(0, 4, idn_t(IDN_ORG_ADDR), 0, 1, 'C');
            $this->Cell(0, 4, idn_t(IDN_ORG_CONTACT . ' · www.rssi.in'), 0, 1, 'C');
        }
    };
    $pdf->logo = __DIR__ . '/../html/img/logo_bg.png';
    $pdf->ref = $d['ref'];
    $pdf->SetMargins(15, 31, 15);
    $pdf->SetAutoPageBreak(true, 26);
    $pdf->AddPage();
    $sec = function (string $t) use ($pdf) {
        if ($pdf->GetY() > 245) $pdf->AddPage();
        $pdf->Ln(2);
        $pdf->SetFont('Helvetica', 'B', 10.5);
        $pdf->SetFillColor(240, 243, 250);
        $pdf->SetTextColor(1, 41, 112);
        $pdf->Cell(0, 7.5, idn_t($t), 0, 1, 'L', true);
        $pdf->SetTextColor(33, 37, 41);
        $pdf->Ln(1.5);
    };
    $row = function (string $k, string $v) use ($pdf) {
        $pdf->SetFont('Helvetica', '', 9);
        $pdf->SetTextColor(100, 100, 100);
        $pdf->Cell(52, 6, idn_t($k), 0, 0);
        $pdf->SetTextColor(33, 37, 41);
        $pdf->SetFont('Helvetica', 'B', 9);
        $pdf->MultiCell(0, 6, idn_t($v !== '' ? $v : '-'), 0, 'L');
    };
    $date = fn($v) => $v ? date('d/m/Y', strtotime($v)) : '-';

    $sec('Donor');
    $row('Date', $date($d['created_at']));
    $row('Donor', $d['name']);
    if (!empty($d['company'])) $row('Company', $d['company']);
    $row('Address', $d['address']);
    $row('City / State / PIN', trim(implode(', ', array_filter([$d['city'], $d['state']])) . ($d['pin'] ? ' - ' . $d['pin'] : '')));
    $row('Phone', $d['phone']);
    $row('E-mail', $d['email']);

    $sec('Description of items being donated');
    $pdf->SetFont('Helvetica', 'B', 8.5);
    $pdf->SetFillColor(248, 249, 251);
    $pdf->SetDrawColor(225, 228, 235);
    $pdf->Cell(10, 7, '#', 1, 0, 'C', true);
    $pdf->Cell(110, 7, 'Item', 1, 0, 'L', true);
    $pdf->Cell(25, 7, 'Quantity', 1, 0, 'C', true);
    $pdf->Cell(35, 7, 'Condition', 1, 1, 'C', true);
    $pdf->SetFont('Helvetica', '', 9);
    foreach (array_values($d['items']) as $i => $it) {
        if ($pdf->GetY() > 255) $pdf->AddPage();
        $pdf->Cell(10, 7, (string)($i + 1), 1, 0, 'C');
        $pdf->Cell(110, 7, idn_t(mb_strimwidth((string)($it['item'] ?? ''), 0, 70, '...')), 1, 0, 'L');
        $pdf->Cell(25, 7, idn_t((string)($it['qty'] ?? '')), 1, 0, 'C');
        $pdf->Cell(35, 7, idn_t((string)($it['condition'] ?? '')), 1, 1, 'C');
    }
    if (!empty($d['notes'])) { $pdf->Ln(2); $row('Notes', $d['notes']); }

    $sec('Restrictions, timeline and delivery');
    $row('Restrictions & timeline', (string)$d['restrictions']);
    $row('Centre', (string)($d['branch_name'] ?? ''));
    $row('Delivery / pick-up', $d['delivery'] === 'pickup'
        ? 'Pick-up requested' . ($d['pickup_date'] ? ' on ' . $date($d['pickup_date']) : '') . (!empty($d['pickup_address']) ? ' from ' . $d['pickup_address'] : '')
        : 'Donor will drop the items at the centre');

    $sec('Signature');
    $row('Signed (typed) by', $d['signature_name']);
    $row('Declaration', 'The donor confirmed online that these details are correct.');

    $sec('Received by (office use)');
    if ($pdf->GetY() > 228) { $pdf->AddPage(); }
    $qrY = $pdf->GetY();
    $pdf->SetRightMargin(52);                                        // the QR code sits on the right of these lines
    $row('Received by', $receivedByName !== '' ? $receivedByName : (string)$d['received_by']);
    $row('Received at', (string)(($d['received_branch_name'] ?? '') !== '' ? $d['received_branch_name'] : ($d['branch_name'] ?? '')));
    $row('Received on', $date($d['received_on']));
    $row('Approved by', $approvedByName . ($d['approved_at'] ? ' on ' . $date($d['approved_at']) : ''));
    $pdf->SetRightMargin(15);
    // QR code to check that this copy is genuine
    require_once __DIR__ . '/qr_util.php';
    if (!empty($d['pdf_token']) && qr_fpdf($pdf, idn_verify_url($d), 163, $qrY - 1, 32)) {
        $pdf->SetXY(150, $qrY + 31); $pdf->SetFont('Helvetica', '', 7); $pdf->SetTextColor(110, 110, 110);
        $pdf->MultiCell(45, 3.4, idn_t('Scan to verify this copy'), 0, 'R');
        $pdf->SetY(max($pdf->GetY(), $qrY + 36));
    }
    $pdf->SetFont('Helvetica', '', 7.5); $pdf->SetTextColor(110, 110, 110);
    $pdf->MultiCell(0, 4, idn_t('To check this copy, scan the QR code or open ' . idn_verify_url($d)), 0, 'L');
    $pdf->Ln(3);
    $pdf->SetFont('Helvetica', 'I', 8.5);
    $pdf->SetTextColor(110, 110, 110);
    $pdf->MultiCell(0, 5, idn_t('Thank you for your support! This copy was issued by ' . IDN_ORG . ' for reference ' . $d['ref'] . '. A Section 8 non-profit organisation, registered under Sections 12A and 80G of the Income Tax Act.'), 0, 'C');
    return $pdf->Output('S');
}

/** Associate names for ids */
function idn_names($con, array $ids): array
{
    $ids = array_values(array_unique(array_filter($ids)));
    if (!$ids) return [];
    $r = pg_query_params($con, "SELECT associatenumber, fullname FROM rssimyaccount_members WHERE associatenumber = ANY($1::text[])", ['{' . implode(',', array_map(fn($i) => '"' . str_replace('"', '', $i) . '"', $ids)) . '}']);
    $o = [];
    while ($r && ($x = pg_fetch_assoc($r))) $o[$x['associatenumber']] = $x['fullname'];
    return $o;
}

/**
 * Email the donor. $kind: received (after submitting) / changes (please correct) / approved (with the PDF) / rejected.
 * Uses email_templates/item_donation_<kind>.html. Counts the email on the record.
 */
function idn_email($con, array $d, string $kind): bool
{
    if (!filter_var($d['email'], FILTER_VALIDATE_EMAIL)) return false;
    require_once __DIR__ . '/email.php';
    $e = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
    $items = '';
    foreach ($d['items'] as $it) $items .= '<tr><td style="border:1px solid #dde2ea;padding:5px 8px">' . $e($it['item'] ?? '') . '</td><td style="border:1px solid #dde2ea;padding:5px 8px;text-align:center">' . $e($it['qty'] ?? '') . '</td><td style="border:1px solid #dde2ea;padding:5px 8px">' . $e($it['condition'] ?? '') . '</td></tr>';
    $data = ['name' => $e($d['name']), 'ref' => $e($d['ref']), 'items_html' => $items, 'track_link' => $e(idn_track_url($d)),
             'edit_link' => $e(idn_edit_url($d)), 'note_html' => nl2br($e($d['review_note'] ?? '')), 'reason_html' => nl2br($e($d['reject_reason'] ?? '')),
             'pdf_link' => $e(idn_pdf_url($d)), 'date' => $e(date('j M Y', strtotime($d['created_at'])))];
    $att = [];
    if ($kind === 'approved') {
        $n = idn_names($con, [$d['received_by'], $d['approved_by']]);
        $att = ['Item donation ' . $d['ref'] . '.pdf' => idn_pdf($d, $n[$d['received_by']] ?? '', $n[$d['approved_by']] ?? '')];
    }
    sendEmail('item_donation_' . $kind, $data, $d['email'], true, '', $att);
    pg_query_params($con, "UPDATE item_donations SET emails_sent = emails_sent + 1, last_emailed_at = now() WHERE id = $1", [$d['id']]);
    return true;
}
