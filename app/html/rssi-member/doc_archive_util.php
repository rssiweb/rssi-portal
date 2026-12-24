<?php
/**
 * Document archive rules, shared by digital_archive.php (people upload) and archive_approval.php (admins review).
 *
 * Two kinds of document:
 *   once  - one per person (marksheets, PAN, Aadhaar, signed offer letter). Locked automatically once approved;
 *           an admin can "Allow re-upload" (field_status = 'unlocked') if it really has to be replaced.
 *           While one is waiting for review, uploading again replaces the waiting copy.
 *   many  - as many as needed (training certificates, previous employment, other documents). Always open;
 *           every upload is a new document and the old ones stay.
 *
 * Every upload is a new row in `archive`; nothing is overwritten. For a "once" document the newest row counts.
 * field_status is kept for older pages: approved "once" documents get 'disabled' (locked).
 */

const DA_TYPES = [
    // key => [label, kind, section, hint, name: null | 'text' | 'select']
    'aadhar_card'   => ['Aadhaar Card', 'once', 'id', 'Both sides in one file if possible.', null],
    'pan_card'      => ['PAN Card', 'once', 'id', '', null],
    'highschool'    => ['High School (10th) marksheet', 'once', 'edu', '', null],
    'intermediate'  => ['Intermediate (12th) marksheet', 'once', 'edu', '', null],
    'graduation'    => ['Graduation marksheet', 'once', 'edu', 'Final year or combined marksheet.', null],
    'post_graduation' => ['Post-graduation marksheet', 'once', 'edu', '', null],
    'offer_letter'  => ['Offer letter (signed copy)', 'once', 'work', 'The offer letter from RSSI, signed by you.', null],
    'previous_employment_information' => ['Previous employment', 'many', 'work', 'Experience or relieving letter, payslip, etc. Add one for each job.', 'text'],
    'additional_certificate' => ['Training or course certificate', 'many', 'more', 'Add each certificate separately.', 'text'],
    'additional_doc' => ['Other document', 'many', 'more', '', 'select'],
];
const DA_SECTIONS = ['id' => 'Identity', 'edu' => 'Education', 'work' => 'Work', 'more' => 'Certificates and other documents'];
const DA_OTHER_TYPES = [
    'caste_certificate' => 'Caste certificate',
    'college_id' => 'College ID',
    'internship_report' => 'Internship report',
    'compensation_letter' => 'Compensation letter',
    'other' => 'Other',
];
const DA_MANY = ['previous_employment_information', 'additional_certificate', 'additional_doc'];
const DA_MAX_MB = 10;
const DA_FILE_TYPES = ['application/pdf' => 'pdf', 'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];

/** The documents a person must give: ID, the signed offer letter, and marksheets up to their qualification. */
function da_required(?string $eduq): array
{
    $need = ['aadhar_card', 'pan_card', 'offer_letter'];
    $q = (string)$eduq;
    $levels = [
        ['11', ['highschool']],
        ['12', ['highschool', 'intermediate']],
        ['Bachelor', ['highschool', 'intermediate', 'graduation']],
        ['Master', ['highschool', 'intermediate', 'graduation', 'post_graduation']],
        ['Doctorate', ['highschool', 'intermediate', 'graduation', 'post_graduation']],
    ];
    foreach ($levels as [$word, $docs]) if ($q !== '' && strpos($q, $word) !== false) $need = array_merge($need, $docs);
    return array_values(array_unique($need));
}

/** The name shown for a document row: "Training or course certificate: First aid" etc. */
function da_title(array $row): string
{
    $type = DA_TYPES[$row['file_name']] ?? null;
    $label = $type ? $type[0] : ucwords(str_replace('_', ' ', (string)$row['file_name']));
    $name = trim((string)($row['certificate_name'] ?? ''));
    if ($row['file_name'] === 'additional_doc' && $name !== '') $name = DA_OTHER_TYPES[$name] ?? ucwords(str_replace('_', ' ', $name));
    return $name !== '' ? "$label: $name" : $label;
}

/** State of one row: approved | rejected | pending. */
function da_row_state(array $row): string
{
    $v = (string)($row['verification_status'] ?? '');
    return $v === 'Verified' ? 'approved' : ($v === 'Rejected' ? 'rejected' : 'pending');
}

/** Is this "once" document closed for new uploads? Approved and not opened again by an admin. */
function da_locked(?array $latest): bool
{
    return $latest && da_row_state($latest) === 'approved' && ($latest['field_status'] ?? '') !== 'unlocked';
}

/** All archive rows of a person (associate number and their application number), newest first. */
function da_rows($con, string $who, ?string $applicationNumber): array
{
    $r = pg_query_params($con, "SELECT * FROM archive WHERE uploaded_for = $1 OR ($2 <> '' AND uploaded_for = $2) ORDER BY uploaded_on DESC NULLS LAST, doc_id DESC", [$who, (string)$applicationNumber]);
    return $r ? (pg_fetch_all($r) ?: []) : [];
}

/**
 * Rows grouped by type, for showing. Only the latest version of each document is listed: for repeat types the
 * newest copy of each name (see da_copy_key); for one-time types the newest copy plus earlier copies that were
 * reviewed (the history after a re-upload). Copies replaced before anyone reviewed them are left out.
 */
function da_group(array $rows): array
{
    $g = [];
    $seen = [];
    foreach (DA_TYPES as $k => $_) $g[$k] = ['latest' => null, 'all' => []];
    foreach ($rows as $r) {                                   // rows are newest first
        $k = $r['file_name'];
        if (!isset($g[$k])) $g[$k] = ['latest' => null, 'all' => []];
        $key = da_copy_key($r);
        $older = isset($seen[$key]);
        $seen[$key] = true;
        if ($older && (in_array($k, DA_MANY, true) || da_row_state($r) === 'pending')) continue;
        $g[$k]['all'][] = $r;
        if ($g[$k]['latest'] === null) $g[$k]['latest'] = $r;
    }
    return $g;
}

/**
 * Which copy counts. For a one-time type it is the newest copy of that type; for a repeat type it is the newest copy
 * with the same name (two "Caste certificate" uploads are one document, the newer replaces the older).
 * Repeat uploads with no name, or named just "Other", are each their own document.
 */
function da_copy_key(array $row): string
{
    $type = (string)$row['file_name'];
    if (!in_array($type, DA_MANY, true)) return $type;
    $name = mb_strtolower(trim((string)($row['certificate_name'] ?? '')));
    return ($name === '' || $name === 'other') ? $type . '#' . $row['doc_id'] : $type . '|' . $name;
}

/**
 * For each waiting row of one person (rows newest first): what to do with it.
 *   review    - needs a decision here
 *   replaced  - a newer copy of the same document exists, so this one needs nothing
 *   elsewhere - uploaded with the application (before they became an associate); checked in the application review
 */
function da_review_flags(array $rows, string $associateNumber): array
{
    $seen = [];
    $flags = [];
    foreach ($rows as $r) {
        $k = da_copy_key($r);
        $newest = !isset($seen[$k]);
        $seen[$k] = true;
        if (da_row_state($r) !== 'pending') continue;
        $flags[$r['doc_id']] = !$newest ? 'replaced' : ((string)$r['uploaded_for'] !== $associateNumber ? 'elsewhere' : 'review');
    }
    return $flags;
}

/**
 * SQL condition for rows that still need a decision: waiting, the newest copy of that document (see da_copy_key),
 * and uploaded for someone who is an associate (rssimyaccount_members). Documents sent with an application are
 * checked in the application review, not here.
 */
function da_waiting_sql(string $a = 'a'): string
{
    $many = "'" . implode("','", DA_MANY) . "'";
    $nm = fn($t) => "LOWER(TRIM(COALESCE($t.certificate_name, '')))";
    return "$a.verification_status IS NULL
            AND EXISTS (SELECT 1 FROM rssimyaccount_members dm WHERE dm.associatenumber = $a.uploaded_for)
            AND (($a.file_name IN ($many) AND {$nm($a)} IN ('', 'other'))
                 OR NOT EXISTS (SELECT 1 FROM archive s
                                WHERE s.uploaded_for = $a.uploaded_for AND s.file_name = $a.file_name
                                  AND ($a.file_name NOT IN ($many) OR {$nm('s')} = {$nm($a)})
                                  AND (COALESCE(s.uploaded_on, '-infinity') > COALESCE($a.uploaded_on, '-infinity')
                                       OR (COALESCE(s.uploaded_on, '-infinity') = COALESCE($a.uploaded_on, '-infinity') AND s.doc_id > $a.doc_id))))";
}
