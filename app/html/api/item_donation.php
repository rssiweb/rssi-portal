<?php
/*
 * Public API for item donations on rssi.in/donation-portal (Items) – JSON in/out, POST form fields, "action":
 *   submit      form fields      -> {ref}; returning donors: saved details are used. Changed or missing details need a valid
 *                                   update_token (email code, api/donor_profile.php); only a donor with no email on file may
 *                                   type missing details without a code
 *   config                       -> what the form may offer, from the settings (open, notice, pick-up, centres, dates, items)
 *   centres                      -> [{id, name}] centres shown on the form
 *   track       ref, contact     -> status for the donor (contact = phone or email used on the form)
 *   load_edit   token            -> the donor's own form, when the office asked for changes
 *   resubmit    token + fields   -> saves the corrected form, back to "waiting for review"
 * The form carries a Cloudflare Turnstile token (cf-turnstile-response, util/turnstile.php). Limits per IP / phone are kept in item_donation_guard. CORS is set for the whole site in the Dockerfile.
 */
require_once __DIR__ . '/../../bootstrap.php';
require_once __DIR__ . '/../../util/item_donation.php';
require_once __DIR__ . '/../../util/turnstile.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
date_default_timezone_set('Asia/Kolkata');

function idn_out(array $a, int $code = 200): void { http_response_code($code); echo json_encode($a, JSON_UNESCAPED_UNICODE); exit; }
if ($_SERVER['REQUEST_METHOD'] !== 'POST') idn_out(['ok' => false, 'message' => 'Use POST.'], 405);
if (!idn_ready($con)) idn_out(['ok' => false, 'message' => 'Item donations are not open yet. Please try again later.'], 503);

$ip = trim(explode(',', (string)($_SERVER['HTTP_X_FORWARDED_FOR'] ?? ''))[0]) ?: (string)($_SERVER['REMOTE_ADDR'] ?? '');
$P = fn(string $k, int $max = 300) => trim(mb_substr((string)($_POST[$k] ?? ''), 0, $max));
$hits = function (string $kind, string $key, int $minutes, string $col = 'ip') use ($con): int {
    $r = pg_query_params($con, "SELECT COUNT(*) FROM item_donation_guard WHERE kind = $1 AND $col = $2 AND created_at > now() - make_interval(mins => $3)", [$kind, $key, $minutes]);
    return $r ? (int)pg_fetch_result($r, 0, 0) : 0;
};
$hit = fn(string $kind, ?string $token = null, ?int $answer = null, ?string $secret = null) =>
    pg_query_params($con, "INSERT INTO item_donation_guard (kind, ip, token, answer, secret) VALUES ($1, $2, $3, $4, $5)", [$kind, $ip, $token, $answer, $secret]);
$slow = fn() => idn_out(['ok' => false, 'message' => 'Too many tries. Please wait a few minutes and try again.'], 429);
if (random_int(1, 50) === 1) @pg_query($con, "DELETE FROM item_donation_guard WHERE created_at < now() - interval '2 days'");

/** Donor fields + items from the form. $need: which donor fields are required. Returns [fields, error]. */
function idn_fields(callable $P, array $need): array
{
    $cfg = $GLOBALS['IDN_CFG'];
    $f = ['name' => $P('name', 100), 'company' => $P('company', 120), 'email' => mb_strtolower($P('email', 120)), 'phone' => idn_phone($P('phone', 20)),
          'address' => $P('address', 400), 'city' => $P('city', 60), 'state' => $P('state', 60), 'pin' => preg_replace('/\D/', '', $P('pin', 10)),
          'notes' => $P('notes', 1000), 'restrictions' => $P('restrictions', 1000), 'delivery' => $P('delivery') === 'pickup' ? 'pickup' : 'drop',
          'pickup_date' => $P('pickup_date', 10), 'pickup_address' => $P('pickup_address', 400), 'signature_name' => $P('signature_name', 100)];
    $labels = ['name' => 'your name', 'email' => 'a valid email', 'address' => 'your address', 'city' => 'city', 'state' => 'state', 'pin' => 'a 6-digit PIN code'];
    foreach ($need as $k) {
        $bad = $k === 'email' ? !filter_var($f['email'], FILTER_VALIDATE_EMAIL) : ($k === 'pin' ? !preg_match('/^\d{6}$/', $f['pin']) : $f[$k] === '');
        if ($bad) return [$f, 'Please enter ' . $labels[$k] . '.'];
    }
    $items = [];
    foreach ((json_decode((string)($_POST['items'] ?? '[]'), true) ?: []) as $it) {
        $name = trim(mb_substr((string)($it['item'] ?? ''), 0, 120));
        if ($name === '') continue;
        $items[] = ['item' => $name, 'qty' => trim(mb_substr((string)($it['qty'] ?? ''), 0, 20)) ?: '1',
                    'condition' => in_array($it['condition'] ?? '', $cfg['conditions'], true) ? $it['condition'] : (in_array('Good', $cfg['conditions'], true) ? 'Good' : $cfg['conditions'][0])];
    }
    if (!$items) return [$f, 'Please add at least one item.'];
    if (count($items) > $cfg['max_items']) return [$f, 'Please list up to ' . $cfg['max_items'] . ' items on one form.'];
    $f['items'] = $items;
    $f['branch'] = preg_replace('/\D/', '', $P('branch', 10));
    if ($f['branch'] === '' || !isset($GLOBALS['IDN_CENTRES']['shown'][$f['branch']])) return [$f, 'Please choose the centre.'];
    if ($f['delivery'] === 'pickup') {
        if (!$cfg['pickup']) return [$f, $cfg['pickup_off_message'] ?: 'Pick-up is not available right now.'];
        if (!isset($GLOBALS['IDN_CENTRES']['pickup'][$f['branch']])) return [$f, 'This centre does not offer pick-up. Please choose drop-off or another centre.'];
        $min = date('Y-m-d', strtotime('+' . (int)$cfg['pickup_min_days'] . ' days')); $max = date('Y-m-d', strtotime('+' . (int)$cfg['pickup_max_days'] . ' days'));
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $f['pickup_date']) || $f['pickup_date'] < $min || $f['pickup_date'] > $max)
            return [$f, 'Please choose a pick-up date between ' . date('j M', strtotime($min)) . ' and ' . date('j M Y', strtotime($max)) . '.'];
    } else { $f['pickup_date'] = ''; $f['pickup_address'] = ''; }
    if (mb_strlen($f['signature_name']) < 3) return [$f, 'Please type your full name as your signature.'];
    if (empty($_POST['confirm'])) return [$f, 'Please tick to confirm the details are correct.'];
    return [$f, ''];
}

$act = $P('action', 20);
$GLOBALS['IDN_CFG'] = idn_settings($con);
$GLOBALS['IDN_CENTRES'] = idn_form_centres($con);

/* ---------------- what the form may offer (settings) */
if ($act === 'config' || $act === 'centres') {
    $c = $GLOBALS['IDN_CFG']; $fc = $GLOBALS['IDN_CENTRES'];
    $list = [];
    foreach ($fc['shown'] as $id => $name) $list[] = ['id' => (int)$id, 'name' => $name, 'pickup' => isset($fc['pickup'][$id])];
    idn_out(['ok' => true, 'centres' => $list, 'open' => (bool)$c['open'], 'closed_message' => $c['closed_message'], 'notice' => $c['notice'],
             'pickup' => (bool)$c['pickup'] && (bool)$fc['pickup'], 'pickup_off_message' => $c['pickup_off_message'],
             'pickup_min' => date('Y-m-d', strtotime('+' . (int)$c['pickup_min_days'] . ' days')), 'pickup_max' => date('Y-m-d', strtotime('+' . (int)$c['pickup_max_days'] . ' days')),
             'max_items' => (int)$c['max_items'], 'conditions' => $c['conditions']]);
}

/* Returning donors: lookup / email code / profile are in api/donor_profile.php (shared with money donations). */

/* ---------------- submit */
if ($act === 'submit') {
    if ($P('website') !== '') idn_out(['ok' => true, 'ref' => 'IDN-0']);                 // hidden trap field filled: a bot
    if (!$GLOBALS['IDN_CFG']['open']) idn_out(['ok' => false, 'message' => $GLOBALS['IDN_CFG']['closed_message'], 'closed' => true], 403);
    if ($hits('submit', $ip, 60) >= 6) $slow();
    $ts = ts_verify($_POST['cf-turnstile-response'] ?? '', 'item-donation');
    if (!$ts['ok']) idn_out(['ok' => false, 'message' => $ts['message'], 'captcha' => true], 422);

    $type = $P('donor_type') === 'returning' ? 'returning' : 'new';
    $updated = false;
    if ($type === 'returning') {
        $phone = idn_phone($P('phone', 20));
        $saved = $phone !== '' ? idn_saved_profile($con, $phone) : null;
        if (!$saved) idn_out(['ok' => false, 'message' => 'We could not find your details. Please choose First Time Donor.'], 422);
        $ut = $P('update_token', 64);
        $u = $ut !== '' ? pg_query_params($con, "UPDATE item_donation_guard SET used = true WHERE kind = 'update' AND token = $1 AND secret = $2 AND NOT used AND created_at > now() - interval '1 hour' RETURNING id", [$ut, $phone]) : false;
        if ($u && pg_num_rows($u)) {                                                       // verified by email code: take the edited details
            $updated = true;
            [$f, $err] = idn_fields($P, ['name', 'email', 'address', 'city', 'state', 'pin']);
        } else {                                                                           // saved details, plus only what is missing
            $missing = idn_missing($saved);
            if ($missing && filter_var($saved['email'], FILTER_VALIDATE_EMAIL))
                idn_out(['ok' => false, 'message' => 'Some of your details are missing. Please get the code by email and update your details first.', 'verify' => true], 422);
            [$f, $err] = idn_fields($P, $missing);
            foreach (['name', 'company', 'email', 'address', 'city', 'state', 'pin'] as $k) if (!in_array($k, $missing, true) && $saved[$k] !== '') $f[$k] = $saved[$k];
        }
        $f['phone'] = $phone;
    } else {
        [$f, $err] = idn_fields($P, ['name', 'email', 'address', 'city', 'state', 'pin']);
        if ($f['phone'] === '') $err = $err ?: 'Please enter a valid 10-digit mobile number.';
    }
    if ($err) idn_out(['ok' => false, 'message' => $err], 422);
    $hit('submit');
    $r = pg_query_params($con, "INSERT INTO item_donations (donor_type, name, company, email, phone, address, city, state, pin, items, notes, restrictions, delivery, pickup_date, pickup_address,
            signature_name, profile_updated, pdf_token, ip, branch) VALUES ($1, $2, NULLIF($3, ''), $4, $5, $6, $7, $8, $9, $10::jsonb, NULLIF($11, ''), NULLIF($12, ''), $13, NULLIF($14, '')::date, NULLIF($15, ''), $16, $17, $18, $19, $20::int) RETURNING id",
        [$type, $f['name'], $f['company'], $f['email'], $f['phone'], $f['address'], $f['city'], $f['state'], $f['pin'], json_encode($f['items'], JSON_UNESCAPED_UNICODE), $f['notes'], $f['restrictions'],
         $f['delivery'], $f['pickup_date'], $f['pickup_address'], $f['signature_name'], $updated ? 't' : 'f', idn_token(), $ip, $f['branch']]);
    if (!$r) { error_log('[item_donation] ' . pg_last_error($con)); idn_out(['ok' => false, 'message' => 'Could not save the form. Please try again.'], 500); }
    $id = (int)pg_fetch_result($r, 0, 0);
    $ref = 'IDN-' . date('Y') . '-' . str_pad((string)$id, 4, '0', STR_PAD_LEFT);
    pg_query_params($con, "UPDATE item_donations SET ref = $2 WHERE id = $1", [$id, $ref]);
    idn_log($con, $id, 'donor', 'submitted', $updated ? 'Donor updated their saved details (email code checked)' : '');
    $d = idn_get($con, $id);
    idn_email($con, $d, 'received');
    idn_notify_staff($con, $d, 'new');
    idn_out(['ok' => true, 'ref' => $ref, 'email' => idn_mask_email($d['email'])]);
}

/* ---------------- track */
if ($act === 'track') {
    if ($hits('track', $ip, 15) >= 25) $slow();
    $hit('track');
    $d = idn_by('ref', $con, strtoupper($P('ref', 20)));
    $contact = mb_strtolower($P('contact', 120));
    $ok = $d && ($contact !== '' && (idn_phone($contact) === $d['phone'] || $contact === mb_strtolower($d['email'])));
    if (!$ok) idn_out(['ok' => false, 'message' => 'No donation found for this reference number and phone / email.'], 404);
    $steps = [];
    foreach ($d['history'] as $h) {
        $label = ['submitted' => 'Form submitted', 'resubmitted' => 'Corrected form submitted', 'changes' => 'Changes requested', 'approved' => 'Approved – items received', 'rejected' => 'Not accepted', 'edited' => 'Item list updated by our team'][$h['action']] ?? null;
        if ($label) $steps[] = ['at' => date('j M Y, g:i a', strtotime($h['at'])), 'label' => $label];
    }
    idn_out(['ok' => true, 'ref' => $d['ref'], 'status' => $d['status'], 'status_label' => IDN_STATUS[$d['status']][0], 'name' => $d['name'], 'items' => $d['items'], 'steps' => $steps, 'centre' => $d['received_branch_name'] ?: $d['branch_name'],
             'note' => $d['status'] === 'changes' ? $d['review_note'] : '', 'edit_link' => $d['status'] === 'changes' && $d['edit_token'] ? idn_edit_url($d) : '',
             'reason' => $d['status'] === 'rejected' ? $d['reject_reason'] : '', 'pdf_link' => $d['status'] === 'approved' ? idn_pdf_url($d) : '']);
}

/* ---------------- donor corrects the form (private link) */
if ($act === 'load_edit' || $act === 'resubmit') {
    if ($hits('edit', $ip, 15) >= 20) $slow();
    $hit('edit');
    $d = idn_by('edit_token', $con, $P('token', 64));
    if (!$d || $d['status'] !== 'changes') idn_out(['ok' => false, 'message' => 'This link is no longer active. Please track your donation for its current status.'], 404);
    if ($act === 'load_edit') {
        $keep = ['ref', 'name', 'company', 'email', 'phone', 'address', 'city', 'state', 'pin', 'items', 'notes', 'restrictions', 'delivery', 'pickup_date', 'pickup_address', 'signature_name', 'review_note', 'branch'];
        idn_out(['ok' => true, 'form' => array_intersect_key($d, array_flip($keep))]);
    }
    [$f, $err] = idn_fields($P, ['name', 'email', 'address', 'city', 'state', 'pin']);
    if ($err) idn_out(['ok' => false, 'message' => $err], 422);
    $changes = [];
    foreach (['name', 'company', 'email', 'address', 'city', 'state', 'pin', 'notes', 'restrictions', 'delivery', 'pickup_date', 'pickup_address', 'branch'] as $k) if ((string)$d[$k] !== (string)$f[$k]) $changes[] = $k;
    if (json_encode($d['items']) !== json_encode($f['items'])) $changes[] = 'items';
    pg_query_params($con, "UPDATE item_donations SET status = 'pending', edit_token = NULL, name = $2, company = NULLIF($3, ''), email = $4, address = $5, city = $6, state = $7, pin = $8, items = $9::jsonb,
            notes = NULLIF($10, ''), restrictions = NULLIF($11, ''), delivery = $12, pickup_date = NULLIF($13, '')::date, pickup_address = NULLIF($14, ''), signature_name = $15, branch = $16::int WHERE id = $1",
        [$d['id'], $f['name'], $f['company'], $f['email'], $f['address'], $f['city'], $f['state'], $f['pin'], json_encode($f['items'], JSON_UNESCAPED_UNICODE), $f['notes'], $f['restrictions'],
         $f['delivery'], $f['pickup_date'], $f['pickup_address'], $f['signature_name'], $f['branch']]);
    idn_log($con, $d['id'], 'donor', 'resubmitted', $changes ? 'Changed: ' . implode(', ', $changes) : 'No changes');
    idn_notify_staff($con, idn_get($con, (int)$d['id']), 'corrected');
    idn_out(['ok' => true, 'ref' => $d['ref']]);
}

idn_out(['ok' => false, 'message' => 'Unknown request.'], 400);
